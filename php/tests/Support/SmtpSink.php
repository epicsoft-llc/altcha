<?php

declare(strict_types=1);

namespace AltchaService\Tests\Support;

/** Runs smtp-sink.php and reads what it received. */
final class SmtpSink
{
    private function __construct(private readonly Process $process, public readonly int $port, private readonly string $messages)
    {
    }

    public static function start(string $mechanisms = 'plain'): self
    {
        $port = Process::freePort();
        $messages = (string) tempnam(sys_get_temp_dir(), 'altcha-sink-');
        $process = Process::php([__DIR__ . '/smtp-sink.php', (string) $port, $messages, $mechanisms]);
        Process::waitForPort($port, $process);
        return new self($process, $port, $messages);
    }

    /**
     * @return list<array{from: string, to: list<string>, user: ?string, data: string}>
     */
    public function messages(): array
    {
        $messages = [];
        foreach (file($this->messages, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $message = json_decode($line, true);
            assert(is_array($message));
            /** @var array{from: string, to: list<string>, user: ?string, data: string} $message */
            $messages[] = $message;
        }
        return $messages;
    }

    public function stop(): void
    {
        $this->process->stop();
        @unlink($this->messages);
    }
}
