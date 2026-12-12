<?php

declare(strict_types=1);

namespace ProtectedIps\Pelican\Services;

final class AllocationMatcher
{
    public function match(array $allocations, array $ips): array
    {
        $byAddress = [];
        foreach ($ips as $ip) {
            if (!is_array($ip) || !is_string($ip['id'] ?? null) || !is_string($ip['ip'] ?? null)) {
                continue;
            }
            if (($ip['status'] ?? null) === 'DELETED') {
                continue;
            }
            $byAddress[trim($ip['ip'])] = $ip;
        }

        $matches = [];
        foreach ($allocations as $allocation) {
            if (!is_array($allocation) || !isset($allocation['id'], $allocation['ip'], $allocation['port'])) {
                continue;
            }
            $address = trim((string) $allocation['ip']);
            $ip = $byAddress[$address] ?? null;
            if ($ip === null) {
                continue;
            }
            $port = (int) $allocation['port'];
            $ports = is_array($ip['ports'] ?? null) ? $ip['ports'] : [];
            $matches[] = [
                'id' => (int) $allocation['id'],
                'ip' => $address,
                'port' => $port,
                'address' => $address . ':' . $port,
                'ipId' => $ip['id'],
                'ipStatus' => is_string($ip['status'] ?? null) ? $ip['status'] : null,
                'ports' => $ports,
                'profile' => PortTable::profileFor($ports, $port),
            ] + $allocation;
        }

        return $matches;
    }
}
