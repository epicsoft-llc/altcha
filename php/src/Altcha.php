<?php

declare(strict_types=1);

namespace AltchaService;

/**
 * Challenges in the format of altcha-lib 2 in deterministic mode, as the Docker image issues them: the server knows the
 * counter and signs the derived key, so a verification is two HMACs instead of a key derivation - verifying stays cheap
 * however high the cost is set. A challenge of one edition verifies in the other when both share the secret.
 */
final class Altcha
{
    private const MAX_PAYLOAD_LENGTH = 8192;
    private const KEY_LENGTH = 32;
    private const MAX_COUNTER = 0xFFFFFFFF;
    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS;

    private readonly string $signatureSecret;
    private readonly string $keySignatureSecret;

    public function __construct(
        private readonly string $algorithm,
        private readonly int $cost,
        private readonly int $counterMin,
        private readonly int $counterMax,
        private readonly int $expiresSeconds,
        string $hmacSecret,
    ) {
        $this->signatureSecret = self::subkey($hmacSecret, 'challenge-signature');
        $this->keySignatureSecret = self::subkey($hmacSecret, 'key-signature');
    }

    public static function fromConfig(Config $config): self
    {
        return new self($config->algorithm, $config->cost, $config->counterMin, $config->counterMax, $config->expiresSeconds, $config->secret);
    }

    /** Two secrets from one, so the operator manages a single value. */
    public static function subkey(string $secret, string $purpose): string
    {
        return hash_hmac('sha256', 'altcha-service/' . $purpose, $secret);
    }

    /**
     * The site name travels inside the signed parameters, so a solution can only be spent on the site it was issued for.
     *
     * @return array{parameters: array<string, mixed>, signature: string}
     */
    public function issue(string $siteName, ?int $now = null): array
    {
        $nonce = random_bytes(16);
        $salt = random_bytes(16);
        $key = self::deriveKey($this->algorithm, $this->cost, self::KEY_LENGTH, $salt, $nonce . pack('N', random_int($this->counterMin, $this->counterMax)));
        $parameters = [
            'algorithm' => $this->algorithm,
            'cost' => $this->cost,
            'data' => ['site' => $siteName],
            'expiresAt' => ($now ?? time()) + $this->expiresSeconds,
            'keyLength' => self::KEY_LENGTH,
            'keyPrefix' => bin2hex(substr($key, 0, intdiv(min(self::KEY_LENGTH, strlen($key)), 2))),
            'keySignature' => hash_hmac('sha256', $key, $this->keySignatureSecret),
            'nonce' => bin2hex($nonce),
            'salt' => bin2hex($salt),
        ];
        return ['parameters' => $parameters, 'signature' => hash_hmac('sha256', (string) self::canonicalJson($parameters), $this->signatureSecret)];
    }

    /**
     * The payload of the widget: base64 of {challenge: {parameters, signature}, solution: {counter, derivedKey}}. The
     * checks run in the order of altcha-lib - expiry, signature, solution - so both editions refuse alike. Marking the
     * challenge as spent is the caller's job, and only after this returned ok.
     */
    public function check(mixed $encoded, ?float $now = null): CheckResult
    {
        if (!is_string($encoded) || $encoded === '') {
            return CheckResult::refused('altcha_missing');
        }
        if (strlen($encoded) > self::MAX_PAYLOAD_LENGTH) {
            return CheckResult::refused('altcha_malformed');
        }
        // lenient like Node's Buffer.from(…, 'base64'), which skips what is not base64
        $payload = json_decode((string) base64_decode($encoded), false, 32);
        $challenge = $payload instanceof \stdClass ? ($payload->challenge ?? null) : null;
        $solution = $payload instanceof \stdClass ? ($payload->solution ?? null) : null;
        $readable = $challenge instanceof \stdClass && ($challenge->parameters ?? null) instanceof \stdClass && is_string($challenge->signature ?? null);
        if (!$readable || !$solution instanceof \stdClass) {
            return CheckResult::refused('altcha_malformed');
        }
        $parameters = $challenge->parameters;
        $signature = $challenge->signature;
        if (($parameters->algorithm ?? null) !== $this->algorithm) {
            return CheckResult::refused('altcha_algorithm');
        }
        $nonce = $parameters->nonce ?? null;
        $expiresAt = $parameters->expiresAt ?? null;
        $data = $parameters->data ?? null;
        $site = $data instanceof \stdClass ? ($data->site ?? null) : null;
        if (!is_string($nonce) || !is_int($expiresAt) || !is_string($site)) {
            return CheckResult::refused('altcha_malformed');
        }

        if ($expiresAt !== 0 && $expiresAt < ($now ?? microtime(true))) {
            return CheckResult::refused('altcha_expired');
        }
        $canonical = self::canonicalJson($parameters);
        if ($signature === '' || $canonical === false || !hash_equals(hash_hmac('sha256', $canonical, $this->signatureSecret), $signature)) {
            return CheckResult::refused('altcha_signature');
        }
        $verified = $this->solves($parameters, $solution);
        if ($verified === null) {
            return CheckResult::refused('altcha_malformed');
        }
        return $verified ? CheckResult::verified($site, $nonce, $expiresAt) : CheckResult::refused('altcha_solution');
    }

