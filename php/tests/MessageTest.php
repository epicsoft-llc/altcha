<?php

declare(strict_types=1);

namespace AltchaService\Tests;

use AltchaService\MailSettings;
use AltchaService\Message;
use AltchaService\Site;
use AltchaService\Tests\Support\Message as Received;
use PHPUnit\Framework\TestCase;

final class MessageTest extends TestCase
{
    public function testBuildsTheMailOfTheDockerImage(): void
    {
        $message = self::message(['name' => 'Ada', 'email' => 'ada@example.org', 'subject' => 'Hello', 'message' => "line one\r\nline two"]);
        $mail = Received::parse($message->render());

        self::assertSame('Forms <forms@example.com>', $mail->headers['from']);
        self::assertSame('office@example.com', $mail->headers['to']);
        self::assertSame('[example.com] Hello', $mail->headers['subject']);
        self::assertSame('Sat, 05 Dec 2026 10:20:30 +0000', $mail->headers['date']);
        self::assertMatchesRegularExpression('/^<[0-9a-f-]{36}@example\.com>$/', $mail->headers['message-id']);
        self::assertSame('example', $mail->headers['x-altcha-site']);
        self::assertSame('ada@example.org', $mail->headers['reply-to']);
        self::assertSame('base64', $mail->headers['content-transfer-encoding']);
        $expected = "name: Ada\r\nemail: ada@example.org\r\nsubject: Hello\r\nmessage: line one\r\nline two\r\n\r\n--\r\nSite: example\r\n"
            . "Origin: https://example.com\r\nReceived: 2026-12-05T10:20:30.000Z\r\n";
        self::assertSame($expected, $mail->body);
    }

    public function testFallsBackToAPlainSubject(): void
    {
        $mail = Received::parse(self::message(['subject' => "  \r\n "], '')->render());

        self::assertSame('Form submission', $mail->headers['subject']);
    }

    public function testSetsReplyToOnlyForAPlainAddress(): void
    {
        foreach (["ada@example.org\r\nBcc: eve@example.org", 'Ada <ada@example.org>', 'ada', ''] as $email) {
            self::assertArrayNotHasKey('reply-to', Received::parse(self::message(['email' => $email])->render())->headers, $email);
        }
    }

    public function testSplitsLongSubjectsIntoWordsAtCharacterBoundaries(): void
    {
        $subject = str_repeat('Grüße aus Tiflis ', 10);
        $encoded = Message::encodeHeader($subject);

        foreach (explode("\r\n ", $encoded) as $word) {
            self::assertLessThanOrEqual(75, strlen($word));
            self::assertSame(1, preg_match('//u', (string) base64_decode(substr($word, 10, -2))));
        }
        self::assertSame($subject, Received::decodeWords($encoded));
    }

    public function testGivesMailASingleLineForEveryHeader(): void
    {
        $message = self::message(['subject' => str_repeat('long subject ', 20)]);

        foreach ($message->mailHeaders() as $value) {
            self::assertStringNotContainsString("\n", $value);
        }
        self::assertStringNotContainsString("\n", Message::encodeHeader($message->subject, ' '));
        self::assertArrayNotHasKey('To', $message->mailHeaders());
        self::assertArrayNotHasKey('Subject', $message->mailHeaders());
    }

    public function testKeepsAddressesOutOfTheLog(): void
    {
        self::assertSame('RCPT TO -> 550 5.1.1 <<address>>: rejected', Message::withoutAddresses('RCPT TO -> 550 5.1.1 <ada@example.org>: rejected'));
    }

    /**
     * @param array<string, string> $fields
     */
    private static function message(array $fields, string $prefix = '[example.com]'): Message
    {
        $site = new Site('example', ['https://example.com'], 'office@example.com', $prefix, 200, null, null, true);
        $mail = new MailSettings('smtp', 'forms@example.com', 'Forms');
        return Message::forSubmission($mail, $site, 'https://example.com', $fields, new \DateTimeImmutable('2026-12-05T11:20:30+01:00'));
    }
}
