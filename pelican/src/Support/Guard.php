<?php

namespace ProtectedIps\Pelican\Support;

use Arkya\Guard\Client;
use Illuminate\Contracts\Cache\Repository;
use ProtectedIps\Pelican\Models\GuardSetting;
use ProtectedIps\Pelican\Services\AllocationMatcher;
use ProtectedIps\Pelican\Services\ApiKey;
use ProtectedIps\Pelican\Services\IpDirectory;
use ProtectedIps\Pelican\Services\KeyGate;
use ProtectedIps\Pelican\Services\LinkIssuer;
use ProtectedIps\Pelican\Services\NoWait;
use ProtectedIps\Pelican\Services\ProfileWriter;
use ProtectedIps\Pelican\Services\ProtectionResolver;
use Throwable;

class Guard
{
    private const KEY_SETTING = 'api_key';

    private ?string $key = null;

    private bool $loaded = false;

    public function __construct(private readonly Repository $cache) {}

    public function __debugInfo(): array
    {
        return ['configured' => $this->configured()];
    }

    public function configured(): bool
    {
        return $this->key() !== null;
    }

    public function maskedKey(): ?string
    {
        $key = $this->key();

        return $key === null ? null : ApiKey::mask($key);
    }

    public function refused(): bool
    {
        $key = $this->key();

        return $key !== null && (new KeyGate($this->store(), ApiKey::fingerprint($key)))->refused();
    }

    public function client(#[\SensitiveParameter] ?string $key = null, bool $wait = true): ?Client
    {
        $key ??= $this->key();
        if ($key === null) {
            return null;
        }

        return new Client($key, null, (string) config('arkya-guard.api_url', 'https://api.arkya.gg'), $wait ? null : NoWait::sleeper());
    }

    public function directory(): ?IpDirectory
    {
        $key = $this->key();
        $client = $this->client($key);

        return $client === null ? null : new IpDirectory($client, $this->store(), ApiKey::fingerprint($key));
    }

    public function profileWriter(): ?ProfileWriter
    {
        $key = $this->key();
        $client = $this->client($key);
        if ($client === null) {
            return null;
        }
        $scope = ApiKey::fingerprint($key);

        return new ProfileWriter($client, new IpDirectory($client, $this->store(), $scope), new CacheLocker($this->cache), $scope);
    }

    public function resolver(): ?ProtectionResolver
    {
        $key = $this->key();
        $client = $this->client($key, false);
        if ($client === null) {
            return null;
        }
        $scope = ApiKey::fingerprint($key);

        return new ProtectionResolver(
            new IpDirectory($client, $this->store(), $scope),
            new LinkIssuer($client, $this->store(), $scope),
            new AllocationMatcher(),
        );
    }

    public function purgeLinks(): void
    {
        $key = $this->key();
        $client = $this->client($key);
        if ($client !== null) {
            (new LinkIssuer($client, $this->store(), ApiKey::fingerprint($key)))->purge();
        }
    }

    public function saveKey(#[\SensitiveParameter] string $key): void
    {
        $key = ApiKey::normalise($key);
        GuardSetting::query()->updateOrCreate(['name' => self::KEY_SETTING], ['value' => $key]);
        (new KeyGate($this->store(), ApiKey::fingerprint($key)))->clear();
        $this->key = $key;
        $this->loaded = true;
        $this->directory()?->forget();
    }

    public function forgetKey(): void
    {
        $this->directory()?->forget();
        GuardSetting::query()->whereKey(self::KEY_SETTING)->delete();
        $this->key = null;
        $this->loaded = true;
    }

    private function key(): ?string
    {
        if (!$this->loaded) {
            $this->loaded = true;
            try {
                $value = GuardSetting::query()->find(self::KEY_SETTING)?->value;
                $this->key = is_string($value) && $value !== '' ? $value : null;
            } catch (Throwable $error) {
                report($error);
                $this->key = null;
            }
        }

        return $this->key;
    }

    private function store(): CacheStore
    {
        return new CacheStore($this->cache);
    }
}
