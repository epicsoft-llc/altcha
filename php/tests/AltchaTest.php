<?php

declare(strict_types=1);

namespace AltchaService\Tests;

use AltchaService\Altcha;
use AltchaService\Config;
use AltchaService\Tests\Support\Solver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AltchaTest extends TestCase
{
    private const SECRET = 'test-secret-0123456789-0123456789-abcdef';

    public function testIssuesAChallengeInTheFormatOfTheService(): void
    {
        $challenge = self::altcha()->issue('example', 1800000000);
        $parameters = $challenge['parameters'];

        self::assertSame(['algorithm', 'cost', 'data', 'expiresAt', 'keyLength', 'keyPrefix', 'keySignature', 'nonce', 'salt'], array_keys($parameters));
        self::assertSame(['site' => 'example'], $parameters['data']);
        self::assertSame(1800000600, $parameters['expiresAt']);
        self::assertSame(32, $parameters['keyLength']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', self::text($parameters['keyPrefix']));
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', self::text($parameters['keySignature']));
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', self::text($parameters['nonce']));
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', self::text($parameters['salt']));
        $expected = hash_hmac('sha256', (string) Altcha::canonicalJson($parameters), Altcha::subkey(self::SECRET, 'challenge-signature'));
        self::assertSame($expected, $challenge['signature']);
    }

    #[DataProvider('algorithms')]
    public function testAcceptsTheSolutionOfItsOwnChallenge(string $algorithm): void
    {
        $altcha = self::altcha($algorithm);
        $challenge = $altcha->issue('example');

        $result = $altcha->check(Solver::payload($challenge));

        self::assertNull($result->reason);
        self::assertSame('example', $result->site);
        self::assertSame($challenge['parameters']['nonce'], $result->nonce);
        self::assertSame($challenge['parameters']['expiresAt'], $result->expiresAt);
    }

    /**
     * @param array<string, mixed> $fixture
     */
    #[DataProvider('fixtures')]
    public function testDerivesKeysAndSignaturesLikeAltchaLib(array $fixture): void
    {
        $challenge = self::map($fixture['challenge']);
        $parameters = self::map($challenge['parameters']);
        $solution = self::map($fixture['solution']);
        $subkeys = self::fixtureFile()['subkeys'];

        $key = Altcha::deriveKey(
            self::text($parameters['algorithm']),
            self::number($parameters['cost']),
            self::number($parameters['keyLength']),
            (string) hex2bin(self::text($parameters['salt'])),
            hex2bin(self::text($parameters['nonce'])) . pack('N', self::number($solution['counter'])),
        );

        self::assertSame($solution['derivedKey'], bin2hex($key));
        self::assertTrue(str_starts_with(bin2hex($key), self::text($parameters['keyPrefix'])));
        if (isset($parameters['keySignature'])) {
            self::assertSame($parameters['keySignature'], hash_hmac('sha256', $key, self::text($subkeys['keySignature'])));
        }
        self::assertSame($challenge['signature'], hash_hmac('sha256', (string) Altcha::canonicalJson($parameters), self::text($subkeys['challengeSignature'])));
    }

    /**
     * @param array<string, mixed> $fixture
     */
    #[DataProvider('fixtures')]
    public function testAcceptsChallengesOfAltchaLib(array $fixture): void
    {
        $challenge = self::map($fixture['challenge']);
        $parameters = self::map($challenge['parameters']);
        $solution = self::map($fixture['solution']);
        $altcha = new Altcha(self::text($parameters['algorithm']), self::number($parameters['cost']), 0, 0, 600, self::text($fixture['secret']));

        $result = $altcha->check(Solver::payload($challenge, self::number($solution['counter']), self::text($solution['derivedKey'])));

        self::assertNull($result->reason);
        self::assertSame('example', $result->site);
    }

    public function testDerivesTheSubkeysOfTheDockerImage(): void
    {
        $subkeys = self::fixtureFile()['subkeys'];
        $secret = self::text($subkeys['secret']);

        self::assertSame($subkeys['challengeSignature'], Altcha::subkey($secret, 'challenge-signature'));
        self::assertSame($subkeys['keySignature'], Altcha::subkey($secret, 'key-signature'));
    }

    public function testRefusesAlteredParameters(): void
    {
        $challenge = self::altcha()->issue('example');
        [$counter, $key] = Solver::solve($challenge);
        $challenge['parameters']['data'] = ['site' => 'other'];

        self::assertSame('altcha_signature', self::altcha()->check(Solver::payload($challenge, $counter, $key))->reason);
    }

    public function testRefusesAChallengeOfAnotherSecret(): void
    {
        $foreign = new Altcha('PBKDF2/SHA-256', 1, 1, 20, 600, str_repeat('x', 40));

        self::assertSame('altcha_signature', self::altcha()->check(Solver::payload($foreign->issue('example')))->reason);
    }

    public function testRefusesAnExpiredChallenge(): void
    {
        $challenge = self::altcha()->issue('example', time() - 601);

        self::assertSame('altcha_expired', self::altcha()->check(Solver::payload($challenge))->reason);
    }

    public function testRefusesAChallengeOfAnotherAlgorithm(): void
    {
        $challenge = self::altcha('SHA-256')->issue('example');

        self::assertSame('altcha_algorithm', self::altcha()->check(Solver::payload($challenge))->reason);
    }

    public function testRefusesAWrongKey(): void
    {
        $challenge = self::altcha()->issue('example');
        [$counter] = Solver::solve($challenge);

        self::assertSame('altcha_solution', self::altcha()->check(Solver::payload($challenge, $counter, str_repeat('ab', 32)))->reason);
    }

    public function testDerivesTheKeyAgainWithoutAKeySignature(): void
    {
        $altcha = self::altcha();
        $challenge = $altcha->issue('example');
        unset($challenge['parameters']['keySignature']);
        $canonical = (string) Altcha::canonicalJson($challenge['parameters']);
        $challenge['signature'] = hash_hmac('sha256', $canonical, Altcha::subkey(self::SECRET, 'challenge-signature'));
        [$counter, $key] = Solver::solve($challenge);

        self::assertNull($altcha->check(Solver::payload($challenge, $counter, $key))->reason);
        self::assertSame('altcha_solution', $altcha->check(Solver::payload($challenge, $counter + 1, $key))->reason);
    }

    #[DataProvider('unreadable')]
    public function testRefusesWhatItCannotRead(mixed $payload, string $reason): void
    {
        self::assertSame($reason, self::altcha()->check($payload)->reason);
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function unreadable(): iterable
    {
        $challenge = self::altcha()->issue('example');
        yield 'nothing' => [null, 'altcha_missing'];
        yield 'empty' => ['', 'altcha_missing'];
        yield 'a number' => [42, 'altcha_missing'];
        yield 'not base64 of JSON' => ['bm90IEpTT04=', 'altcha_malformed'];
        yield 'a list' => [base64_encode('[1,2]'), 'altcha_malformed'];
        yield 'no parameters' => [base64_encode('{"challenge":{"signature":"x"},"solution":{}}'), 'altcha_malformed'];
        yield 'too long' => [str_repeat('A', 8193), 'altcha_malformed'];
        $withoutSite = ['parameters' => ['algorithm' => 'PBKDF2/SHA-256', 'nonce' => 'ab', 'expiresAt' => 1], 'signature' => 'x'];
        yield 'no site' => [Solver::payload($withoutSite, 1, 'ab'), 'altcha_malformed'];
        $counterAsText = ['challenge' => $challenge, 'solution' => ['counter' => '1', 'derivedKey' => 'ab']];
        yield 'counter as text' => [base64_encode((string) json_encode($counterAsText)), 'altcha_solution'];
        yield 'key in upper case' => [Solver::payload($challenge, 1, 'AB'), 'altcha_solution'];
    }

    /** @return iterable<string, array{string}> */
    public static function algorithms(): iterable
    {
        foreach (Config::ALGORITHMS as $algorithm) {
            yield $algorithm => [$algorithm];
        }
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function fixtures(): iterable
    {
        foreach (self::fixtureFile()['challenges'] as $index => $fixture) {
            $fixture = self::map($fixture);
            $parameters = self::map(self::map($fixture['challenge'])['parameters']);
            $name = self::text($fixture['algorithm']) . (isset($parameters['keySignature']) ? '' : ' without key signature');
            yield "{$index} {$name}" => [$fixture];
        }
    }

    private static function altcha(string $algorithm = 'PBKDF2/SHA-256'): Altcha
    {
        // cheap enough to solve in a test, the mechanics are the same
        return new Altcha($algorithm, 1, 1, 20, 600, self::SECRET);
    }

    /** @return array{subkeys: array<string, mixed>, challenges: list<mixed>} */
    private static function fixtureFile(): array
    {
        $data = json_decode((string) file_get_contents(__DIR__ . '/fixtures/altcha-lib.json'), true);
        assert(is_array($data) && is_array($data['subkeys']) && is_array($data['challenges']) && array_is_list($data['challenges']));
        /** @var array{subkeys: array<string, mixed>, challenges: list<mixed>} $data */
        return $data;
    }

    /** @return array<string, mixed> */
    private static function map(mixed $value): array
    {
        assert(is_array($value));
        /** @var array<string, mixed> $value */
        return $value;
    }

    private static function text(mixed $value): string
    {
        assert(is_string($value));
        return $value;
    }

    private static function number(mixed $value): int
    {
        assert(is_int($value));
        return $value;
    }
}
