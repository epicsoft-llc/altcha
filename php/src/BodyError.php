<?php

declare(strict_types=1);

namespace AltchaService;

/** A request body the service does not take, with the status and reason of the answer. */
final class BodyError extends \RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
