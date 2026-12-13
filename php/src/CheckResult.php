<?php

declare(strict_types=1);

namespace AltchaService;

/** What Altcha::check() found: the challenge's site, nonce and expiry - or the reason it was refused. */
final class CheckResult
{
    private function __construct(
        public readonly ?string $reason,
        public readonly string $site = '',
        public readonly string $nonce = '',
        public readonly int $expiresAt = 0,
    ) {
    }

    public static function verified(string $site, string $nonce, int $expiresAt): self
    {
        return new self(null, $site, $nonce, $expiresAt);
    }

    public static function refused(string $reason): self
    {
        return new self($reason);
    }

    public function ok(): bool
    {
        return $this->reason === null;
    }
}
