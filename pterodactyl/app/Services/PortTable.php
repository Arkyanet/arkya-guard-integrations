<?php

declare(strict_types=1);

namespace Pterodactyl\BlueprintFramework\Extensions\ipguard\Services;

use Arkya\Guard\Model\PortProto;
use Arkya\Guard\Model\Profile;

final class PortTable
{
    public static function assign(array $ports, int $port, string $proto, string $profile): array
    {
        self::check($port, $proto);
        if (Profile::tryFrom($profile) === null) {
            throw new \InvalidArgumentException('Unknown profile.');
        }
        $row = ['from' => $port, 'to' => $port, 'proto' => $proto, 'profile' => $profile];
        $kept = self::without(self::normalise($ports), $port, $proto, $row);
        if (!in_array($row, $kept, true)) {
            $kept[] = $row;
        }

        return $kept;
    }

    public static function remove(array $ports, int $port, string $proto): array
    {
        self::check($port, $proto);

        return self::without(self::normalise($ports), $port, $proto);
    }

    public static function profileFor(array $ports, int $port): ?array
    {
        $found = null;
        foreach (self::normalise($ports) as $row) {
            if ($row['from'] <= $port && $port <= $row['to']) {
                if ($row['from'] === $row['to']) {
                    return $row;
                }
                $found ??= $row;
            }
        }

        return $found;
    }

    public static function defaultProto(string $profile): string
    {
        return $profile === Profile::MinecraftJava->value ? PortProto::Tcp->value : PortProto::Both->value;
    }

    public static function normalise(array $ports): array
    {
        $rows = [];
        foreach ($ports as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rows[] = [
                'from' => (int) ($row['from'] ?? 0),
                'to' => (int) ($row['to'] ?? 0),
                'proto' => (string) ($row['proto'] ?? ''),
                'profile' => (string) ($row['profile'] ?? ''),
            ];
        }

        return $rows;
    }

    private static function without(array $rows, int $port, string $proto, ?array $replacement = null): array
    {
        $kept = [];
        $placed = false;
        foreach ($rows as $row) {
            $covers = $row['from'] <= $port && $port <= $row['to'];
            if ($covers && self::overlap($row['proto'], $proto)) {
                if ($row['from'] !== $row['to']) {
                    throw new PortInRange($row);
                }
                if ($replacement !== null && !$placed) {
                    $kept[] = $replacement;
                    $placed = true;
                }
                continue;
            }
            $kept[] = $row;
        }

        return $kept;
    }

    private static function overlap(string $a, string $b): bool
    {
        return $a === $b || $a === PortProto::Both->value || $b === PortProto::Both->value;
    }

    private static function check(int $port, string $proto): void
    {
        if ($port < 1 || $port > 65535) {
            throw new \InvalidArgumentException('The port must be between 1 and 65535.');
        }
        if (PortProto::tryFrom($proto) === null) {
            throw new \InvalidArgumentException('Unknown protocol.');
        }
    }
}
