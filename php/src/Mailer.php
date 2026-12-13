<?php

declare(strict_types=1);

namespace AltchaService;

/** Hands a message over for delivery, or throws a MailError. */
interface Mailer
{
    public function send(Message $message): void;
}
