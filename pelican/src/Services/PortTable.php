<?php

declare(strict_types=1);

namespace ProtectedIps\Pelican\Services;

use Arkya\Guard\Model\Profile;

final class PortTable
{
    public static function profiles(): array
    {
        return array_map(static fn (Profile $profile): string => $profile->value, Profile::cases());
    }

    public static function profileFor(array $rows, int $port): ?string
    {
        foreach (self::rows($rows) as $row) {
            if ($row['from'] <= $port && $port <= $row['to']) {
                return $row['profile'];
            }
        }

        return null;
    }

    public static function withProfile(array $rows, int $port, ?string $profile): array
    {
        if ($port < 1 || $port > 65535) {
            throw new \InvalidArgumentException('The port must be between 1 and 65535.');
        }
        if ($profile !== null && Profile::tryFrom($profile) === null) {
            throw new \InvalidArgumentException('Unknown game profile.');
        }

        $result = [];
        $insertAt = null;
        foreach (self::rows($rows) as $row) {
            if ($row['to'] < $port || $row['from'] > $port) {
                $result[] = $row;
                continue;
            }
            if ($row['from'] < $port) {
                $result[] = ['from' => $row['from'], 'to' => $port - 1, 'proto' => $row['proto'], 'profile' => $row['profile']];
            }
            $insertAt ??= count($result);
            if ($row['to'] > $port) {
                $result[] = ['from' => $port + 1, 'to' => $row['to'], 'proto' => $row['proto'], 'profile' => $row['profile']];
            }
        }

        if ($profile === null) {
            return $result;
        }

        $line = ['from' => $port, 'to' => $port, 'proto' => 'both', 'profile' => $profile];
        $kept = [];
        $position = null;
        foreach ($result as $index => $row) {
            if ($index === $insertAt) {
                $position ??= count($kept);
            }
            $joins = $row['proto'] === 'both' && $row['profile'] === $profile
                && ($row['to'] === $line['from'] - 1 || $row['from'] === $line['to'] + 1);
            if ($joins) {
                $line['from'] = min($line['from'], $row['from']);
                $line['to'] = max($line['to'], $row['to']);
                $position ??= count($kept);
                continue;
            }
            $kept[] = $row;
        }
        array_splice($kept, $position ?? count($kept), 0, [$line]);

        return $kept;
    }

    public static function rows(array $rows): array
    {
        $normalised = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['from'], $row['to'], $row['proto'], $row['profile'])) {
                continue;
            }
            $normalised[] = [
                'from' => (int) $row['from'],
                'to' => (int) $row['to'],
                'proto' => (string) $row['proto'],
                'profile' => (string) $row['profile'],
            ];
        }

        return $normalised;
    }
}
