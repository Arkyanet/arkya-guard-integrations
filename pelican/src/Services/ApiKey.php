<?php

declare(strict_types=1);

namespace ProtectedIps\Pelican\Services;

final class ApiKey
{
    private const PATTERN = '/^agk_[A-Za-z0-9_-]{8,200}$/';

    public static function normalise(#[\SensitiveParameter] string $value): string
    {
        $key = trim($value);
        if (preg_match(self::PATTERN, $key) !== 1) {
            throw new \InvalidArgumentException('The API key must be an agk_ key.');
        }

        return $key;
    }

    public static function mask(#[\SensitiveParameter] string $key): string
    {
        $body = substr($key, 4);

        return strlen($body) < 8 ? 'agk_…' : 'agk_…' . substr($key, -4);
    }

    public static function fingerprint(#[\SensitiveParameter] string $key): string
    {
        return substr(hash('sha256', 'arkya-guard-pelican:' . $key), 0, 16);
    }
}
