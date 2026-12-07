<?php

declare(strict_types=1);

namespace AltchaService;

/** String helpers that work without mbstring, which not every host has. */
final class Text
{
    private const CONTROL = '/[\x00-\x1f\x7f]/';

    /** Invalid UTF-8 replaced, as Node does when it decodes a request: what follows can rely on valid text. */
    public static function scrub(string $text): string
    {
        if (preg_match('//u', $text) === 1) {
            return $text;
        }
        if (function_exists('mb_scrub')) {
            return mb_scrub($text, 'UTF-8');
        }
        return (string) preg_replace('/[\x80-\xff]/', "\u{FFFD}", $text);
    }

    /** Length in characters; the text has to be valid UTF-8. */
    public static function length(string $text): int
    {
        $count = preg_match_all('/./su', $text);
        return $count === false ? strlen($text) : $count;
    }

    /** At most $max characters, cut at a character boundary. */
    public static function cut(string $text, int $max): string
    {
        return preg_match('/^.{0,' . $max . '}/su', $text, $match) === 1 ? $match[0] : substr($text, 0, $max);
    }

    public static function hasControl(string $text): bool
    {
        return preg_match(self::CONTROL, $text) === 1;
    }

    /** Control characters as spaces, trimmed, at most $max characters - for a value that ends up in a header. */
    public static function clean(string $text, int $max): string
    {
        return self::cut(trim((string) preg_replace(self::CONTROL, ' ', $text)), $max);
    }
}
