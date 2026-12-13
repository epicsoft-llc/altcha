<?php

declare(strict_types=1);

namespace AltchaService\Tests\Support;

/** A small HTTP client for the tests against the built-in server. */
final class Http
{
    /**
     * @param non-empty-string $method
     * @param array<string, string> $headers
     */
    public static function request(string $method, string $url, array $headers = [], ?string $body = null): HttpResponse
    {
        $curl = curl_init($url);
        assert($curl !== false);
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }
        // curl adds Expect: 100-continue to larger bodies, which the built-in server does not answer
        $lines[] = 'Expect:';
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_NOBODY => $method === 'HEAD',
        ]);
        if ($body !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        }
        $raw = curl_exec($curl);
        if (!is_string($raw)) {
            throw new \RuntimeException('request failed: ' . curl_error($curl));
        }
        $headerSize = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $parsed = [];
        foreach (explode("\r\n", substr($raw, 0, $headerSize)) as $line) {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $parsed[strtolower(trim($name))] = trim($value);
            }
        }
        return new HttpResponse($status, $parsed, substr($raw, $headerSize));
    }

    /**
     * @param array<string, mixed> $fields
     */
    public static function postJson(string $url, string $origin, array $fields): HttpResponse
    {
        return self::request('POST', $url, ['Origin' => $origin, 'Content-Type' => 'application/json'], (string) json_encode($fields));
    }
}
