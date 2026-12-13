<?php

declare(strict_types=1);

namespace AltchaService;

/** The store in one SQLite file. A schema change is a new entry at the end of MIGRATIONS, never an edit of an existing one. */
final class SqliteStore extends Store
{
    private const MIGRATIONS = [
        'CREATE TABLE spent (nonce TEXT PRIMARY KEY, expires_at INTEGER NOT NULL) WITHOUT ROWID;
         CREATE TABLE hits (bucket TEXT NOT NULL, at REAL NOT NULL);
         CREATE INDEX hits_bucket_at ON hits (bucket, at);',
    ];

    private readonly \PDO $db;

    public function __construct(string $file)
    {
        // the timeout is SQLite's busy timeout: a request waits for another one's write instead of failing
        $this->db = new \PDO('sqlite:' . $file, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_TIMEOUT => 5]);
        $this->migrate();
    }

    public function spend(string $nonce, int $expiresAt, float $now): bool
    {
        $this->purgeNowAndThen($now);
        $statement = $this->db->prepare('INSERT OR IGNORE INTO spent (nonce, expires_at) VALUES (?, ?)');
        $statement->execute([$nonce, $expiresAt]);
        return $statement->rowCount() === 1;
    }

    public function hit(string $key, int $limit, float $now): bool
    {
        $this->purgeNowAndThen($now);
        return $this->transaction(function () use ($key, $limit, $now): bool {
            $count = $this->db->prepare('SELECT COUNT(*) FROM hits WHERE bucket = ? AND at > ?');
            $count->execute([$key, $now - self::WINDOW_SECONDS]);
            if ((int) $count->fetchColumn() >= $limit) {
                return false;
            }
            $this->db->prepare('INSERT INTO hits (bucket, at) VALUES (?, ?)')->execute([$key, $now]);
            return true;
        });
    }

    /** No process outlives a request here, so expired rows go during requests - on about one in twenty. */
    private function purgeNowAndThen(float $now): void
    {
        if (random_int(1, 20) === 1) {
            $this->db->prepare('DELETE FROM spent WHERE expires_at < ?')->execute([(int) $now]);
            $this->db->prepare('DELETE FROM hits WHERE at <= ?')->execute([$now - self::WINDOW_SECONDS]);
        }
    }

    private function migrate(): void
    {
        $target = count(self::MIGRATIONS);
        if ($this->version() === $target) {
            return;
        }
        $this->transaction(function () use ($target): bool {
            // read again inside the lock: a parallel first request may have migrated in the meantime
            $version = $this->version();
            if ($version > $target) {
                throw new \RuntimeException("the database has schema version {$version}, this code knows {$target} - it is newer than the code");
            }
            foreach (array_slice(self::MIGRATIONS, $version) as $sql) {
                $this->db->exec($sql);
            }
            $this->db->exec('PRAGMA user_version = ' . $target);
            return true;
        });
    }

    private function version(): int
    {
        $result = $this->db->query('PRAGMA user_version');
        return $result === false ? 0 : (int) $result->fetchColumn();
    }

    /**
     * BEGIN IMMEDIATE takes the write lock at once, so the count and the insert of a rate limit cannot interleave with
     * another request's.
     *
     * @param \Closure(): bool $work
     */
    private function transaction(\Closure $work): bool
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $result = $work();
            $this->db->exec('COMMIT');
            return $result;
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }
}
