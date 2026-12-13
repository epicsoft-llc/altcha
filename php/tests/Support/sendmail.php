<?php

// sendmail_path for the tests: appends the arguments and the message as a JSON line to the file in the first argument.

declare(strict_types=1);

/** @var list<string> $arguments */
$arguments = is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [];
$message = (string) stream_get_contents(STDIN);
file_put_contents($arguments[1] ?? '', json_encode(['args' => array_slice($arguments, 2), 'message' => $message]) . "\n", FILE_APPEND | LOCK_EX);
