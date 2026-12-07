<?php

declare(strict_types=1);

namespace AltchaService\Tests;

use AltchaService\FileStore;
use AltchaService\SqliteStore;
use AltchaService\Store;
use AltchaService\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StoreTest extends TestCase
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

    #[DataProvider('kinds')]
    public function testSpendsAChallengeOnce(string $kind): void
    {
        $store = $this->store($kind);

        self::assertTrue($store->spend('nonce-1', 2000, 1000.0));
        self::assertFalse($store->spend('nonce-1', 2000, 1001.0));
        self::assertTrue($store->spend('nonce-2', 2000, 1001.0));
        // a second request opens the store anew
        self::assertFalse($this->store($kind)->spend('nonce-1', 2000, 1002.0));
    }

    #[DataProvider('kinds')]
    public function testCountsHitsInASlidingHour(string $kind): void
    {
        $store = $this->store($kind);

        self::assertTrue($store->hit('c:a', 2, 1000.0));
        self::assertTrue($store->hit('c:a', 2, 1500.0));
        self::assertFalse($store->hit('c:a', 2, 1600.0));
        self::assertTrue($store->hit('c:b', 2, 1600.0));
        // the refused hit was not recorded: the first one leaves the window, and there is room for one
        self::assertTrue($this->store($kind)->hit('c:a', 2, 1000.0 + Store::WINDOW_SECONDS + 1));
        self::assertFalse($store->hit('c:a', 2, 1000.0 + Store::WINDOW_SECONDS + 2));
    }

    public function testForgetsWhatHasExpiredOnTheNextWrite(): void
    {
        $store = new FileStore($this->dir);
        self::assertTrue($store->spend('nonce-1', 2000, 1000.0));
        self::assertTrue($store->hit('c:a', 5, 1000.0));

        self::assertTrue($store->spend('nonce-2', 9000, 3000.0 + Store::WINDOW_SECONDS));

        $state = (string) file_get_contents($this->dir . '/state.json');
        self::assertStringNotContainsString('nonce-1', $state);
        self::assertStringNotContainsString('c:a', $state);
    }

    public function testStartsOverWhenTheStateFileIsBroken(): void
    {
        file_put_contents($this->dir . '/state.json', '{broken');

        self::assertTrue((new FileStore($this->dir))->spend('nonce-1', 2000, 1000.0));
    }

    /** @return iterable<string, array{string}> */
    public static function kinds(): iterable
    {
        yield 'sqlite' => ['sqlite'];
        yield 'file' => ['file'];
    }

    private function store(string $kind): Store
    {
        return $kind === 'sqlite' ? new SqliteStore($this->dir . '/altcha.sqlite') : new FileStore($this->dir);
    }
}