    /**
     * The key derivation of the algorithm, as altcha-lib does it: PBKDF2, or the hash applied $cost times - first to
     * salt and password, then to its own result.
     */
    public static function deriveKey(string $algorithm, int $cost, int $keyLength, string $salt, string $password): string
    {
        $cost = max(1, $cost);
        $keyLength = max(1, $keyLength);
        if (str_starts_with($algorithm, 'PBKDF2/')) {
            return hash_pbkdf2(self::digest(substr($algorithm, 7)), $password, $salt, $cost, $keyLength, true);
        }
        $digest = self::digest($algorithm);
        $key = hash($digest, $salt . $password, true);
        for ($i = 1; $i < $cost; $i++) {
            $key = hash($digest, $key, true);
        }
        return substr($key, 0, $keyLength);
    }

    /** JSON with the keys of every object sorted, as altcha-lib signs it. False for what JSON cannot hold. */
    public static function canonicalJson(mixed $value): string|false
    {
        return json_encode(self::sortKeys($value), self::JSON_FLAGS);
    }

    /**
     * True or false for a well-formed solution, null when the challenge cannot be re-derived. With a key signature - every
     * challenge this service issues has one - the derived key is checked against it; otherwise the key is derived again
     * from the counter and has to match the signed prefix.
     */
    private function solves(\stdClass $parameters, \stdClass $solution): ?bool
    {
        $derivedKey = $solution->derivedKey ?? null;
        $counter = $solution->counter ?? null;
        $wellFormed = is_string($derivedKey) && preg_match('/^(?:[0-9a-f]{2})+$/D', $derivedKey) === 1;
        if (!$wellFormed || !is_int($counter) || $counter < 0 || $counter > self::MAX_COUNTER) {
            return false;
        }
        $keySignature = $parameters->keySignature ?? null;
        if (!in_array($keySignature, [null, false, '', 0], true)) {
            return is_string($keySignature) && hash_equals($keySignature, hash_hmac('sha256', (string) hex2bin($derivedKey), $this->keySignatureSecret));
        }

        $cost = $parameters->cost ?? null;
        $keyLength = $parameters->keyLength ?? self::KEY_LENGTH;
        $salt = $parameters->salt ?? null;
        $nonce = $parameters->nonce ?? null;
        $keyPrefix = $parameters->keyPrefix ?? null;
        $numbers = is_int($cost) && $cost >= 1 && is_int($keyLength) && $keyLength >= 1;
        if (!$numbers || !self::isHex($salt) || !self::isHex($nonce) || !is_string($keyPrefix) || $keyPrefix === '') {
            return null;
        }
        $key = bin2hex(self::deriveKey($this->algorithm, $cost, $keyLength, (string) hex2bin($salt), hex2bin($nonce) . pack('N', $counter)));
        return hash_equals($key, $derivedKey) && str_starts_with($key, strtolower($keyPrefix));
    }

    /** @phpstan-assert-if-true string $value */
    private static function isHex(mixed $value): bool
    {
        return is_string($value) && preg_match('/^(?:[0-9a-fA-F]{2})*$/D', $value) === 1;
    }

    /** @return non-falsy-string */
    private static function digest(string $algorithm): string
    {
        return match ($algorithm) {
            'SHA-256' => 'sha256',
            'SHA-384' => 'sha384',
            'SHA-512' => 'sha512',
            default => throw new \InvalidArgumentException("unsupported algorithm: {$algorithm}"),
        };
    }

    private static function sortKeys(mixed $value): mixed
    {
        if ($value instanceof \stdClass || (is_array($value) && !array_is_list($value))) {
            $entries = get_object_vars((object) $value);
            $keys = array_map('strval', array_keys($entries));
            sort($keys, SORT_STRING);
            $sorted = new \stdClass();
            foreach ($keys as $key) {
                $sorted->{$key} = self::sortKeys($entries[$key]);
            }
            return $sorted;
        }
        if (is_array($value)) {
            return array_map(self::sortKeys(...), $value);
        }
        return $value;
    }
}
