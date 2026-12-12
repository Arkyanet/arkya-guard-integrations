<?php

declare(strict_types=1);

namespace ArkyaGuard\Whmcs;

final class Lang
{
    private const FALLBACK = 'english';

    private static array $strings = [];

    public static function resolve(mixed ...$candidates): string
    {
        $candidates[] = $GLOBALS['CONFIG']['Language'] ?? null;
        foreach ($candidates as $candidate) {
            $language = strtolower(trim(is_string($candidate) ? $candidate : ''));
            if (preg_match('/^[a-z0-9]{2,32}$/', $language) === 1 && is_file(self::file($language))) {
                return $language;
            }
        }

        return self::FALLBACK;
    }

    public static function has(string $language, string $key): bool
    {
        return isset(self::strings($language)[$key]) || isset(self::strings(self::FALLBACK)[$key]);
    }

    public static function get(string $language, string $key, array $vars = []): string
    {
        $text = self::strings($language)[$key] ?? self::strings(self::FALLBACK)[$key] ?? $key;
        foreach ($vars as $name => $value) {
            $text = str_replace(':' . $name, (string) $value, $text);
        }

        return $text;
    }

    private static function strings(string $language): array
    {
        if (!isset(self::$strings[$language])) {
            $file = self::file($language);
            self::$strings[$language] = is_file($file)
                ? (static function (string $file): array {
                    $_LANG = [];
                    include $file;

                    return $_LANG;
                })($file)
                : [];
        }

        return self::$strings[$language];
    }

    private static function file(string $language): string
    {
        return dirname(__DIR__) . '/lang/' . $language . '.php';
    }
}
