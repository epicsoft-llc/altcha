<?php

// sendmail_path for the tests: appends the arguments and the message as a JSON line to the file in the first argument.

declare(strict_types=1);

$file = $argv[1];
$message = (string) stream_get_contents(STDIN);
file_put_contents($file, json_encode(['args' => array_slice($argv, 2), 'message' => $message]) . "\n", FILE_APPEND | LOCK_EX);
