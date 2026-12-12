<?php

declare(strict_types=1);

namespace Pterodactyl\BlueprintFramework\Extensions\ipguard\Services;

interface Locker
{
    public function run(string $key, int $seconds, int $waitSeconds, \Closure $callback): mixed;
}
