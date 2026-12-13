<?php

declare(strict_types=1);

namespace AltchaService;

/** A setting that cannot work - the message names it, the request is answered with config_invalid. */
final class ConfigError extends \RuntimeException
{
}
