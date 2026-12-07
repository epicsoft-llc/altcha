<?php

declare(strict_types=1);

namespace AltchaService;

/**
 * The widget files in widget/: what the Docker image serves under the same paths, written there by
 * tools/build-widget.mjs. They go through PHP rather than straight from the web server, because a module script loaded
 * from another origin needs CORS headers, which a host's static file handling does not send.
 */
final class Widgets
{
    private const HEADERS = [
        'Cache-Control' => 'public, max-age=86400',
        'Access-Control-Allow-Origin' => '*',
        'Cross-Origin-Resource-Policy' => 'cross-origin',
        'X-Content-Type-Options' => 'nosniff',
    ];

    /**
     * @param array<string, array{file: string, type: string, etag: string}> $files by path
     */
    private function __construct(private readonly string $dir, private readonly array $files)
    {
    }

    public static function load(string $dir): self
    {
        $manifest = is_file($dir . '/manifest.json') ? json_decode((string) file_get_contents($dir . '/manifest.json'), true) : null;
        $files = [];
        foreach (is_array($manifest) && is_array($manifest['files'] ?? null) ? $manifest['files'] : [] as $path => $entry) {
            $file = is_array($entry) ? ($entry['file'] ?? null) : null;
            $type = is_array($entry) ? ($entry['type'] ?? null) : null;
            $etag = is_array($entry) ? ($entry['etag'] ?? null) : null;
            if (is_string($path) && is_string($file) && is_string($type) && is_string($etag)) {
                $files[$path] = ['file' => $file, 'type' => $type, 'etag' => $etag];
            }
        }
        return new self($dir, $files);
    }

    public function has(string $path): bool
    {
        return isset($this->files[$path]);
    }

    public function serve(string $path, Request $request): Response
    {
        $entry = $this->files[$path];
        $headers = ['Content-Type' => $entry['type'], 'ETag' => $entry['etag']] + self::HEADERS;
        if ($request->header('if-none-match') === $entry['etag']) {
            return new Response(304, $headers);
        }
        $body = file_get_contents($this->dir . '/' . $entry['file']);
        if ($body === false) {
            throw new \RuntimeException("widget file missing: {$entry['file']}");
        }
        return new Response(200, $headers, $body);
    }
}
