<?php

declare(strict_types=1);

namespace AltchaService;

/**
 * What has to outlive a request: spent challenges and the hits of the rate limits. SQLite where PDO has it, otherwise a
 * JSON file under a lock - see open().
 */
abstract class Store
{
    /** Length of every rate limit window, as in the Docker image. */
    public const WINDOW_SECONDS = 3600;

    /** Marks a challenge as spent: true the first time, false for every later attempt - atomic for two racing requests. */
    abstract public function spend(string $nonce, int $expiresAt, float $now): bool;

    /** Records a hit for the key unless it already has $limit within the window; false when refused, which records nothing. */
    abstract public function hit(string $key, int $limit, float $now): bool;

    public static function open(Config $config): self
    {
        Config::ensureDataDir($config->dataDir);
        $sqlite = $config->store === 'sqlite'
            || ($config->store === 'auto' && extension_loaded('pdo_sqlite') && in_array('sqlite', \PDO::getAvailableDrivers(), true));
        return $sqlite ? new SqliteStore($config->dataDir . '/altcha.sqlite') : new FileStore($config->dataDir);
    }
}
