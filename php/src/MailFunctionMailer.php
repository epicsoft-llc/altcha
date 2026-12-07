<?php

declare(strict_types=1);

namespace AltchaService;

/**
 * Delivery through PHP's mail(), the way most web hosting sends mail: the host's sendmail takes the message, with the
 * sender address as envelope sender, so SPF and bounces follow the configured address.
 */
final class MailFunctionMailer implements Mailer
{
    public function __construct(private readonly MailSettings $settings)
    {
    }

    public function send(Message $message): void
    {
        // the address passed Config::MAIL_ADDRESS - no space, quote or line break can reach the sendmail command line
        $accepted = mail($message->to, Message::encodeHeader($message->subject, ' '), $message->body, $message->mailHeaders(), '-f' . $this->settings->from);
        if (!$accepted) {
            throw new MailError('mail() did not accept the message: ' . (error_get_last()['message'] ?? 'no reason given'));
        }
    }
}
