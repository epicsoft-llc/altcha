<?php

// An SMTP server for the tests: one connection at a time, every message appended as a JSON line to the file in the
// second argument. It listens on the port in the first argument. A recipient blocked@ is refused with its address in the
// reply, as mail servers do. The third argument picks the AUTH mechanisms it offers: 'plain', 'login' or 'none'.
// Credentials are user / secret.

declare(strict_types=1);

/** @var list<string> $arguments */
$arguments = is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [];
[, $port, $messages, $mechanisms] = $arguments + [1 => '0', 2 => 'messages.jsonl', 3 => 'plain'];
$server = stream_socket_server("tcp://127.0.0.1:{$port}", $errorCode, $errorText);
if ($server === false) {
    fwrite(STDERR, "cannot listen: {$errorText}\n");
    exit(1);
}
$offer = match ($mechanisms) {
    'plain' => "250-AUTH PLAIN LOGIN\r\n",
    'login' => "250-AUTH LOGIN\r\n",
    default => '',
};

while (is_resource($server)) {
    $connection = @stream_socket_accept($server, -1);
    if ($connection === false) {
        continue;
    }
    $read = static function () use ($connection): ?string {
        $line = fgets($connection);
        return $line === false ? null : rtrim($line, "\r\n");
    };
    fwrite($connection, "220 sink ESMTP\r\n");
    $current = ['from' => '', 'to' => [], 'user' => null, 'data' => ''];
    while (($line = $read()) !== null) {
        $verb = strtoupper(substr($line, 0, 4));
        if ($verb === 'EHLO') {
            fwrite($connection, "250-sink\r\n{$offer}250 SIZE 1000000\r\n");
        } elseif (str_starts_with(strtoupper($line), 'AUTH PLAIN ')) {
            $parts = explode("\0", (string) base64_decode(substr($line, 11)));
            $ok = ($parts[1] ?? '') === 'user' && ($parts[2] ?? '') === 'secret';
            $current['user'] = $ok ? 'user' : null;
            fwrite($connection, $ok ? "235 ok\r\n" : "535 5.7.8 authentication failed\r\n");
        } elseif (strtoupper($line) === 'AUTH LOGIN') {
            fwrite($connection, "334 VXNlcm5hbWU6\r\n");
            $user = base64_decode((string) $read());
            fwrite($connection, "334 UGFzc3dvcmQ6\r\n");
            $ok = $user === 'user' && base64_decode((string) $read()) === 'secret';
            $current['user'] = $ok ? 'user' : null;
            fwrite($connection, $ok ? "235 ok\r\n" : "535 5.7.8 authentication failed\r\n");
        } elseif ($verb === 'MAIL') {
            $current['from'] = $line;
            fwrite($connection, "250 ok\r\n");
        } elseif ($verb === 'RCPT') {
            preg_match('/<([^>]*)>/', $line, $match);
            $address = $match[1] ?? '';
            if (str_starts_with($address, 'blocked@')) {
                fwrite($connection, "550 5.1.1 <{$address}>: Recipient address rejected\r\n");
                continue;
            }
            $current['to'][] = $address;
            fwrite($connection, "250 ok\r\n");
        } elseif ($verb === 'DATA') {
            fwrite($connection, "354 go ahead\r\n");
            $data = [];
            while (($dataLine = $read()) !== null && $dataLine !== '.') {
                $data[] = str_starts_with($dataLine, '..') ? substr($dataLine, 1) : $dataLine;
            }
            $current['data'] = implode("\r\n", $data);
            file_put_contents($messages, json_encode($current) . "\n", FILE_APPEND | LOCK_EX);
            fwrite($connection, "250 queued\r\n");
        } elseif ($verb === 'QUIT') {
            fwrite($connection, "221 bye\r\n");
            break;
        } else {
            fwrite($connection, "502 not implemented\r\n");
        }
    }
    fclose($connection);
}
