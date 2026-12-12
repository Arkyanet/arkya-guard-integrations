<?php

declare(strict_types=1);

namespace Pterodactyl\BlueprintFramework\Extensions\ipguard\Services;

use Arkya\Guard\ApiException;

final class NoWait
{
    public static function sleeper(): \Closure
    {
        return static function (int $seconds): void {
            throw new ApiException('guard.rateLimited', 'Rate limited by the API.', 429, $seconds);
        };
    }
}
