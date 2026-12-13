<?php

declare(strict_types=1);

namespace AltchaService\Tests\Support;

/** A received mail taken apart: decoded headers and the decoded text of the base64 body. */
final class Message
{
    /**
     * @param array<string, string> $headers names in lower case, encoded words decoded
     */
    private function __construct(public readonly array $headers, public readonly string $body)
    {
    }

    public static function parse(string $raw): self
    {
        $raw = str_replace("\r\n", "\n", $raw);
        [$head, $body] = array_pad(explode("\n\n", $raw, 2), 2, '');
        // unfold continuation lines, then decode the encoded words
        $head = (string) preg_replace('/\n[ \t]+/', ' ', $head);
        $headers = [];
        foreach (explode("\n", $head) as $line) {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $headers[strtolower($name)] = self::decodeWords(trim($value));
            }
        }
        return new self($headers, (string) base64_decode(str_replace("\n", '', $body), true));
    }

    public static function decodeWords(string $value): string
    {
        $joined = (string) preg_replace('/\?=\s+=\?/', '?==?', $value);
        $decode = static fn (array $match): string => (string) base64_decode($match[1]);
        return (string) preg_replace_callback('/=\?UTF-8\?B\?([A-Za-z0-9+\/=]*)\?=/', $decode, $joined);
    }
}
