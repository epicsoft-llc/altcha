<?php

declare(strict_types=1);

namespace AltchaService\Tests\Support;

use AltchaService\Altcha;

/** Solves a challenge the way the widget does and builds the payload it would send. */
final class Solver
{
    /**
     * @param array<mixed> $challenge {parameters, signature} as issued or as read from /challenge
     */
    public static function payload(array $challenge, ?int $counter = null, ?string $derivedKey = null): string
    {
        if ($counter === null || $derivedKey === null) {
            [$counter, $derivedKey] = self::solve($challenge);
        }
        $json = json_encode(['challenge' => $challenge, 'solution' => ['counter' => $counter, 'derivedKey' => $derivedKey, 'time' => 12.5]]);
        return base64_encode((string) $json);
    }

    /**
     * @param array<mixed> $challenge
     * @return array{int, string} counter and derived key in hex
     */
    public static function solve(array $challenge): array
    {
        $parameters = $challenge['parameters'];
        assert(is_array($parameters));
        $algorithm = $parameters['algorithm'];
        $cost = $parameters['cost'];
        $keyLength = $parameters['keyLength'];
        $salt = $parameters['salt'];
        $nonce = $parameters['nonce'];
        $prefix = $parameters['keyPrefix'];
        assert(is_string($algorithm) && is_int($cost) && is_int($keyLength) && is_string($salt) && is_string($nonce) && is_string($prefix));
        for ($counter = 0; $counter < 100000; $counter++) {
            $key = bin2hex(Altcha::deriveKey($algorithm, $cost, $keyLength, (string) hex2bin($salt), hex2bin($nonce) . pack('N', $counter)));
            if (str_starts_with($key, $prefix)) {
                return [$counter, $key];
            }
        }
        throw new \RuntimeException('no solution found');
    }
}
