<?php

declare(strict_types=1);

namespace AltchaService;

/** The parts of a request the service looks at, and the body as a flat map of fields - as http.js of the Docker image. */
final class Request
{
    private const HEADERS = [
        'origin' => 'HTTP_ORIGIN',
        'referer' => 'HTTP_REFERER',
        'accept' => 'HTTP_ACCEPT',
        'if-none-match' => 'HTTP_IF_NONE_MATCH',
        'x-forwarded-for' => 'HTTP_X_FORWARDED_FOR',
        'content-type' => 'CONTENT_TYPE',
        'content-length' => 'CONTENT_LENGTH',
    ];
    private const MAX_FIELDS = 100;
    private const MAX_FIELD_NAME = 100;

    /** @var \Closure(int): string */
    private readonly \Closure $readBody;

    /**
     * @param array<string, string> $headers names in lower case
     * @param \Closure(int): string $readBody reads at most the given number of bytes, or throws a BodyError
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        private readonly array $headers,
        public readonly string $remoteAddress,
        \Closure $readBody,
    ) {
        $this->readBody = $readBody;
    }

    public static function fromGlobals(): self
    {
        $path = parse_url(self::server('REQUEST_URI'), PHP_URL_PATH);
        $path = is_string($path) && $path !== '' ? $path : '/';
        // installed below a path of its own, like /forms/index.php: the routes start after it
        $script = str_replace('\\', '/', self::server('SCRIPT_NAME'));
        $base = str_ends_with($script, '/index.php') ? substr($script, 0, -strlen('/index.php')) : '';
        if ($base !== '' && str_starts_with($path, $base . '/')) {
            $path = substr($path, strlen($base));
        }
        $headers = [];
        foreach (self::HEADERS as $name => $key) {
            // some servers pass the body's type and length with the HTTP_ prefix as well
            $value = self::server($key) !== '' ? self::server($key) : self::server('HTTP_' . $key);
            if ($value !== '') {
                $headers[$name] = $value;
            }
        }
        $declared = (int) ($headers['content-length'] ?? 0);

        return new self(
            strtoupper(self::server('REQUEST_METHOD')),
            $path,
            $headers,
            self::server('REMOTE_ADDR'),
            static function (int $limit) use ($declared): string {
                if ($declared > $limit) {
                    throw new BodyError(413, 'body_too_large');
                }
                $input = fopen('php://input', 'rb');
                $raw = $input === false ? false : stream_get_contents($input, $limit + 1);
                if ($raw === false) {
                    throw new BodyError(400, 'body_malformed');
                }
                if (strlen($raw) > $limit) {
                    throw new BodyError(413, 'body_too_large');
                }
                return $raw;
            },
        );
    }

    public function header(string $name): string
    {
        return $this->headers[$name] ?? '';
    }

    public function mediaType(): string
    {
        return strtolower(trim(explode(';', $this->header('content-type'))[0]));
    }

    /** The Origin, else the origin of the Referer - 'null' for a page without one, as a browser reports it. */
    public function origin(): string
    {
        $origin = $this->header('origin');
        if ($origin !== '' && $origin !== 'null') {
            return $origin;
        }
        $referer = $this->header('referer');
        if ($referer === '') {
            return '';
        }
        $parts = parse_url($referer);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return '';
        }
        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'https' && $scheme !== 'http') {
            return 'null';
        }
        return Config::normalizeOrigin($scheme . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '')) ?? '';
    }

    /** A plain HTML form post wants a page, not JSON: it is sent back to the site when the site has one. */
    public function wantsRedirect(): bool
    {
        return $this->mediaType() === 'application/x-www-form-urlencoded' && str_contains($this->header('accept'), 'text/html');
    }

    /**
     * With n trusted proxies in front, each appends the address it saw: the client is the n-th entry from the right.
     * Anything further left was sent by the client itself.
     */
    public function clientIp(int $trustProxy): string
    {
        $direct = self::normalizeAddress($this->remoteAddress === '' ? '-' : $this->remoteAddress);
        if ($trustProxy === 0) {
            return $direct;
        }
        $chain = array_values(array_filter(array_map('trim', explode(',', $this->header('x-forwarded-for'))), static fn (string $hop): bool => $hop !== ''));
        return count($chain) >= $trustProxy ? self::normalizeAddress($chain[count($chain) - $trustProxy]) : $direct;
    }

    /**
     * The key a rate limit counts under. An IPv6 user usually holds a whole /64 and can pick a new address from it for
     * every request - so IPv6 counts per /64.
     */
    public static function rateKey(string $address): string
    {
        $ip = explode('%', self::normalizeAddress($address))[0];
        $packed = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false ? false : inet_pton($ip);
        if ($packed === false) {
            return $ip;
        }
        $groups = unpack('n4', substr($packed, 0, 8));
        return ($groups === false ? $ip : vsprintf('%x:%x:%x:%x', array_values($groups))) . '::/64';
    }

    private static function server(string $key): string
    {
        $value = $_SERVER[$key] ?? '';
        return is_string($value) ? $value : '';
    }

    /** '::ffff:192.0.2.1' is an IPv4 client on a dual-stack socket. */
    public static function normalizeAddress(string $address): string
    {
        $text = trim($address);
        $mapped = substr($text, 7);
        return str_starts_with(strtolower($text), '::ffff:') && filter_var($mapped, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? $mapped : $text;
    }

    /**
     * @return array<string, string>
     */
    public function fields(int $limit): array
    {
        return self::parseFields(($this->readBody)($limit), $this->mediaType());
    }

    /**
     * Form fields as a flat map of strings. Nested JSON is refused rather than flattened: what a form sends is flat,
     * and anything else would end up as [object Object]. Field names stay as sent - no PHP-style mangling of dots,
     * spaces and brackets.
     *
     * @return array<string, string>
     */
    public static function parseFields(string $raw, string $type): array
    {
        $raw = Text::scrub($raw);
        if ($type === 'application/json') {
            $entries = self::jsonEntries($raw);
        } elseif ($type === 'application/x-www-form-urlencoded') {
            $entries = [];
            foreach (explode('&', $raw) as $pair) {
                if ($pair !== '') {
                    [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
                    $entries[] = [Text::scrub(urldecode($name)), Text::scrub(urldecode($value))];
                }
            }
        } else {
            throw new BodyError(415, 'unsupported_media_type');
        }
        if (count($entries) > self::MAX_FIELDS) {
            throw new BodyError(400, 'too_many_fields');
        }
        $fields = [];
        foreach ($entries as [$name, $value]) {
            $length = Text::length($name);
            if ($length === 0 || $length > self::MAX_FIELD_NAME) {
                throw new BodyError(400, 'body_malformed');
            }
            $fields[$name] = $value;
        }
        return $fields;
    }

    /**
     * @return list<array{string, string}>
     */
    private static function jsonEntries(string $raw): array
    {
        $parsed = json_decode($raw, false, 4);
        if (!$parsed instanceof \stdClass) {
            throw new BodyError(400, 'body_malformed');
        }
        $entries = [];
        foreach (get_object_vars($parsed) as $name => $value) {
            $entries[] = [(string) $name, match (true) {
                $value === null => '',
                is_bool($value) => $value ? 'true' : 'false',
                is_string($value) => $value,
                is_int($value) => (string) $value,
                is_float($value) => floor($value) === $value && abs($value) < 1e15 ? (string) (int) $value : (string) json_encode($value),
                default => throw new BodyError(400, 'body_malformed'),
            }];
        }
        return $entries;
    }
}
