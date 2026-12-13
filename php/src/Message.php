<?php

declare(strict_types=1);

namespace AltchaService;

/**
 * The mail for a form submission, as mail.js of the Docker image builds it. Subject and body go out base64 encoded:
 * that settles line length, dot stuffing and character sets at once, and no visitor input ever reaches a header in
 * readable form. Reply-To is the one exception, and only after a strict address check.
 */
final class Message
{
    private const MAX_SUBJECT = 200;
    // what MAIL_ADDRESS allows before the @, on both sides - masks rather too much than too little
    private const ADDRESS = '/[^\s@<>,;:"()[\]\\\\]+@[^\s@<>,;:"()[\]\\\\]+/';

    /**
     * @param list<array{string, string}> $extra headers after the standard ones, values single-line and safe
     */
    private function __construct(
        public readonly string $from,
        public readonly string $fromName,
        public readonly string $to,
        public readonly string $subject,
        public readonly string $date,
        public readonly string $messageId,
        public readonly array $extra,
        public readonly string $body,
    ) {
    }

    /**
     * Every field in the order it came, then the site, the page and the time.
     *
     * @param array<string, string> $fields without the solution and the honeypot
     */
    public static function forSubmission(MailSettings $mail, Site $site, string $origin, array $fields, \DateTimeImmutable $now): self
    {
        $subjectText = Text::clean($fields['subject'] ?? '', self::MAX_SUBJECT);
        $lines = [];
        foreach ($fields as $name => $value) {
            $lines[] = $name . ': ' . preg_replace('/\r\n?/', "\n", $value);
        }
        $utc = $now->setTimezone(new \DateTimeZone('UTC'));
        array_push($lines, '', '--', 'Site: ' . $site->name, 'Origin: ' . $origin, 'Received: ' . $utc->format('Y-m-d\TH:i:s.v\Z'));
        $extra = [['X-Altcha-Site', $site->name]];
        $replyTo = self::replyTo($fields);
        if ($replyTo !== '') {
            $extra[] = ['Reply-To', $replyTo];
        }
        $subject = trim($site->subjectPrefix . ' ' . ($subjectText === '' ? 'Form submission' : $subjectText));
        $body = str_replace("\n", "\r\n", implode("\n", $lines)) . "\r\n";
        $domain = substr($mail->from, (int) strrpos($mail->from, '@') + 1);

        return new self(
            $mail->from,
            $mail->fromName,
            (string) $site->recipient,
            $subject,
            $utc->format('D, d M Y H:i:s') . ' +0000',
            '<' . self::uuid() . '@' . $domain . '>',
            $extra,
            chunk_split(base64_encode($body), 76, "\r\n"),
        );
    }

    /**
     * The visitor's address for Reply-To - only a plain address, nothing that could end a header line.
     *
     * @param array<string, string> $fields
     */
    public static function replyTo(array $fields): string
    {
        $email = trim($fields['email'] ?? '');
        return preg_match(Config::MAIL_ADDRESS, $email) === 1 ? $email : '';
    }

    /** Error texts of the mail server go to the log - an address in them, maybe the visitor's, does not. */
    public static function withoutAddresses(string $text): string
    {
        return (string) preg_replace(self::ADDRESS, '<address>', $text);
    }

    /**
     * RFC 2047 caps an encoded word at 75 characters; longer text becomes several words, on folded lines for SMTP and
     * separated by spaces for mail(), which writes the Subject line itself. Splitting by characters keeps multi-byte
     * sequences whole.
     */
    public static function encodeHeader(string $value, string $separator = "\r\n "): string
    {
        $words = [];
        $chunk = '';
        preg_match_all('/./su', $value, $characters);
        foreach ($characters[0] as $char) {
            if (strlen($chunk . $char) > 45) {
                $words[] = $chunk;
                $chunk = '';
            }
            $chunk .= $char;
        }
        if ($chunk !== '' || $words === []) {
            $words[] = $chunk;
        }
        return implode($separator, array_map(static fn (string $word): string => '=?UTF-8?B?' . base64_encode($word) . '?=', $words));
    }

    /** The whole message for the DATA command of SMTP. */
    public function render(): string
    {
        $head = [['From', $this->fromHeader("\r\n ")], ['To', $this->to], ['Subject', self::encodeHeader($this->subject)], ...$this->standard()];
        return implode("\r\n", array_map(static fn (array $header): string => $header[0] . ': ' . $header[1], $head)) . "\r\n\r\n" . $this->body;
    }

    /**
     * The headers for mail(), which takes To and Subject separately.
     *
     * @return array<string, string>
     */
    public function mailHeaders(): array
    {
        $headers = ['From' => $this->fromHeader(' ')];
        foreach ($this->standard() as [$name, $value]) {
            $headers[$name] = $value;
        }
        return $headers;
    }

    /** @return list<array{string, string}> */
    private function standard(): array
    {
        return [
            ['Date', $this->date],
            ['Message-ID', $this->messageId],
            ['MIME-Version', '1.0'],
            ['Content-Type', 'text/plain; charset=UTF-8'],
            ['Content-Transfer-Encoding', 'base64'],
            ...$this->extra,
        ];
    }

    private function fromHeader(string $separator): string
    {
        return $this->fromName === '' ? $this->from : self::encodeHeader($this->fromName, $separator) . ' <' . $this->from . '>';
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
