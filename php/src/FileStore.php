<?php

declare(strict_types=1);

namespace AltchaService;

/**
 * The store for hosting without pdo_sqlite: one JSON file, read and written under an exclusive lock, so two requests
 * never see the same state. Small by design - spent challenges until they expire, hits for one hour.
 */
/**
 * @phpstan-type State array{spent: array<string, int>, hits: array<string, list<float>>}
 */
final class FileStore extends Store
{
    private readonly string $file;
    private readonly string $lock;

    public function __construct(string $dir)
    {
        $this->file = $dir . '/state.json';
        $this->lock = $dir . '/state.lock';
    }

    public function spend(string $nonce, int $expiresAt, float $now): bool
    {
        return $this->update($now, static function (array $state) use ($nonce, $expiresAt): array {
            if (isset($state['spent'][$nonce])) {
                return [false, $state];
            }
            $state['spent'][$nonce] = $expiresAt;
            return [true, $state];
        });
    }

    public function hit(string $key, int $limit, float $now): bool
    {
        return $this->update($now, static function (array $state) use ($key, $limit, $now): array {
            $hits = $state['hits'][$key] ?? [];
            if (count($hits) >= $limit) {
                return [false, $state];
            }
            $hits[] = $now;
            $state['hits'][$key] = $hits;
            return [true, $state];
        });
    }

    /**
     * @param \Closure(State): array{bool, State} $change
     */
    private function update(float $now, \Closure $change): bool
    {
        $lock = fopen($this->lock, 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException("the lock file cannot be used: {$this->lock}");
        }
        try {
            [$result, $state] = $change($this->read($now));
            $this->write($state);
            return $result;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * The state without what has expired. A file that cannot be read starts over: what is lost is at most an hour of
     * rate limits, and spent challenges, which expire anyway.
     *
     * @return State
     */
    private function read(float $now): array
    {
        $raw = is_file($this->file) ? file_get_contents($this->file) : false;
        $data = $raw === false ? null : json_decode($raw, true);
        $state = ['spent' => [], 'hits' => []];
        if (is_array($data) && is_array($data['spent'] ?? null) && is_array($data['hits'] ?? null)) {
            foreach ($data['spent'] as $nonce => $expiresAt) {
                if (is_int($expiresAt) && $expiresAt >= $now) {
                    $state['spent'][(string) $nonce] = $expiresAt;
                }
            }
            foreach ($data['hits'] as $key => $hits) {
                $recent = is_array($hits) ? array_values(array_filter($hits, static fn (mixed $at): bool => is_float($at) || is_int($at))) : [];
                $recent = array_values(array_filter(array_map('floatval', $recent), static fn (float $at): bool => $at > $now - self::WINDOW_SECONDS));
                if ($recent !== []) {
                    $state['hits'][(string) $key] = $recent;
                }
            }
        }
        return $state;
    }

    /**
     * @param State $state
     */
    private function write(array $state): void
    {
        $json = json_encode(['spent' => (object) $state['spent'], 'hits' => (object) $state['hits']], JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        $temporary = $this->file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if ($json === false || file_put_contents($temporary, $json) === false || !rename($temporary, $this->file)) {
            @unlink($temporary);
            throw new \RuntimeException("the state file cannot be written: {$this->file}");
        }
    }
}
