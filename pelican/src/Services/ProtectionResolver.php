<?php

declare(strict_types=1);

namespace ProtectedIps\Pelican\Services;

use Arkya\Guard\ApiException;

final class ProtectionResolver
{
    public function __construct(
        private readonly IpDirectory $directory,
        private readonly LinkIssuer $links,
        private readonly AllocationMatcher $matcher,
    ) {
    }

    public function visible(array $allocations): bool
    {
        return $this->matches($allocations) !== [];
    }

    public function resolve(string $serverUuid, array $allocations, ?int $primaryId, ?int $selectedId): array
    {
        $matches = $this->matches($allocations);
        if ($matches === []) {
            return ['status' => 'hidden', 'targets' => [], 'selected' => null, 'url' => null];
        }

        usort($matches, static fn (array $a, array $b): int => [$a['id'] !== $primaryId, $a['id']] <=> [$b['id'] !== $primaryId, $b['id']]);
        $selected = $matches[0];
        foreach ($matches as $match) {
            if ($match['id'] === $selectedId) {
                $selected = $match;
            }
        }
        $targets = array_map(static fn (array $match): array => ['id' => $match['id'], 'address' => $match['address']], $matches);
        $unavailable = ['status' => 'unavailable', 'targets' => $targets, 'selected' => $selected['id'], 'url' => null];
        if ($this->directory->refused()) {
            return $unavailable;
        }

        try {
            $url = $this->links->issue($serverUuid, $selected['ipId'], $selected['port']);
        } catch (ApiException $error) {
            if ($error->getErrorCode() === 'guard.hostedNotFound') {
                $this->directory->forget();
            }

            return $unavailable;
        }

        return ['status' => 'ready', 'targets' => $targets, 'selected' => $selected['id'], 'url' => $url];
    }

    private function matches(array $allocations): array
    {
        $ips = $this->directory->ips();
        if ($ips === null && $this->directory->refused()) {
            $ips = $this->directory->lastKnown();
        }
        if ($ips === null) {
            return [];
        }

        return array_values(array_filter(
            $this->matcher->match($allocations, $ips),
            static fn (array $match): bool => $match['profile'] !== null,
        ));
    }
}
