<?php

declare(strict_types=1);

namespace AltchaService;

/**
 * A minimal SMTP client, as smtp.js of the Docker image: one message per connection, STARTTLS (587), implicit TLS (465)
 * or plain for a relay on the same host, AUTH PLAIN or LOGIN. Certificates are always verified - against tlsServername
 * when the host is reached by a different name than the one in its certificate.
 */
final class SmtpMailer implements Mailer
{
    private const MAX_REPLY_LINES = 100;
    private const CRYPTO = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;

    /** @var resource|null */
    private $socket = null;

    public function __construct(private readonly MailSettings $settings)
    {
    }

    public function send(Message $message): void
    {
        $settings = $this->settings;
        $ipAddress = filter_var($settings->tlsServername, FILTER_VALIDATE_IP) !== false;
        $context = stream_context_create(['ssl' => [
            'peer_name' => $settings->tlsServername,
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            // SNI carries host names only (RFC 6066); for an address the certificate is still checked against it
            'SNI_enabled' => !$ipAddress,
            'crypto_method' => self::CRYPTO,
        ]]);
        $host = filter_var($settings->host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? "[{$settings->host}]" : $settings->host;
        $scheme = $settings->security === 'tls' ? 'tls' : 'tcp';
        $errorCode = 0;
        $errorText = '';
        $address = "{$scheme}://{$host}:{$settings->port}";
        $socket = @stream_socket_client($address, $errorCode, $errorText, $settings->timeoutSeconds, STREAM_CLIENT_CONNECT, $context);
        if ($socket === false) {
            throw new MailError('connection failed: ' . ($errorText !== '' ? $errorText : 'no reason given'));
        }
        stream_set_timeout($socket, $settings->timeoutSeconds);
        $this->socket = $socket;

        try {
            $this->command(null, 'greeting', [220]);
            $ehlo = $this->command('EHLO ' . $settings->helo, 'EHLO', [250]);
            if ($settings->security === 'starttls') {
                if (!in_array('STARTTLS', self::extensions($ehlo), true)) {
                    throw new MailError('the server does not offer STARTTLS');
                }
                $this->command('STARTTLS', 'STARTTLS', [220]);
                if (@stream_socket_enable_crypto($socket, true, self::CRYPTO) !== true) {
                    throw new MailError('the TLS handshake failed: ' . (error_get_last()['message'] ?? 'no reason given'));
                }
                $ehlo = $this->command('EHLO ' . $settings->helo, 'EHLO', [250]);
            }
            if ($settings->username !== '') {
                $this->authenticate($ehlo);
            }
            $this->command("MAIL FROM:<{$settings->from}>", 'MAIL FROM', [250]);
            $this->command("RCPT TO:<{$message->to}>", 'RCPT TO', [250, 251]);
            $this->command('DATA', 'DATA', [354]);
            $data = (string) preg_replace('/\r\n$/D', '', $message->render());
            $this->command(preg_replace('/^\./m', '..', $data) . "\r\n.", 'message', [250]);
            try {
                $this->command('QUIT', 'QUIT', [221]);
            } catch (MailError) {
                // the message is accepted, a server that hangs up early changes nothing
            }
        } finally {
            fclose($socket);
            $this->socket = null;
        }
    }

    /**
     * @param list<string> $ehlo
     */
    private function authenticate(array $ehlo): void
    {
        $auth = '';
        foreach (self::extensions($ehlo) as $extension) {
            if (str_starts_with($extension, 'AUTH ')) {
                $auth = $extension;
            }
        }
        $mechanisms = array_slice(preg_split('/\s+/', $auth) ?: [], 1);
        $username = $this->settings->username;
        $password = $this->settings->password;
        if (in_array('PLAIN', $mechanisms, true)) {
            $this->command('AUTH PLAIN ' . base64_encode("\0{$username}\0{$password}"), 'AUTH PLAIN', [235]);
        } elseif (in_array('LOGIN', $mechanisms, true)) {
            $this->command('AUTH LOGIN', 'AUTH LOGIN', [334]);
            $this->command(base64_encode($username), 'AUTH LOGIN username', [334]);
            $this->command(base64_encode($password), 'AUTH LOGIN password', [235]);
        } else {
            throw new MailError('the server offers neither AUTH PLAIN nor AUTH LOGIN');
        }
    }

    /**
     * Sends a line - none for the greeting - and reads the reply. Errors name the command by its label, never the raw
     * line: an AUTH line carries the credentials.
     *
     * @param list<int> $expected
     * @return list<string> the lines of the reply
     */
    private function command(?string $line, string $label, array $expected): array
    {
        if ($line !== null) {
            $this->write($line . "\r\n");
        }
        $lines = [];
        while (count($lines) < self::MAX_REPLY_LINES) {
            $read = $this->socket === null ? false : fgets($this->socket, 4096);
            if ($read === false) {
                $timedOut = $this->socket !== null && stream_get_meta_data($this->socket)['timed_out'];
                throw new MailError($timedOut ? 'timeout' : 'connection closed by the server');
            }
            $lines[] = $reply = rtrim($read, "\r\n");
            // "250-..." continues a reply, "250 ..." or a bare "250" ends it
            if (preg_match('/^\d{3}(?: |$)/D', $reply) === 1) {
                if (!in_array((int) substr($reply, 0, 3), $expected, true)) {
                    throw new MailError("{$label} -> {$reply}");
                }
                return $lines;
            }
        }
        throw new MailError("{$label} -> a reply without end");
    }

    private function write(string $data): void
    {
        $written = 0;
        while ($written < strlen($data)) {
            $count = $this->socket === null ? false : fwrite($this->socket, substr($data, $written));
            if ($count === false || $count === 0) {
                throw new MailError('connection closed by the server');
            }
            $written += $count;
        }
    }

    /**
     * @param list<string> $ehlo
     * @return list<string>
     */
    private static function extensions(array $ehlo): array
    {
        return array_map(static fn (string $line): string => strtoupper(substr($line, 4)), array_slice($ehlo, 1));
    }
}
