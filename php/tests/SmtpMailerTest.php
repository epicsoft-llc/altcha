<?php

declare(strict_types=1);

namespace AltchaService\Tests;

use AltchaService\MailError;
use AltchaService\MailSettings;
use AltchaService\Message;
use AltchaService\Site;
use AltchaService\SmtpMailer;
use AltchaService\Tests\Support\Message as Received;
use AltchaService\Tests\Support\SmtpSink;
use PHPUnit\Framework\TestCase;

final class SmtpMailerTest extends TestCase
{
    private ?SmtpSink $sink = null;

    protected function tearDown(): void
    {
        $this->sink?->stop();
    }

    public function testDeliversToARelay(): void
    {
        $sink = $this->sink('none');

        (new SmtpMailer(self::settings($sink, 'none')))->send(self::message(['message' => ".hidden\r\n.\r\nend"]));

        $messages = $sink->messages();
        self::assertCount(1, $messages);
        self::assertSame('MAIL FROM:<forms@example.com>', $messages[0]['from']);
        self::assertSame(['office@example.com'], $messages[0]['to']);
        // dot stuffing: lines that start with a dot arrive as sent
        self::assertStringContainsString("message: .hidden\r\n.\r\nend", Received::parse($messages[0]['data'])->body);
    }

    public function testSignsInWithAuthPlain(): void
    {
        $sink = $this->sink('plain');

        (new SmtpMailer(self::settings($sink, 'none', 'user', 'secret')))->send(self::message());

        self::assertSame('user', $sink->messages()[0]['user']);
    }

    public function testSignsInWithAuthLogin(): void
    {
        $sink = $this->sink('login');

        (new SmtpMailer(self::settings($sink, 'none', 'user', 'secret')))->send(self::message());

        self::assertSame('user', $sink->messages()[0]['user']);
    }

    public function testReportsARefusedRecipient(): void
    {
        $sink = $this->sink('none');

        $this->expectException(MailError::class);
        $this->expectExceptionMessage('RCPT TO -> 550 5.1.1 <blocked@example.com>: Recipient address rejected');

        (new SmtpMailer(self::settings($sink, 'none')))->send(self::message([], 'blocked@example.com'));
    }

    public function testReportsWrongCredentialsWithoutThem(): void
    {
        $sink = $this->sink('plain');

        try {
            (new SmtpMailer(self::settings($sink, 'none', 'user', 'wrong')))->send(self::message());
            self::fail('no MailError');
        } catch (MailError $e) {
            self::assertSame('AUTH PLAIN -> 535 5.7.8 authentication failed', $e->getMessage());
        }
    }

    public function testRefusesToGoOnWithoutStarttls(): void
    {
        $sink = $this->sink('none');

        $this->expectException(MailError::class);
        $this->expectExceptionMessage('the server does not offer STARTTLS');

        (new SmtpMailer(self::settings($sink, 'starttls')))->send(self::message());
    }

    public function testReportsAServerThatIsNotThere(): void
    {
        $this->expectException(MailError::class);
        $this->expectExceptionMessage('connection failed');

        (new SmtpMailer(new MailSettings('smtp', 'forms@example.com', '', '127.0.0.1', 1, 'none', '127.0.0.1', '', '', 'altcha', 2)))->send(self::message());
    }

    private function sink(string $mechanisms): SmtpSink
    {
        return $this->sink = SmtpSink::start($mechanisms);
    }

    private static function settings(SmtpSink $sink, string $security, string $username = '', string $password = ''): MailSettings
    {
        return new MailSettings('smtp', 'forms@example.com', 'Forms', '127.0.0.1', $sink->port, $security, '127.0.0.1', $username, $password, 'altcha', 5);
    }

    /**
     * @param array<string, string> $fields
     */
    private static function message(array $fields = ['message' => 'Hello'], string $recipient = 'office@example.com'): Message
    {
        $site = new Site('example', ['https://example.com'], $recipient, '', 200, null, null, true);
        return Message::forSubmission(new MailSettings('smtp', 'forms@example.com', 'Forms'), $site, 'https://example.com', $fields, new \DateTimeImmutable());
    }
}
