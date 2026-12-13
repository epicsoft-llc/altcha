<?php

declare(strict_types=1);

namespace AltchaService;

/** The mail was not accepted - the message is for the log, after Message::withoutAddresses(). */
final class MailError extends \RuntimeException
{
}
