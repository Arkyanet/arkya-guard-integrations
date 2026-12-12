<?php

declare(strict_types=1);

namespace Pterodactyl\BlueprintFramework\Extensions\ipguard\Services;

use Arkya\Guard\ApiException;

final class KeyGate
{
    public const REFUSED_SECONDS = 2_592_000;

    public const RECHECK_SECONDS = 900;

    public function __construct(private readonly Store $store, private readonly string $scope)
    {
    }

    public function refused(): bool
    {
        return is_int($this->store->get($this->key()));
    }

    public function recheckDue(int $now): bool
    {
        $checkedAt = $this->store->get($this->key());

        return !is_int($checkedAt) || $now - $checkedAt >= self::RECHECK_SECONDS;
    }

    public function refuse(int $now): void
    {
        $this->store->put($this->key(), $now, self::REFUSED_SECONDS);
    }

    public function clear(): void
    {
        $this->store->forget($this->key());
    }

    public function exception(): ApiException
    {
        return new ApiException(ApiException::KEY_INVALID, 'The API key was refused; save a new key.', 401);
    }

    private function key(): string
    {
        return 'ipguard:' . hash('sha256', $this->scope) . ':key-refused';
    }
}
