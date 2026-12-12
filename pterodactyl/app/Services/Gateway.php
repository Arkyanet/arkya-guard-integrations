<?php

declare(strict_types=1);

namespace Pterodactyl\BlueprintFramework\Extensions\ipguard\Services;

use Arkya\Guard\Client;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Pterodactyl\BlueprintFramework\Libraries\ExtensionLibrary\BlueprintBaseLibrary;

final class Gateway
{
    public const TABLE = 'ipguard';

    public const URL_VARIABLE = 'IPGUARD_API_URL';

    private const KEY_RECORD = 'apiKey';

    public function __construct(
        private readonly BlueprintBaseLibrary $blueprint,
        private readonly Encrypter $encrypter,
        private readonly Repository $cache,
    ) {
        self::loadLibrary();
    }

    public static function loadLibrary(): void
    {
        if (class_exists(Client::class)) {
            return;
        }
        $file = dirname(__DIR__, 2) . '/private/lib/autoload.php';
        if (!is_file($file)) {
            throw new \RuntimeException('The Guard client library is missing.');
        }
        require_once $file;
    }

    public function apiKey(): ?string
    {
        $stored = $this->blueprint->dbGet(self::TABLE, self::KEY_RECORD);
        if (!is_string($stored) || $stored === '') {
            return null;
        }
        try {
            $key = $this->encrypter->decryptString($stored);
        } catch (DecryptException) {
            return null;
        }

        return str_starts_with($key, 'agk_') ? $key : null;
    }

    public function keySuffix(): ?string
    {
        $key = $this->apiKey();

        return $key === null ? null : substr($key, -4);
    }

    public function saveKey(string $key): void
    {
        $this->blueprint->dbSet(self::TABLE, self::KEY_RECORD, $this->encrypter->encryptString($key));
    }

    public function forgetKey(): void
    {
        $this->blueprint->dbForget(self::TABLE, self::KEY_RECORD);
    }

    public function baseUrl(): string
    {
        return ApiUrl::resolve(env(self::URL_VARIABLE));
    }

    public function client(): ?Client
    {
        $key = $this->apiKey();

        return $key === null ? null : new Client($key, null, $this->baseUrl());
    }

    public function renderClient(): ?Client
    {
        $key = $this->apiKey();

        return $key === null ? null : new Client($key, null, $this->baseUrl(), NoWait::sleeper());
    }

    public function scope(): ?string
    {
        $key = $this->apiKey();

        return $key === null ? null : $this->baseUrl() . '|' . $key;
    }

    public function directory(?Client $client = null): ?IpDirectory
    {
        $client ??= $this->renderClient();
        $scope = $this->scope();

        return $client === null || $scope === null ? null : new IpDirectory($client, $this->store(), $scope);
    }

    public function issuer(?Client $client = null): ?LinkIssuer
    {
        $client ??= $this->renderClient();
        $scope = $this->scope();

        return $client === null || $scope === null ? null : new LinkIssuer($client, $this->store(), $scope);
    }

    public function keyGate(): ?KeyGate
    {
        $scope = $this->scope();

        return $scope === null ? null : new KeyGate($this->store(), $scope);
    }

    public function locker(): Locker
    {
        return new CacheLocker($this->cache);
    }

    public function store(): Store
    {
        return new LaravelStore($this->cache);
    }
}
