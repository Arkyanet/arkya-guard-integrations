<?php

declare(strict_types=1);

namespace Pterodactyl\BlueprintFramework\Extensions\ipguard\Services;

final class AllocationMatcher
{
    public function match(array $allocations, array $ips): array
    {
        if (isset($ips['items']) && is_array($ips['items'])) {
            $ips = $ips['items'];
        }
        $leased = [];
        foreach ($ips as $ip) {
            if (!is_array($ip) || !is_string($ip['id'] ?? null) || !is_string($ip['ip'] ?? null)) {
                continue;
            }
            if (($ip['status'] ?? null) === 'DELETED') {
                continue;
            }
            $leased[trim($ip['ip'])] = $ip;
        }

        $matches = [];
        foreach ($allocations as $allocation) {
            if (!is_array($allocation) || !is_numeric($allocation['port'] ?? null)) {
                continue;
            }
            $ip = null;
            foreach ([$allocation['ip'] ?? null, $allocation['ip_alias'] ?? null] as $candidate) {
                if (is_string($candidate) && isset($leased[trim($candidate)])) {
                    $ip = $leased[trim($candidate)];
                    break;
                }
            }
            if ($ip === null) {
                continue;
            }
            $matches[] = [
                'allocationId' => isset($allocation['id']) ? (int) $allocation['id'] : null,
                'serverId' => isset($allocation['server_id']) ? (int) $allocation['server_id'] : null,
                'address' => trim($ip['ip']),
                'port' => (int) $allocation['port'],
                'ipId' => $ip['id'],
                'ip' => $ip,
                'row' => PortTable::profileFor(is_array($ip['ports'] ?? null) ? $ip['ports'] : [], (int) $allocation['port']),
            ];
        }

        return $matches;
    }
}
