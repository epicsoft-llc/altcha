<?php

declare(strict_types=1);

namespace AltchaService;

/** A site as the configuration file lists it, validated - see Config::site(). */
final class Site
{
    /**
     * @param list<string> $origins
     */
    public function __construct(
        public readonly string $name,
        public readonly array $origins,
        public readonly ?string $recipient,
        public readonly string $subjectPrefix,
        public readonly int $submitPerHour,
        public readonly ?string $successUrl,
        public readonly ?string $errorUrl,
        public readonly bool $enabled,
    ) {
    }
}
