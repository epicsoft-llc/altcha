<?php

declare(strict_types=1);

namespace AltchaService\Tests;

use AltchaService\Config;
use AltchaService\ConfigError;
use AltchaService\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = TempDir::create();
    }

    protected function tearDown(): void
    {
        TempDir::remove($this->dir);
    }

    public function testFillsInTheDefaultsOfTheDockerImage(): void
    {
        $config = Config::fromArray(['sites' => [self::site()]], $this->dir);

        self::assertSame($this->dir . '/altcha-data', $config->dataDir);
        self::assertSame('auto', $config->store);
        $altcha = [$config->algorithm, $config->cost, $config->counterMin, $config->counterMax, $config->expiresSeconds];
        self::assertSame(['PBKDF2/SHA-256', 5000, 5000, 10000, 600], $altcha);
        self::assertSame([60, 10, 3600], [$config->challengePerIp, $config->submitPerIp, $config->verifyPerIp]);
        self::assertSame([32768, 'website', 0], [$config->maxBodyBytes, $config->honeypotField, $config->trustProxy]);
        self::assertNull($config->mail);
        $site = $config->siteByName('example');
        self::assertNotNull($site);
        self::assertSame([200, true, null, null, ''], [$site->submitPerHour, $site->enabled, $site->successUrl, $site->errorUrl, $site->subjectPrefix]);
    }

    public function testGeneratesTheSecretOnceAndKeepsIt(): void
    {
        $first = Config::fromArray([], $this->dir);
        $second = Config::fromArray([], $this->dir);

        self::assertSame(64, strlen($first->secret));
        self::assertSame($first->secret, $second->secret);
        self::assertFileExists($this->dir . '/altcha-data/secret');
        self::assertFileExists($this->dir . '/altcha-data/.htaccess');
    }

    public function testReadsTheSecretFromAFile(): void
    {
        file_put_contents($this->dir . '/secret.txt', str_repeat('s', 40) . "\n");

        self::assertSame(str_repeat('s', 40), Config::fromArray(['secretFile' => 'secret.txt'], $this->dir)->secret);
    }

    public function testCreatesNothingForAConfigurationWithAnError(): void
    {
        try {
            Config::fromArray(['sites' => [['name' => 'Bad Name']]], $this->dir);
        } catch (ConfigError) {
        }

        self::assertDirectoryDoesNotExist($this->dir . '/altcha-data');
    }

    public function testNormalisesOriginsLikeABrowser(): void
    {
        $origins = ['HTTPS://Example.COM:443/', 'http://example.com:8080', 'https://example.com'];
        $config = Config::fromArray(['sites' => [self::site(['origins' => $origins])]], $this->dir);

        self::assertSame(['https://example.com', 'http://example.com:8080'], $config->siteByName('example')?->origins);
        self::assertSame('example', $config->siteByOrigin('http://example.com:8080')?->name);
        self::assertNull($config->siteByOrigin('https://example.org'));
    }

    public function testLoadsAPhpFile(): void
    {
        $file = TempDir::writeConfig($this->dir, ['sites' => [self::site()], 'mail' => ['transport' => 'mail', 'from' => 'forms@example.com']]);

        $config = Config::load($file);

        self::assertSame('mail', $config->mail?->transport);
        self::assertSame($this->dir . '/altcha-data', $config->dataDir);
    }

    public function testFindsTheFileNextToTheCheckout(): void
    {
        putenv('ALTCHA_CONFIG');
        self::assertSame('/var/www/example/' . Config::FILE_NAME, Config::locate('/var/www/example/altcha/php'));
        putenv('ALTCHA_CONFIG=/etc/altcha.php');
        try {
            self::assertSame('/etc/altcha.php', Config::locate('/var/www/example/altcha/php'));
        } finally {
            putenv('ALTCHA_CONFIG');
        }
    }

    public function testTakesSmtpSettings(): void
    {
        $config = Config::fromArray(['mail' => [
            'transport' => 'smtp', 'from' => 'forms@example.com', 'host' => 'smtp.example.com', 'security' => 'tls', 'username' => 'u', 'password' => 'p',
        ]], $this->dir);

        $mail = $config->mail;
        self::assertNotNull($mail);
        $settings = [$mail->host, $mail->port, $mail->security, $mail->tlsServername, $mail->helo, $mail->timeoutSeconds];
        self::assertSame(['smtp.example.com', 465, 'tls', 'smtp.example.com', 'altcha', 20], $settings);
    }

    /**
     * @param array<string, mixed> $raw
     */
    #[DataProvider('mistakes')]
    public function testNamesTheSettingThatCannotWork(array $raw, string $message): void
    {
        $this->expectException(ConfigError::class);
        $this->expectExceptionMessage($message);

        Config::fromArray($raw, $this->dir);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function mistakes(): iterable
    {
        yield 'unknown key' => [['sitse' => []], "unknown setting 'sitse'"];
        yield 'unknown key in a site' => [['sites' => [self::site(['subscription' => []])]], "sites[0]: unknown setting 'subscription'"];
        yield 'short secret' => [['secret' => 'short'], 'at least 32 characters'];
        yield 'two secrets' => [['secret' => str_repeat('s', 40), 'secretFile' => 'x'], 'both set'];
        yield 'missing secret file' => [['secretFile' => 'missing.txt'], 'secretFile cannot be read'];
        yield 'algorithm' => [['altcha' => ['algorithm' => 'MD5']], 'altcha.algorithm must be one of'];
        yield 'cost as text' => [['altcha' => ['cost' => '5000']], 'altcha.cost must be a whole number'];
        yield 'counters' => [['altcha' => ['counterMin' => 10, 'counterMax' => 5]], 'altcha.counterMax must not be smaller'];
        yield 'expiry' => [['altcha' => ['expires' => 5]], 'altcha.expires must be between 10 and 86400'];
        yield 'store' => [['store' => 'redis'], 'store must be one of auto, sqlite, file'];
        yield 'site name' => [['sites' => [self::site(['name' => '-bad'])]], 'sites[0].name: lowercase letters'];
        $withPath = ['https://example.com/contact'];
        yield 'origin with a path' => [['sites' => [self::site(['origins' => $withPath])]], "'https://example.com/contact' is not an origin"];
        yield 'no origin' => [['sites' => [self::site(['origins' => []])]], 'at least one origin'];
        yield 'recipient' => [['sites' => [self::site(['recipient' => "a@example.com\nBcc: b@example.com"])]], 'not a plain mail address'];
        yield 'subject prefix' => [['sites' => [self::site(['subjectPrefix' => "[a]\r\nBcc: x"])]], 'must not contain line breaks'];
        yield 'foreign redirect' => [['sites' => [self::site(['successUrl' => 'https://evil.example.org/'])]], 'has to be on one of the origins'];
        yield 'redirect with a line break' => [['sites' => [self::site(['errorUrl' => "https://example.com/x\r\nSet-Cookie: a=b"])]], 'not a valid URL'];
        yield 'enabled as text' => [['sites' => [self::site(['enabled' => 'yes'])]], 'sites[0].enabled must be true or false'];
        yield 'same name twice' => [['sites' => [self::site(), self::site(['origins' => ['https://example.org']])]], 'is the name of another site'];
        yield 'same origin twice' => [['sites' => [self::site(), self::site(['name' => 'other'])]], 'is listed for another site'];
        yield 'sites as a map' => [['sites' => ['example' => self::site()]], 'sites must be a list'];
        yield 'mail without transport' => [['mail' => ['from' => 'forms@example.com']], 'mail.transport must be one of mail, smtp'];
        yield 'mail from' => [['mail' => ['transport' => 'mail', 'from' => 'forms']], 'mail.from must be a plain mail address'];
        $mailWithHost = ['transport' => 'mail', 'from' => 'forms@example.com', 'host' => 'smtp.example.com'];
        yield 'smtp key with mail()' => [['mail' => $mailWithHost], "mail.host only applies to mail.transport 'smtp'"];
        yield 'smtp without host' => [['mail' => ['transport' => 'smtp', 'from' => 'forms@example.com']], 'mail.host is required'];
        $smtp = ['transport' => 'smtp', 'from' => 'forms@example.com', 'host' => 'h'];
        yield 'user without password' => [['mail' => $smtp + ['username' => 'u']], 'have to be set together'];
        yield 'password in clear text' => [['mail' => $smtp + ['security' => 'none', 'username' => 'u', 'password' => 'p']], 'clear text'];
    }

    /**
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    private static function site(array $override = []): array
    {
        return $override + ['name' => 'example', 'origins' => ['https://example.com'], 'recipient' => 'office@example.com'];
    }
}
