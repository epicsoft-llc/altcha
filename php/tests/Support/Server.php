<?php

declare(strict_types=1);

namespace AltchaService\Tests\Support;

/** The edition in PHP's built-in server, with public/index.php as router - as a host's rewrite rule sends every request there. */
final class Server
{
    private function __construct(private readonly Process $process, public readonly string $base)
    {
    }

    /**
     * @param array<string, string> $ini settings for the server process
     */
    public static function start(string $configFile, array $ini = []): self
    {
        $port = Process::freePort();
        $root = dirname(__DIR__, 2);
        $arguments = [];
        foreach ($ini as $name => $value) {
            array_push($arguments, '-d', "{$name}={$value}");
        }
        array_push($arguments, '-S', "127.0.0.1:{$port}", '-t', $root . '/public', $root . '/public/index.php');
        $process = Process::php($arguments, ['ALTCHA_CONFIG' => $configFile]);
        Process::waitForPort($port, $process);
        return new self($process, "http://127.0.0.1:{$port}");
    }

    public function log(): string
    {
        return $this->process->log();
    }

    public function stop(): void
    {
        $this->process->stop();
    }
}
