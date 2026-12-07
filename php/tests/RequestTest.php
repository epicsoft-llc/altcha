<?php

declare(strict_types=1);

namespace AltchaService\Tests;

use AltchaService\BodyError;
use AltchaService\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RequestTest extends TestCase
{
    public function testReadsAFlatJsonObject(): void
    {
        $fields = Request::parseFields('{"name":"Ada","age":36,"ok":true,"none":null,"ratio":1.5,"whole":2.0}', 'application/json');

        self::assertSame(['name' => 'Ada', 'age' => '36', 'ok' => 'true', 'none' => '', 'ratio' => '1.5', 'whole' => '2'], $fields);
    }

    public function testReadsAFormPostAsSent(): void
    {
        $fields = Request::parseFields('a.b=1&c+d=x+y&e%5B%5D=%C3%A4&&flag&same=1&same=2&bad=%zz', 'application/x-www-form-urlencoded');

        // names stay as sent - no PHP mangling of dots, spaces and brackets - and the last of two fields wins
        self::assertSame(['a.b' => '1', 'c d' => 'x y', 'e[]' => 'ä', 'flag' => '', 'same' => '2', 'bad' => '%zz'], $fields);
    }

    public function testReplacesInvalidUtf8(): void
    {
        $fields = Request::parseFields("name=%FF", 'application/x-www-form-urlencoded');

        self::assertSame(1, preg_match('//u', $fields['name']));
    }

    /**
     * @param array{int, string} $expected
     */
    #[DataProvider('refusedBodies')]
    public function testRefusesBodiesTheServiceDoesNotTake(string $raw, string $type, array $expected): void
    {
        try {
            Request::parseFields($raw, $type);
            self::fail('no BodyError');
        } catch (BodyError $e) {
            self::assertSame($expected, [$e->status, $e->reason]);
        }
    }

    /** @return iterable<string, array{string, string, array{int, string}}> */
    public static function refusedBodies(): iterable
    {
        yield 'multipart' => ['', 'multipart/form-data', [415, 'unsupported_media_type']];
        yield 'plain text' => ['a=1', 'text/plain', [415, 'unsupported_media_type']];
        yield 'nested object' => ['{"a":{"b":1}}', 'application/json', [400, 'body_malformed']];
        yield 'array value' => ['{"a":[1]}', 'application/json', [400, 'body_malformed']];
        yield 'list' => ['[1,2]', 'application/json', [400, 'body_malformed']];
        yield 'broken JSON' => ['{"a":', 'application/json', [400, 'body_malformed']];
        yield 'empty name' => ['=1', 'application/x-www-form-urlencoded', [400, 'body_malformed']];
        yield 'long name' => [str_repeat('n', 101) . '=1', 'application/x-www-form-urlencoded', [400, 'body_malformed']];
        $fields = implode('&', array_map(static fn (int $i): string => "f{$i}=1", range(1, 101)));
        yield 'too many fields' => [$fields, 'application/x-www-form-urlencoded', [400, 'too_many_fields']];
    }

    public function testReadsTheBodyOnlyUpToTheLimit(): void
    {
        $request = new Request('POST', '/submit', ['content-type' => 'application/json'], '192.0.2.1', static function (int $limit): string {
            throw new BodyError(413, 'body_too_large');
        });

        $this->expectExceptionObject(new BodyError(413, 'body_too_large'));
        $request->fields(1024);
    }

    #[DataProvider('rateKeys')]
    public function testCountsIpv6ClientsPerSlash64(string $address, string $key): void
    {
        self::assertSame($key, Request::rateKey($address));
    }

    /** @return iterable<array{string, string}> */
    public static function rateKeys(): iterable
    {
        yield ['192.0.2.1', '192.0.2.1'];
        yield ['::ffff:192.0.2.1', '192.0.2.1'];
        yield ['2001:db8:85a3:12::8a2e:370:7334', '2001:db8:85a3:12::/64'];
        yield ['2001:0db8:0000:0001:0000:0000:0000:0001', '2001:db8:0:1::/64'];
        yield ['fe80::1%eth0', 'fe80:0:0:0::/64'];
        yield ['::1', '0:0:0:0::/64'];
    }

    public function testTakesTheClientFromTrustedProxiesOnly(): void
    {
        $request = self::request(['x-forwarded-for' => '198.51.100.7, 203.0.113.9'], '10.0.0.2');

        self::assertSame('10.0.0.2', $request->clientIp(0));
        self::assertSame('203.0.113.9', $request->clientIp(1));
        self::assertSame('198.51.100.7', $request->clientIp(2));
        self::assertSame('10.0.0.2', $request->clientIp(3));
    }

    public function testTakesTheOriginFromTheRefererWhenThereIsNone(): void
    {
        self::assertSame('https://example.com', self::request(['origin' => 'https://example.com'])->origin());
        self::assertSame('https://example.com', self::request(['referer' => 'https://Example.com:443/contact?x=1'])->origin());
        self::assertSame('http://example.com:8080', self::request(['origin' => 'null', 'referer' => 'http://example.com:8080/'])->origin());
        self::assertSame('null', self::request(['referer' => 'android-app://com.example/'])->origin());
        self::assertSame('', self::request([])->origin());
    }

    public function testWantsARedirectForAPlainHtmlForm(): void
    {
        $form = ['content-type' => 'application/x-www-form-urlencoded', 'accept' => 'text/html,application/xhtml+xml'];

        self::assertTrue(self::request($form)->wantsRedirect());
        self::assertFalse(self::request(['content-type' => 'application/json', 'accept' => 'text/html'])->wantsRedirect());
        self::assertFalse(self::request(['content-type' => 'application/x-www-form-urlencoded', 'accept' => '*/*'])->wantsRedirect());
    }

    /**
     * @param array<string, string> $headers
     */
    private static function request(array $headers, string $address = '192.0.2.1'): Request
    {
        return new Request('POST', '/submit', $headers, $address, static fn (int $limit): string => '');
    }
}
