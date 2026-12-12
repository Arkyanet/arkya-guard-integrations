<?php

declare(strict_types=1);

namespace Pterodactyl\BlueprintFramework\Extensions\ipguard\Services;

final class ApiUrl
{
    public const PRODUCTION = 'https://api.arkya.gg';

    public static function resolve(mixed $value): string
    {
        if (!is_string($value)) {
            return self::PRODUCTION;
        }
        $value = rtrim(trim($value), '/');
        $pattern = '#^(https://[A-Za-z0-9.-]+|http://(127\.0\.0\.1|localhost))(:\d{1,5})?$#D';

        return preg_match($pattern, $value) === 1 ? $value : self::PRODUCTION;
    }
}
