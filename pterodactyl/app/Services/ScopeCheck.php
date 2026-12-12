<?php

declare(strict_types=1);

namespace Pterodactyl\BlueprintFramework\Extensions\ipguard\Services;

use Arkya\Guard\Client;

final class ScopeCheck
{
    public const REQUIRED = ['guard.ips:read', 'guard.ips:write', 'guard.whitelabel:read'];

    public static function run(Client $client): array
    {
        $scopes = $client->key()['scopes'] ?? [];
        $scopes = is_array($scopes) ? $scopes : [];
        $missing = array_values(array_diff(self::REQUIRED, $scopes));
        $count = in_array('guard.ips:read', $scopes, true) ? count($client->ips()) : 0;

        return ['ips' => $count, 'missing' => $missing];
    }
}
