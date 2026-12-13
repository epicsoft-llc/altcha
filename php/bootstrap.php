<?php

declare(strict_types=1);

// The classes in src/ without Composer: the edition has no runtime dependency, so a plain copy or git clone runs as is.
spl_autoload_register(static function (string $class): void {
    $prefix = 'AltchaService\\';
    if (str_starts_with($class, $prefix)) {
        $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
