<?php

declare(strict_types=1);

namespace AltchaService\Tests\Support;

final class HttpResponse
{
    /**
     * @param array<string, string> $headers names in lower case
     */
    public function __construct(public readonly int $status, public readonly array $headers, public readonly string $body)
    {
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /** @return array<string, mixed> */
    public function json(): array
    {
        $data = json_decode($this->body, true);
        if (!is_array($data)) {
            throw new \RuntimeException("not a JSON object: {$this->body}");
        }
        /** @var array<string, mixed> $data */
        return $data;
    }

    public function error(): mixed
    {
        return $this->json()['error'] ?? null;
    }
}
