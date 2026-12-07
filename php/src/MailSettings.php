<?php

declare(strict_types=1);

namespace AltchaService;

/** How a verified form leaves the service: PHP's mail() or an SMTP server - see Config::mail(). */
final class MailSettings
{
    public function __construct(
        public readonly string $transport,
        public readonly string $from,
        public readonly string $fromName,
        public readonly string $host = '',
        public readonly int $port = 587,
        public readonly string $security = 'starttls',
        public readonly string $tlsServername = '',
        public readonly string $username = '',
        public readonly string $password = '',
        public readonly string $helo = 'altcha',
        public readonly int $timeoutSeconds = 20,
    ) {
    }
}
