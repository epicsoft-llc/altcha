<?php

declare(strict_types=1);

namespace AltchaService;

/**
 * Sliding windows of one hour per key, kept in the store. Keys are stored as keyed hashes: the client addresses they are
 * made of never reach the disk in readable form, and are gone an hour later.
 */
final class RateLimiter
{
    private readonly string $hashSecret;

    /** @var \Closure(): Store */
    private readonly \Closure $store;

    /**
     * @param \Closure(): Store $store opened on first use - a request that needs no limit never touches the disk
     */
    public function __construct(\Closure $store, string $secret)
    {
        $this->store = $store;
        $this->hashSecret = Altcha::subkey($secret, 'rate-key');
    }

    /** True when the request may go on; a limit of 0 means unlimited. A refused request is not recorded. */
    public function allow(string $key, int $limit): bool
    {
        if ($limit === 0) {
            return true;
        }
        [$kind, $value] = array_pad(explode(':', $key, 2), 2, '');
        return ($this->store)()->hit($kind . ':' . substr(hash_hmac('sha256', $value, $this->hashSecret), 0, 32), $limit, microtime(true));
    }
}
