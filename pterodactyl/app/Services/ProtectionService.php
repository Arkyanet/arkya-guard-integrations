<?php

declare(strict_types=1);

namespace Pterodactyl\BlueprintFramework\Extensions\ipguard\Services;

use Arkya\Guard\ApiException;

final class ProtectionService
{
    public function __construct(
        private readonly ?IpDirectory $directory,
        private readonly ?LinkIssuer $issuer,
        private readonly AllocationMatcher $matcher,
        private readonly Texts $texts,
        private readonly ?\Closure $report = null,
    ) {
    }

    public function status(array $allocations): array
    {
        return ['visible' => $this->declared($allocations) !== [], 'label' => $this->texts->get('client.tab')];
    }

    public function page(string $serverUuid, array $allocations, ?int $selectedId = null): array
    {
        $title = $this->texts->get('client.title');
        $matches = $this->declared($allocations);
        if ($matches === [] || $this->issuer === null) {
            return ['state' => 'none', 'title' => $title, 'targets' => [], 'selected' => null, 'url' => null];
        }

        $selected = $matches[0];
        foreach ($matches as $match) {
            if ($selectedId !== null && $match['allocationId'] === $selectedId) {
                $selected = $match;
            }
        }
        $targets = array_map(
            static fn (array $match): array => ['id' => $match['allocationId'], 'address' => $match['address'] . ':' . $match['port']],
            $matches,
        );

        try {
            $url = $this->issuer->issue($serverUuid, $selected['ipId'], $selected['port']);
        } catch (\Throwable $error) {
            $this->report($error);
            if ($error instanceof ApiException && $error->getErrorCode() === 'guard.hostedNotFound') {
                $this->directory?->forget();
            }

            return [
                'state' => 'unavailable',
                'title' => $title,
                'message' => $this->texts->get('client.unavailable'),
                'targets' => $targets,
                'selected' => $selected['allocationId'],
                'url' => null,
            ];
        }

        return ['state' => 'ok', 'title' => $title, 'targets' => $targets, 'selected' => $selected['allocationId'], 'url' => $url];
    }

    private function declared(array $allocations): array
    {
        if ($this->directory === null) {
            return [];
        }
        try {
            $ips = $this->directory->ips();
        } catch (\Throwable $error) {
            $this->report($error);

            return [];
        }
        if ($ips === null) {
            return [];
        }

        $matches = [];
        foreach ($this->matcher->match($allocations, $ips) as $match) {
            $address = $match['address'] . ':' . $match['port'];
            if ($match['row'] !== null && !isset($matches[$address])) {
                $matches[$address] = $match;
            }
        }

        return array_values($matches);
    }

    private function report(\Throwable $error): void
    {
        if ($this->report !== null) {
            ($this->report)($error);
        }
    }
}
