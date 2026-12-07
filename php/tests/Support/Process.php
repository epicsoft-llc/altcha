<?php

declare(strict_types=1);

namespace AltchaService\Tests\Support;

/** A PHP process for a test - the built-in server or the SMTP sink - with its output in a file. */
final class Process
{
    /**
     * @param resource $handle
     */
    private function __construct(private $handle, public readonly string $logFile)
    {
    }

    /**
     * @param list<string> $arguments for PHP_BINARY
     * @param array<string, string> $environment added to this process's
     */
    public static function php(array $arguments, array $environment = []): self
    {
        $logFile = (string) tempnam(sys_get_temp_dir(), 'altcha-process-');
        $handle = proc_open(
            [PHP_BINARY, ...$arguments],
            [0 => ['pipe', 'r'], 1 => ['file', $logFile, 'a'], 2 => ['file', $logFile, 'a']],
            $pipes,
            null,
            $environment + getenv(),
        );
        if (!is_resource($handle)) {
            throw new \RuntimeException('process did not start: ' . implode(' ', $arguments));
        }
        return new self($handle, $logFile);
    }

    public function log(): string
    {
        return (string) file_get_contents($this->logFile);
    }

    public function stop(): void
    {
        proc_terminate($this->handle);
        proc_close($this->handle);
        @unlink($this->logFile);
    }

    public static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        assert($socket !== false);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    public static function waitForPort(int $port, self $process): void
    {
        for ($attempt = 0; $attempt < 100; $attempt++) {
            $connection = @stream_socket_client("tcp://127.0.0.1:{$port}", $errorCode, $errorText, 1);
            if ($connection !== false) {
                fclose($connection);
                return;
            }
            usleep(50000);
        }
        throw new \RuntimeException("nothing listens on port {$port}: {$process->log()}");
    }
}
