<?php

declare(strict_types=1);

namespace AltchaService\Tests\Support;

final class TempDir
{
    public static function create(): string
    {
        $dir = sys_get_temp_dir() . '/altcha-test-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        return $dir;
    }

    public static function remove(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $files = new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS);
        $entries = new \RecursiveIteratorIterator($files, \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            assert($entry instanceof \SplFileInfo);
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($dir);
    }

    /**
     * A configuration file in the directory, written as PHP like an operator would.
     *
     * @param array<string, mixed> $config
     */
    public static function writeConfig(string $dir, array $config): string
    {
        $file = $dir . '/altcha-config.php';
        file_put_contents($file, '<?php return ' . var_export($config, true) . ";\n");
        return $file;
    }
}
