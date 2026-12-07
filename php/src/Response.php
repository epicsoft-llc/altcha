<?php

declare(strict_types=1);

namespace AltchaService;

/** Status, headers and body of an answer, sent once at the end. */
final class Response
{
    private const COMMON = ['Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff'];

    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly array $headers = [],
        public readonly string $body = '',
    ) {
    }

    /**
     * @param array<string, mixed> $body
     */
    public static function json(int $status, array $body): self
    {
        $json = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return new self($status, ['Content-Type' => 'application/json; charset=utf-8'] + self::COMMON, $json === false ? '{"ok":false}' : $json);
    }

    public static function refused(int $status, string $reason): self
    {
        return self::json($status, ['ok' => false, 'error' => $reason]);
    }

    public static function redirect(string $location): self
    {
        return new self(303, ['Location' => $location, 'Cache-Control' => 'no-store']);
    }

    /**
     * @param array<string, string> $headers added, an existing header of the same name wins
     */
    public function with(array $headers): self
    {
        return new self($this->status, $this->headers + $headers, $this->body);
    }

    public function send(bool $head): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }
        if (!$head && $this->body !== '') {
            echo $this->body;
        }
    }
}
