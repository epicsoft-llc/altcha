<?php

declare(strict_types=1);

namespace AltchaService;

/**
 * The settings, from one PHP file that returns an array. Everything is checked here with the limits the Docker image
 * applies to its variables and sites, so the request handling trusts what it gets.
 */
final class Config
{
    public const ALGORITHMS = ['PBKDF2/SHA-256', 'PBKDF2/SHA-384', 'PBKDF2/SHA-512', 'SHA-256', 'SHA-384', 'SHA-512'];
    public const MAIL_ADDRESS = '/^[^\s@<>,;:"()[\]\\\\]{1,64}@[A-Za-z0-9.-]{1,190}\.[A-Za-z]{2,24}$/Du';
    public const FILE_NAME = 'altcha-config.php';

    private const NAME = '/^[a-z0-9][a-z0-9.-]{0,62}$/D';
    private const KEYS = ['dataDir', 'secret', 'secretFile', 'store', 'altcha', 'rate', 'maxBodyBytes', 'honeypotField', 'trustProxy', 'mail', 'sites'];
    private const ALTCHA_KEYS = ['algorithm', 'cost', 'counterMin', 'counterMax', 'expires'];
    private const RATE_KEYS = ['challengePerIp', 'submitPerIp', 'verifyPerIp'];
    private const SMTP_KEYS = ['host', 'port', 'security', 'tlsServername', 'username', 'password', 'passwordFile', 'helo', 'timeout'];
    private const MAIL_KEYS = ['transport', 'from', 'fromName', ...self::SMTP_KEYS];
    private const SITE_KEYS = ['name', 'origins', 'recipient', 'subjectPrefix', 'submitPerHour', 'successUrl', 'errorUrl', 'enabled', 'note'];

    /** @var array<string, Site> */
    private array $byName = [];
    /** @var array<string, Site> */
    private array $byOrigin = [];

    /**
     * @param list<Site> $sites
     */
    private function __construct(
        public readonly string $secret,
        public readonly string $dataDir,
        public readonly string $store,
        public readonly string $algorithm,
        public readonly int $cost,
        public readonly int $counterMin,
        public readonly int $counterMax,
        public readonly int $expiresSeconds,
        public readonly int $challengePerIp,
        public readonly int $submitPerIp,
        public readonly int $verifyPerIp,
        public readonly int $maxBodyBytes,
        public readonly string $honeypotField,
        public readonly int $trustProxy,
        public readonly ?MailSettings $mail,
        public readonly array $sites,
    ) {
        foreach ($sites as $site) {
            $this->byName[$site->name] = $site;
            foreach ($site->origins as $origin) {
                $this->byOrigin[$origin] = $site;
            }
        }
    }

    /**
     * ALTCHA_CONFIG when set, else altcha-config.php next to the directory the edition was cloned or unpacked into:
     * outside the checkout, so an update never touches it and nothing of a site reaches the repository.
     */
    public static function locate(string $editionRoot): string
    {
        foreach ([getenv('ALTCHA_CONFIG'), $_SERVER['ALTCHA_CONFIG'] ?? null, $_SERVER['REDIRECT_ALTCHA_CONFIG'] ?? null] as $value) {
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }
        return dirname($editionRoot, 2) . '/' . self::FILE_NAME;
    }

    public static function load(string $path): self
    {
        if (!is_file($path)) {
            throw new ConfigError("configuration file not found: {$path}");
        }
        try {
            $raw = (static fn (string $file): mixed => require $file)($path);
        } catch (\Throwable $e) {
            throw new ConfigError("configuration file cannot be read: {$e->getMessage()}");
        }
        if (!is_array($raw)) {
            throw new ConfigError('the configuration file has to return an array');
        }
        return self::fromArray($raw, dirname($path));
    }

    /**
     * Relative paths and the defaults of dataDir and secretFile are taken from $baseDir, the directory of the file.
     *
     * @param array<mixed> $raw
     */
    public static function fromArray(array $raw, string $baseDir): self
    {
        self::onlyKeys('', $raw, self::KEYS);
        $altcha = self::section($raw, 'altcha', self::ALTCHA_KEYS);
        $rate = self::section($raw, 'rate', self::RATE_KEYS);
        $counterMin = self::integer($altcha, 'counterMin', 'altcha.counterMin', 5000, 0, 4294967295);
        $counterMax = self::integer($altcha, 'counterMax', 'altcha.counterMax', 10000, 0, 4294967295);
        if ($counterMax < $counterMin) {
            throw new ConfigError('altcha.counterMax must not be smaller than altcha.counterMin');
        }
        $honeypot = self::string($raw, 'honeypotField', 'honeypotField', 'website');
        if (Text::length($honeypot) > 100 || Text::hasControl($honeypot)) {
            throw new ConfigError('honeypotField must be a field name of at most 100 characters');
        }
        $dataDir = self::path($baseDir, self::string($raw, 'dataDir', 'dataDir', 'altcha-data'));
        $store = self::oneOf($raw, 'store', 'store', 'auto', ['auto', 'sqlite', 'file']);
        $algorithm = self::oneOf($altcha, 'algorithm', 'altcha.algorithm', 'PBKDF2/SHA-256', self::ALGORITHMS);
        $cost = self::integer($altcha, 'cost', 'altcha.cost', 5000, 1, 10000000);
        $expires = self::integer($altcha, 'expires', 'altcha.expires', 600, 10, 86400);
        $challengePerIp = self::integer($rate, 'challengePerIp', 'rate.challengePerIp', 60, 0, 1000000);
        $submitPerIp = self::integer($rate, 'submitPerIp', 'rate.submitPerIp', 10, 0, 1000000);
        $verifyPerIp = self::integer($rate, 'verifyPerIp', 'rate.verifyPerIp', 3600, 0, 10000000);
        $maxBodyBytes = self::integer($raw, 'maxBodyBytes', 'maxBodyBytes', 32768, 1024, 1048576);
        $trustProxy = self::integer($raw, 'trustProxy', 'trustProxy', 0, 0, 10);
        $mail = self::mail($raw['mail'] ?? null, $baseDir);
        $sites = self::sites($raw['sites'] ?? null);

        // last: it may create the data directory, which a configuration with an error should not leave behind
        $secret = self::secret($raw, $baseDir, $dataDir);
        return new self(
            $secret,
            $dataDir,
            $store,
            $algorithm,
            $cost,
            $counterMin,
            $counterMax,
            $expires,
            $challengePerIp,
            $submitPerIp,
            $verifyPerIp,
            $maxBodyBytes,
            $honeypot,
            $trustProxy,
            $mail,
            $sites,
        );
    }

    public function siteByOrigin(string $origin): ?Site
    {
        return $this->byOrigin[$origin] ?? null;
    }

    public function siteByName(string $name): ?Site
    {
        return $this->byName[$name] ?? null;
    }

    /** The origin of a URL as a browser sends it: scheme and host in lower case, no default port - or null. */
    public static function normalizeOrigin(string $value): ?string
    {
        $parts = parse_url(trim($value));
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        $plain = !isset($parts['user']) && !isset($parts['pass']) && ($parts['query'] ?? '') === '' && ($parts['fragment'] ?? '') === ''
            && in_array($parts['path'] ?? '', ['', '/'], true);
        $host = strtolower($parts['host']);
        // ASCII only: an internationalised domain in its xn-- form, as the browser sends it
        if (($scheme !== 'https' && $scheme !== 'http') || !$plain || preg_match('/^(\[[0-9a-f:.]+\]|[a-z0-9._-]+)$/D', $host) !== 1) {
            return null;
        }
        $port = $parts['port'] ?? null;
        return $scheme . '://' . $host . ($port === null || $port === ($scheme === 'https' ? 443 : 80) ? '' : ':' . $port);
    }

    public static function ensureDataDir(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new ConfigError("the data directory cannot be created: {$dir}");
        }
        if (!is_writable($dir)) {
            throw new ConfigError("the data directory is not writable: {$dir}");
        }
        // in case it ends up below a document root after all
        if (!is_file($dir . '/.htaccess')) {
            @file_put_contents($dir . '/.htaccess', "Require all denied\n");
        }
    }

    /**
     * A secret inline or from a file; without either, one is generated in the data directory on the first request - the
     * file is the secret, keep it with the data.
     *
     * @param array<mixed> $raw
     */
    private static function secret(array $raw, string $baseDir, string $dataDir): string
    {
        $inline = $raw['secret'] ?? null;
        $file = $raw['secretFile'] ?? null;
        if ($inline !== null && $file !== null) {
            throw new ConfigError('secret and secretFile are both set - use one of them');
        }
        if ($inline !== null) {
            $secret = is_string($inline) ? $inline : '';
        } elseif ($file !== null) {
            if (!is_string($file) || $file === '') {
                throw new ConfigError('secretFile must be a path');
            }
            $secret = self::readFile('secretFile', self::path($baseDir, $file), 0);
        } else {
            $path = $dataDir . '/secret';
            if (!is_file($path)) {
                self::createSecret($dataDir, $path);
            }
            // a request that lost the race to create the file may see it before the winner wrote it
            $secret = self::readFile('the generated secret', $path, 20);
        }
        if (strlen($secret) < 32) {
            throw new ConfigError('the secret must have at least 32 characters');
        }
        return $secret;
    }

    private static function createSecret(string $dataDir, string $path): void
    {
        self::ensureDataDir($dataDir);
        $handle = @fopen($path, 'x');
        if ($handle === false) {
            if (is_file($path)) {
                return;
            }
            throw new ConfigError("the secret cannot be created: {$path}");
        }
        fwrite($handle, bin2hex(random_bytes(32)) . "\n");
        fclose($handle);
        @chmod($path, 0600);
    }

    private static function readFile(string $label, string $path, int $retries): string
    {
        for ($attempt = 0; $attempt <= $retries; $attempt++) {
            $content = @file_get_contents($path);
            if ($content === false) {
                throw new ConfigError("{$label} cannot be read: {$path}");
            }
            $content = (string) preg_replace('/\r?\n$/D', '', $content);
            if ($content !== '') {
                return $content;
            }
            usleep(50000);
        }
        throw new ConfigError("{$label} is empty: {$path}");
    }

    private static function mail(mixed $value, string $baseDir): ?MailSettings
    {
        if ($value === null) {
            return null;
        }
        if (!is_array($value)) {
            throw new ConfigError('mail must be an array, or null to switch /submit off');
        }
        self::onlyKeys('mail', $value, self::MAIL_KEYS);
        $transport = self::oneOf($value, 'transport', 'mail.transport', '', ['mail', 'smtp']);
        $from = self::string($value, 'from', 'mail.from');
        if (preg_match(self::MAIL_ADDRESS, $from) !== 1) {
            throw new ConfigError("mail.from must be a plain mail address, got '{$from}'");
        }
        $fromName = self::singleLine('mail.fromName', self::string($value, 'fromName', 'mail.fromName'));
        if ($transport === 'mail') {
            foreach (self::SMTP_KEYS as $key) {
                if (($value[$key] ?? '') !== '') {
                    throw new ConfigError("mail.{$key} only applies to mail.transport 'smtp'");
                }
            }
            return new MailSettings('mail', $from, $fromName);
        }

        $host = self::singleLine('mail.host', self::string($value, 'host', 'mail.host'));
        if ($host === '') {
            throw new ConfigError("mail.host is required for mail.transport 'smtp'");
        }
        $security = self::oneOf($value, 'security', 'mail.security', 'starttls', ['starttls', 'tls', 'none']);
        $username = self::singleLine('mail.username', self::string($value, 'username', 'mail.username'));
        $password = self::password($value, $baseDir);
        if (($username === '') !== ($password === '')) {
            throw new ConfigError('mail.username and mail.password have to be set together');
        }
        if ($security === 'none' && $username !== '') {
            throw new ConfigError("mail.security 'none' sends the password in clear text - use starttls or tls, or drop the credentials");
        }
        return new MailSettings(
            'smtp',
            $from,
            $fromName,
            $host,
            self::integer($value, 'port', 'mail.port', $security === 'tls' ? 465 : 587, 1, 65535),
            $security,
            self::singleLine('mail.tlsServername', self::string($value, 'tlsServername', 'mail.tlsServername', $host)),
            $username,
            $password,
            self::singleLine('mail.helo', self::string($value, 'helo', 'mail.helo', 'altcha')),
            self::integer($value, 'timeout', 'mail.timeout', 20, 1, 300),
        );
    }

    /** @param array<mixed> $mail */
    private static function password(array $mail, string $baseDir): string
    {
        $inline = $mail['password'] ?? '';
        $file = $mail['passwordFile'] ?? '';
        if (!is_string($inline) || !is_string($file)) {
            throw new ConfigError('mail.password and mail.passwordFile must be strings');
        }
        if ($inline !== '' && $file !== '') {
            throw new ConfigError('mail.password and mail.passwordFile are both set - use one of them');
        }
        return $file === '' ? $inline : self::readFile('mail.passwordFile', self::path($baseDir, $file), 0);
    }

    /** @return list<Site> */
    private static function sites(mixed $value): array
    {
        if ($value === null) {
            return [];
        }
        if (!is_array($value) || !array_is_list($value)) {
            throw new ConfigError('sites must be a list of sites');
        }
        $sites = [];
        $names = [];
        $origins = [];
        foreach ($value as $index => $raw) {
            $label = "sites[{$index}]";
            $site = self::site($label, $raw);
            if (isset($names[$site->name])) {
                throw new ConfigError("{$label}.name: '{$site->name}' is the name of another site");
            }
            $names[$site->name] = true;
            foreach ($site->origins as $origin) {
                if (isset($origins[$origin])) {
                    throw new ConfigError("{$label}.origins: {$origin} is listed for another site");
                }
                $origins[$origin] = true;
            }
            $sites[] = $site;
        }
        return $sites;
    }

    private static function site(string $label, mixed $raw): Site
    {
        if (!is_array($raw)) {
            throw new ConfigError("{$label} must be an array");
        }
        self::onlyKeys($label, $raw, self::SITE_KEYS);
        $name = strtolower(self::string($raw, 'name', "{$label}.name"));
        if (preg_match(self::NAME, $name) !== 1) {
            throw new ConfigError("{$label}.name: lowercase letters, digits, dot and dash, starting with a letter or digit, at most 63 characters");
        }

        $rawOrigins = $raw['origins'] ?? [];
        if (!is_array($rawOrigins)) {
            throw new ConfigError("{$label}.origins must be a list of origins");
        }
        $origins = [];
        foreach ($rawOrigins as $entry) {
            $origin = is_string($entry) ? self::normalizeOrigin($entry) : null;
            if ($origin === null) {
                $shown = is_scalar($entry) ? substr((string) $entry, 0, 80) : gettype($entry);
                throw new ConfigError("{$label}.origins: '{$shown}' is not an origin - scheme and host only, like https://example.com");
            }
            if (!in_array($origin, $origins, true)) {
                $origins[] = $origin;
            }
        }
        if ($origins === []) {
            throw new ConfigError("{$label}.origins: at least one origin");
        }

        $recipient = self::string($raw, 'recipient', "{$label}.recipient");
        if ($recipient !== '' && preg_match(self::MAIL_ADDRESS, $recipient) !== 1) {
            throw new ConfigError("{$label}.recipient: not a plain mail address");
        }
        $enabled = $raw['enabled'] ?? true;
        if (!is_bool($enabled)) {
            throw new ConfigError("{$label}.enabled must be true or false");
        }
        self::optionalText($raw, 'note', "{$label}.note", 500);

        return new Site(
            $name,
            $origins,
            $recipient === '' ? null : $recipient,
            self::optionalText($raw, 'subjectPrefix', "{$label}.subjectPrefix", 100),
            self::integer($raw, 'submitPerHour', "{$label}.submitPerHour", 200, 1, 100000),
            self::redirectUrl($raw, 'successUrl', "{$label}.successUrl", $origins),
            self::redirectUrl($raw, 'errorUrl', "{$label}.errorUrl", $origins),
            $enabled,
        );
    }

    /**
     * A redirect target has to point back to the site itself, otherwise /submit is an open redirect anyone can put
     * behind a link.
     *
     * @param array<mixed> $raw
     * @param list<string> $origins
     */
    private static function redirectUrl(array $raw, string $key, string $label, array $origins): ?string
    {
        $text = self::string($raw, $key, $label);
        if ($text === '') {
            return null;
        }
        $parts = parse_url($text);
        if (preg_match('/[\s\x00-\x1f\x7f]/', $text) === 1 || !is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            throw new ConfigError("{$label}: not a valid URL");
        }
        $origin = self::normalizeOrigin($parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : ''));
        if ($origin === null || !in_array($origin, $origins, true)) {
            throw new ConfigError("{$label}: has to be on one of the origins of this site");
        }
        return $text;
    }

    /** @param array<mixed> $raw */
    private static function optionalText(array $raw, string $key, string $label, int $max): string
    {
        $text = self::string($raw, $key, $label);
        if (Text::length($text) > $max) {
            throw new ConfigError("{$label}: at most {$max} characters");
        }
        if (Text::hasControl($text)) {
            throw new ConfigError("{$label}: must not contain line breaks or control characters");
        }
        return $text;
    }

    /**
     * @param array<mixed> $raw
     * @param list<string> $keys
     * @return array<mixed>
     */
    private static function section(array $raw, string $key, array $keys): array
    {
        $value = $raw[$key] ?? [];
        if (!is_array($value)) {
            throw new ConfigError("{$key} must be an array");
        }
        self::onlyKeys($key, $value, $keys);
        return $value;
    }

    /**
     * Unknown keys are refused: a misspelt setting would otherwise fall back to its default without a word.
     *
     * @param array<mixed> $value
     * @param list<string> $allowed
     */
    private static function onlyKeys(string $label, array $value, array $allowed): void
    {
        foreach (array_keys($value) as $key) {
            if (!in_array($key, $allowed, true)) {
                throw new ConfigError(($label === '' ? '' : "{$label}: ") . "unknown setting '{$key}'");
            }
        }
    }

    /** @param array<mixed> $source */
    private static function string(array $source, string $key, string $label, string $fallback = ''): string
    {
        $value = $source[$key] ?? null;
        if ($value === null) {
            return $fallback;
        }
        if (!is_string($value)) {
            throw new ConfigError("{$label} must be a string");
        }
        $value = trim($value);
        return $value === '' ? $fallback : $value;
    }

    /** @param array<mixed> $source */
    private static function integer(array $source, string $key, string $label, int $fallback, int $min, int $max): int
    {
        $value = $source[$key] ?? null;
        if ($value === null) {
            return $fallback;
        }
        if (!is_int($value)) {
            throw new ConfigError("{$label} must be a whole number");
        }
        if ($value < $min || $value > $max) {
            throw new ConfigError("{$label} must be between {$min} and {$max}, got {$value}");
        }
        return $value;
    }

    /**
     * @param array<mixed> $source
     * @param list<string> $allowed
     */
    private static function oneOf(array $source, string $key, string $label, string $fallback, array $allowed): string
    {
        $value = self::string($source, $key, $label, $fallback);
        if (!in_array($value, $allowed, true)) {
            throw new ConfigError("{$label} must be one of " . implode(', ', $allowed) . ", got '{$value}'");
        }
        return $value;
    }

    private static function singleLine(string $label, string $value): string
    {
        if (Text::hasControl($value)) {
            throw new ConfigError("{$label} must be a single line");
        }
        return $value;
    }

    private static function path(string $baseDir, string $path): string
    {
        $absolute = str_starts_with($path, '/') || str_starts_with($path, '\\') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;
        return $absolute ? $path : rtrim($baseDir, '/\\') . '/' . $path;
    }
}
