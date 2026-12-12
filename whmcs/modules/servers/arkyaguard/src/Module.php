<?php

declare(strict_types=1);

namespace ArkyaGuard\Whmcs;

use Arkya\Guard\ApiException;
use Arkya\Guard\Client;
use Arkya\Guard\Model\Formula;
use Arkya\Guard\Model\OverageMode;
use Arkya\Guard\Model\PortProto;
use Arkya\Guard\Model\Profile;

final class Module
{
    public const NAME = 'arkyaguard';

    public const DEFAULT_API = 'https://api.arkya.gg';

    public const LINK_TTL = 3600;

    public const LINK_REUSE = 3000;

    public const STATE_REUSE = 60;

    public const CREATE_LOCK = 120;

    public const USAGE_PACE_MS = 200;

    public const USAGE_BUDGET = 900;

    public const USAGE_MAX_WAIT = 60;

    public const USAGE_ATTEMPTS = 4;

    private const NOT_FOUND = 'guard.hostedNotFound';

    private const SUSPENDED = 'guard.suspended';

    private const RATE_LIMITED = 'guard.rateLimited';

    private const NAME_MAX = 60;

    private const LABEL_MAX = 120;

    private static ?\Closure $clientFactory = null;

    private static ?\Closure $clock = null;

    private static ?\Closure $sleeper = null;

    public static function useClientFactory(?callable $factory): void
    {
        self::$clientFactory = $factory === null ? null : \Closure::fromCallable($factory);
    }

    public static function useClock(?callable $clock): void
    {
        self::$clock = $clock === null ? null : \Closure::fromCallable($clock);
    }

    public static function useSleeper(?callable $sleeper): void
    {
        self::$sleeper = $sleeper === null ? null : \Closure::fromCallable($sleeper);
    }

    public static function metaData(): array
    {
        return [
            'DisplayName' => 'Arkya Guard',
            'APIVersion' => '1.1',
            'RequiresServer' => true,
            'DefaultSSLPort' => '443',
        ];
    }

    public static function configOptions(): array
    {
        $lang = self::adminLang();
        $t = static fn (string $key): string => Lang::get($lang, 'arkyaguard_' . $key);
        $options = static function (array $cases, string $prefix) use ($t): array {
            $list = [];
            foreach ($cases as $case) {
                $list[$case->value] = $t($prefix . $case->value);
            }

            return $list;
        };

        return [
            $t('config_formula') => [
                'Type' => 'dropdown',
                'Options' => $options(Formula::cases(), 'formula_'),
                'Default' => Formula::Standard->value,
                'Description' => $t('config_formula_desc'),
            ],
            $t('config_tunnel') => [
                'Type' => 'text',
                'Size' => '40',
                'Default' => '',
                'Description' => $t('config_tunnel_desc'),
            ],
            $t('config_profile') => [
                'Type' => 'dropdown',
                'Options' => $options(Profile::cases(), 'config_profile_'),
                'Default' => Profile::Generic->value,
                'Description' => $t('config_profile_desc'),
            ],
            $t('config_port') => [
                'Type' => 'text',
                'Size' => '6',
                'Default' => '',
                'Description' => $t('config_port_desc'),
            ],
            $t('config_proto') => [
                'Type' => 'dropdown',
                'Options' => $options(PortProto::cases(), 'config_proto_'),
                'Default' => PortProto::Both->value,
                'Description' => $t('config_proto_desc'),
            ],
            $t('config_overage') => [
                'Type' => 'dropdown',
                'Options' => $options(OverageMode::cases(), 'config_overage_'),
                'Default' => OverageMode::Throttle->value,
                'Description' => $t('config_overage_desc'),
            ],
        ];
    }

    public static function testConnection(array $params): array
    {
        $lang = self::adminLang();
        try {
            self::call($params, 'TestConnection', [], static fn (Client $client): array => $client->ips());

            return ['success' => true, 'error' => ''];
        } catch (\Throwable $error) {
            return ['success' => false, 'error' => self::message($error, $lang)];
        }
    }

    public static function createAccount(array $params): string
    {
        $lang = self::adminLang();
        try {
            $port = self::defaultPort($params);
            self::apiKey($params);
            self::baseUrl($params);
            $serviceId = self::serviceId($params);
            if (!Store::acquireCreateLock($serviceId, self::now(), self::CREATE_LOCK)) {
                throw new ModuleError('busy');
            }
            try {
                return self::create($params, $port);
            } finally {
                Store::releaseCreateLock($serviceId);
            }
        } catch (\Throwable $error) {
            return self::message($error, $lang);
        }
    }

    public static function suspendAccount(array $params): string
    {
        return self::pauseOrResume($params, 'SuspendAccount', Store::PENDING_PAUSE);
    }

    public static function unsuspendAccount(array $params): string
    {
        return self::pauseOrResume($params, 'UnsuspendAccount', Store::PENDING_RESUME);
    }

    public static function terminateAccount(array $params): string
    {
        $lang = self::adminLang();
        try {
            $id = self::storedId($params) ?? (self::recover($params)['id'] ?? null);
            if (is_string($id) && $id !== '') {
                try {
                    self::call($params, 'TerminateAccount', ['id' => $id], static function (Client $client) use ($id): array {
                        $client->release($id);

                        return [];
                    });
                } catch (ApiException $error) {
                    if ($error->getErrorCode() !== self::NOT_FOUND) {
                        throw $error;
                    }
                }
            }
            self::forget($params);

            return 'success';
        } catch (\Throwable $error) {
            return self::message($error, $lang);
        }
    }

    public static function changePackage(array $params): string
    {
        $lang = self::adminLang();
        try {
            $id = self::requireId($params);
            $formula = self::formula($params);
            $ip = self::call($params, 'ChangePackage', ['id' => $id, 'formula' => $formula], static fn (Client $client): array => $client->setFormula($id, $formula));
            $overage = self::overage($params);
            if (($ip['overage'] ?? null) !== $overage) {
                self::call($params, 'ChangePackageOverage', ['id' => $id, 'overage' => $overage], static fn (Client $client): array => $client->setOverage($id, $overage));
            }
            try {
                Store::showInField(self::serviceId($params), (int) ($params['pid'] ?? 0), $id);
            } catch (\Throwable $error) {
                self::log('ShowField', ['serviceid' => self::serviceId($params)], $error->getMessage(), []);
            }

            return 'success';
        } catch (\Throwable $error) {
            return self::message($error, $lang);
        }
    }

    public static function clientArea(array $params): array
    {
        $lang = Lang::resolve($_SESSION['Language'] ?? null, $params['clientsdetails']['language'] ?? null);
        $t = static fn (string $key): string => Lang::get($lang, 'arkyaguard_client_' . $key);
        $view = [
            'status' => 'unavailable',
            'statusLabel' => $t('status_unavailable'),
            'detail' => null,
            'ip' => null,
            'frameUrl' => null,
            'text' => [
                'title' => $t('title'),
                'ip' => $t('ip'),
                'state' => $t('state'),
                'open' => $t('open'),
                'frameTitle' => $t('frame_title'),
                'unavailable' => $t('unavailable_text'),
            ],
        ];

        try {
            $id = self::storedId($params);
            $state = $id === null ? null : self::clientState($params, $id);
            if ($id !== null && $state !== null) {
                $view['status'] = $state['status'];
                $view['statusLabel'] = $t('status_' . $state['status']);
                $view['detail'] = $state['detail'] === null ? null : $t('detail_' . $state['detail']);
                $view['ip'] = $state['ip'];
                $view['frameUrl'] = self::linkOrNull($params, $id, $state['port'], 'client');
            }
        } catch (\Throwable) {
        }

        return [
            'tabOverviewModuleOutputTemplate' => 'templates/clientarea.tpl',
            'templateVariables' => ['guard' => $view],
        ];
    }

    public static function adminServicesTabFields(array $params): array
    {
        $lang = self::adminLang();
        $t = static fn (string $key): string => Lang::get($lang, 'arkyaguard_' . $key);
        $e = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        try {
            $id = self::storedId($params);
            if ($id === null) {
                return [$t('admin_ip') => $e($t('admin_none'))];
            }
            $ip = self::call($params, 'AdminServicesTabFields', ['id' => $id], static fn (Client $client): array => $client->ip($id));
            [$status, $detail] = self::state($ip, null);
            $state = $t('client_status_' . $status);
            if (in_array($status, ['suspended', 'limited'], true) && $detail !== null) {
                $state .= ' (' . $t('admin_reason_' . $detail) . ')';
            }
            $tunnel = is_array($ip['tunnel'] ?? null) ? $ip['tunnel'] : [];
            $kind = ($tunnel['kind'] ?? '') === 'wireguard' ? 'WireGuard' : strtoupper((string) ($tunnel['kind'] ?? ''));
            $formula = (string) ($ip['formula'] ?? '');
            try {
                $url = self::link($params, $id, null, 'admin');
                $dashboard = '<a href="' . $e($url) . '" target="_blank" rel="noopener noreferrer">' . $e($t('admin_open')) . '</a>';
            } catch (\Throwable $error) {
                $dashboard = $e(self::message($error, $lang));
            }

            return [
                $t('admin_ip') => $e((string) ($ip['ip'] ?? '')),
                $t('admin_tunnel') => $e(trim((string) ($tunnel['name'] ?? '') . ' (' . $kind . ')')),
                $t('admin_formula') => $e(Lang::has($lang, 'arkyaguard_formula_' . $formula) ? $t('formula_' . $formula) : $formula),
                $t('admin_state') => $e($state),
                $t('admin_dashboard') => $dashboard,
            ];
        } catch (\Throwable $error) {
            return [$t('admin_section') => $e(self::message($error, $lang))];
        }
    }

    public static function usageUpdate(array $params): string
    {
        $lang = self::adminLang();
        try {
            self::apiKey($params);
            self::baseUrl($params);
            $serverId = (int) ($params['serverid'] ?? 0);
            $services = Store::servicesOfServer($serverId);
            $total = count($services);
            if ($total === 0) {
                return 'success';
            }
            $cursorKey = 'usage_cursor:' . $serverId;
            $cursor = (int) (Store::setting($cursorKey) ?? 0);
            $after = array_values(array_filter($services, static fn (array $service): bool => $service['id'] > $cursor));
            $before = array_values(array_filter($services, static fn (array $service): bool => $service['id'] <= $cursor));
            $deadline = self::now() + self::USAGE_BUDGET;
            $processed = 0;
            $failed = 0;
            $lastError = null;
            foreach (array_merge($after, $before) as $service) {
                if (self::now() >= $deadline) {
                    break;
                }
                try {
                    $called = self::usageOne($params, $service, $deadline);
                } catch (ApiException $error) {
                    $lastError = $error;
                    if ($error->getStatus() === 429 || $error->getErrorCode() === self::RATE_LIMITED) {
                        break;
                    }
                    $called = true;
                    $failed++;
                } catch (\Throwable $error) {
                    $called = true;
                    $failed++;
                    $lastError = $error;
                }
                $processed++;
                Store::putSetting($cursorKey, (string) $service['id']);
                if ($called) {
                    self::sleep(self::USAGE_PACE_MS);
                }
            }
            $remaining = $total - $processed;
            if ($failed === 0 && $remaining === 0) {
                return 'success';
            }
            $text = Lang::get($lang, 'arkyaguard_usage_incomplete', [
                'missing' => $failed + $remaining,
                'total' => $total,
            ]);

            return $lastError === null ? $text : $text . ' ' . self::message($lastError, $lang);
        } catch (\Throwable $error) {
            return self::message($error, $lang);
        }
    }

    public static function message(\Throwable $error, string $lang): string
    {
        if ($error instanceof ModuleError) {
            return Lang::get($lang, 'arkyaguard_' . $error->key(), $error->vars());
        }
        if ($error instanceof ApiException) {
            $code = $error->getErrorCode();
            $key = 'arkyaguard_error_' . substr($code, strlen('guard.'));
            $missing = $error->getDetails()['missing'] ?? [];
            $vars = [
                'scopes' => is_array($missing) ? implode(', ', array_map('strval', $missing)) : '',
                'seconds' => $error->getRetryAfter() ?? 60,
            ];
            $text = Lang::has($lang, $key) ? Lang::get($lang, $key, $vars) : Lang::get($lang, 'arkyaguard_error_generic');

            return $text . ' (' . $code . ')';
        }
        if ($error instanceof \PDOException) {
            return Lang::get($lang, 'arkyaguard_error_database', ['detail' => $error->getMessage()]);
        }

        return Lang::get($lang, 'arkyaguard_error_generic');
    }

    private static function create(array $params, ?int $port): string
    {
        $stored = self::storedId($params);
        if ($stored !== null) {
            $live = self::liveIp($params, $stored);
            if ($live !== null) {
                return self::attach($params, $live);
            }
        }
        $ip = self::recover($params);
        if ($ip === null) {
            $body = [
                'formula' => self::formula($params),
                'tunnelId' => self::tunnelId($params),
                'name' => self::serviceName($params),
                'label' => self::serviceLabel($params),
                'overage' => self::overage($params),
                'ports' => $port === null ? [] : [[
                    'from' => $port,
                    'to' => $port,
                    'proto' => self::proto($params),
                    'profile' => self::profile($params),
                ]],
            ];
            $ip = self::call($params, 'CreateAccount', $body, static fn (Client $client): array => $client->orderIp($body));
        }

        return self::attach($params, $ip);
    }

    private static function pauseOrResume(array $params, string $action, string $wanted): string
    {
        $lang = self::adminLang();
        try {
            $id = self::requireId($params);
            $serviceId = self::serviceId($params);
            try {
                self::call($params, $action, ['id' => $id], static fn (Client $client): array => $wanted === Store::PENDING_PAUSE ? $client->pause($id) : $client->resume($id));
                Store::setPending($serviceId, '');
            } catch (ApiException $error) {
                if ($error->getErrorCode() !== self::SUSPENDED) {
                    throw $error;
                }
                Store::setPending($serviceId, $wanted);
            }

            return 'success';
        } catch (\Throwable $error) {
            return self::message($error, $lang);
        }
    }

    private static function usageOne(array $params, array $service, int $deadline): bool
    {
        $id = Store::ipId($service['id']);
        if ($id === null) {
            return false;
        }
        $pending = Store::pending($service['id']);
        if ($pending === Store::PENDING_PAUSE || $pending === Store::PENDING_RESUME) {
            try {
                self::patiently($params, 'Pending' . ucfirst($pending), ['id' => $id], static fn (Client $client): array => $pending === Store::PENDING_PAUSE ? $client->pause($id) : $client->resume($id), $deadline);
                Store::setPending($service['id'], '');
            } catch (ApiException $error) {
                if ($error->getErrorCode() !== self::SUSPENDED) {
                    throw $error;
                }
            }
        }
        $volume = self::patiently($params, 'UsageUpdate', ['id' => $id], static fn (Client $client): array => $client->volume($id), $deadline);
        Store::updateUsage(
            $service['id'],
            self::megabytes($volume['bytes'] ?? 0),
            self::megabytes($volume['includedBytes'] ?? 0),
            date('Y-m-d H:i:s', self::now()),
        );

        return true;
    }

    private static function patiently(array $params, string $action, array $request, callable $operation, int $deadline): array
    {
        $attempt = 0;
        while (true) {
            $attempt++;
            try {
                return self::call($params, $action, $request, $operation, true);
            } catch (ApiException $error) {
                $wait = $error->getRetryAfter();
                $limited = $error->getStatus() === 429 || $error->getErrorCode() === self::RATE_LIMITED;
                if (!$limited || $wait === null || $attempt >= self::USAGE_ATTEMPTS) {
                    throw $error;
                }
                $wait = max(1, min($wait, self::USAGE_MAX_WAIT));
                if (self::now() + $wait >= $deadline) {
                    throw $error;
                }
                self::sleep($wait * 1000);
            }
        }
    }

    private static function clientState(array $params, string $id): ?array
    {
        $slot = (string) self::serviceId($params);
        $now = self::now();
        $cached = $_SESSION['arkyaguard_state'][$slot] ?? null;
        if (is_array($cached) && ($cached['ipId'] ?? null) === $id && (int) ($cached['until'] ?? 0) > $now) {
            return $cached;
        }
        $ip = self::liveIp($params, $id);
        if ($ip === null) {
            return null;
        }
        [$status, $detail] = self::state($ip, static fn (): bool => self::underAttack($params, $id));
        $state = [
            'ipId' => $id,
            'until' => $now + self::STATE_REUSE,
            'status' => $status,
            'detail' => $detail,
            'ip' => (string) ($ip['ip'] ?? ''),
            'port' => self::linkPort($params, $ip),
        ];
        if (isset($_SESSION) && is_array($_SESSION)) {
            $_SESSION['arkyaguard_state'][$slot] = $state;
        }

        return $state;
    }

    private static function liveIp(array $params, string $id): ?array
    {
        try {
            $ip = self::call($params, 'GetIp', ['id' => $id], static fn (Client $client): array => $client->ip($id));
        } catch (ApiException $error) {
            if ($error->getErrorCode() === self::NOT_FOUND) {
                return null;
            }
            throw $error;
        }

        return ($ip['status'] ?? null) === 'DELETED' ? null : $ip;
    }

    private static function recover(array $params): ?array
    {
        $list = self::call($params, 'FindIp', ['serviceid' => self::serviceId($params)], static fn (Client $client): array => $client->ips());
        if (isset($list['items']) && is_array($list['items'])) {
            $list = $list['items'];
        }
        $marker = self::marker($params);
        $name = self::serviceName($params);
        foreach ($list as $item) {
            if (
                is_array($item)
                && ($item['status'] ?? null) !== 'DELETED'
                && ($item['name'] ?? null) === $name
                && is_string($item['label'] ?? null)
                && str_ends_with($item['label'], $marker)
                && is_string($item['id'] ?? null)
            ) {
                return $item;
            }
        }

        return null;
    }

    private static function attach(array $params, array $ip): string
    {
        $address = (string) ($ip['ip'] ?? '');
        $id = (string) ($ip['id'] ?? '');
        $serviceId = self::serviceId($params);
        try {
            Store::link($serviceId, $id, (int) ($params['pid'] ?? 0));
            Store::setDedicatedIp($serviceId, $address);
        } catch (\Throwable $error) {
            self::log('SaveService', ['serviceid' => $serviceId, 'ip' => $address], $error->getMessage(), []);

            throw new ModuleError('save_failed', ['ip' => $address]);
        }

        return 'success';
    }

    private static function forget(array $params): void
    {
        $serviceId = self::serviceId($params);
        try {
            Store::unlink($serviceId);
            Store::setDedicatedIp($serviceId, '');
        } catch (\Throwable $error) {
            self::log('ClearService', ['serviceid' => $serviceId], $error->getMessage(), []);
        }
    }

    private static function state(array $ip, ?callable $underAttack): array
    {
        $suspended = is_array($ip['suspended'] ?? null) ? $ip['suspended'] : null;
        if ($suspended !== null || ($ip['status'] ?? null) === 'SUSPENDED') {
            return ['suspended', 'suspended_' . self::reason($suspended, ['balance', 'abuse', 'hosting'], 'hosting')];
        }
        if (($ip['status'] ?? null) === 'PAUSED') {
            return ['suspended', 'paused'];
        }
        $limited = is_array($ip['limited'] ?? null) ? $ip['limited'] : null;
        if ($limited !== null) {
            return ['limited', 'limited_' . self::reason($limited, ['volume', 'balance', 'capacity', 'outbound'], 'capacity')];
        }
        if (($ip['served'] ?? true) === false) {
            return ['pending', 'pending'];
        }
        if ($underAttack !== null && $underAttack()) {
            return ['attack', 'attack'];
        }

        return ['protected', null];
    }

    private static function reason(?array $block, array $allowed, string $fallback): string
    {
        $reason = $block['reason'] ?? null;

        return in_array($reason, $allowed, true) ? $reason : $fallback;
    }

    private static function underAttack(array $params, string $id): bool
    {
        try {
            $page = self::call($params, 'Attacks', ['id' => $id], static fn (Client $client): array => $client->attacks($id));
        } catch (\Throwable) {
            return false;
        }
        $latest = $page['items'][0] ?? null;

        return is_array($latest) && array_key_exists('endedAt', $latest) && $latest['endedAt'] === null;
    }

    private static function linkPort(array $params, array $ip): ?int
    {
        try {
            $port = self::defaultPort($params);
        } catch (ModuleError) {
            return null;
        }
        if ($port === null) {
            return null;
        }
        foreach ((array) ($ip['ports'] ?? []) as $line) {
            if (is_array($line) && (int) ($line['from'] ?? 0) <= $port && $port <= (int) ($line['to'] ?? 0)) {
                return $port;
            }
        }

        return null;
    }

    private static function linkOrNull(array $params, string $id, ?int $port, string $scope): ?string
    {
        try {
            return self::link($params, $id, $port, $scope);
        } catch (\Throwable) {
            return null;
        }
    }

    private static function link(array $params, string $id, ?int $port, string $scope): string
    {
        $slot = $scope . ':' . self::serviceId($params);
        $now = self::now();
        $cached = $_SESSION['arkyaguard_links'][$slot] ?? null;
        if (
            is_array($cached)
            && ($cached['ipId'] ?? null) === $id
            && ($cached['port'] ?? null) === $port
            && (int) ($cached['until'] ?? 0) > $now
            && is_string($cached['url'] ?? null)
        ) {
            return $cached['url'];
        }
        $link = self::call($params, 'Link', ['id' => $id, 'port' => $port], static fn (Client $client): array => $client->link($id, $port, self::LINK_TTL));
        $url = $link['url'] ?? null;
        if (!is_string($url) || preg_match('#^https://#i', $url) !== 1) {
            throw new ApiException(ApiException::INVALID_RESPONSE, 'The link has no URL.', 201);
        }
        if (isset($_SESSION) && is_array($_SESSION)) {
            $_SESSION['arkyaguard_links'][$slot] = ['ipId' => $id, 'port' => $port, 'url' => $url, 'until' => $now + self::LINK_REUSE];
        }

        return $url;
    }

    private static function call(array $params, string $action, array $request, callable $operation, bool $mayWait = false): array
    {
        $key = self::apiKey($params);
        $sleep = $mayWait
            ? static function (int $seconds): void {
                self::sleep($seconds * 1000);
            }
            : static function (int $seconds): void {
                throw new ApiException(self::RATE_LIMITED, 'Rate limited.', 429, $seconds);
            };
        $factory = self::$clientFactory ?? static fn (string $apiKey, string $baseUrl, callable $wait): Client => new Client($apiKey, null, $baseUrl, $wait);
        $client = $factory($key, self::baseUrl($params), $sleep);
        try {
            $result = $operation($client);
        } catch (ApiException $error) {
            self::log($action, $request, [
                'code' => $error->getErrorCode(),
                'status' => $error->getStatus(),
                'message' => $error->getMessage(),
            ], [$key]);

            throw $error;
        } catch (\Throwable $error) {
            self::log($action, $request, $error->getMessage(), [$key]);

            throw $error;
        }
        $secrets = [$key];
        if (isset($result['url']) && is_string($result['url']) && $result['url'] !== '') {
            $secrets[] = $result['url'];
        }
        self::log($action, $request, $result, $secrets);

        return $result;
    }

    private static function log(string $action, array $request, mixed $response, array $secrets): void
    {
        if (!function_exists('logModuleCall')) {
            return;
        }
        $encode = static function (mixed $value) use ($secrets): string {
            $text = is_string($value) ? $value : (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $escaped = array_map(static fn (string $secret): string => trim((string) json_encode($secret, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), '"'), $secrets);

            return $secrets === [] ? $text : str_replace(array_merge($secrets, $escaped), '[redacted]', $text);
        };
        logModuleCall(self::NAME, $action, $encode($request), $encode($response), '', $secrets);
    }

    private static function apiKey(array $params): string
    {
        foreach (['serverpassword', 'serveraccesshash'] as $field) {
            $value = trim((string) ($params[$field] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        throw new ModuleError('missing_key');
    }

    private static function baseUrl(array $params): string
    {
        $host = trim((string) ($params['serverhostname'] ?? ''));
        if ($host === '') {
            return self::DEFAULT_API;
        }
        if (str_contains($host, '://')) {
            if (preg_match('#^https://[^/\s]+#i', $host) !== 1) {
                throw new ModuleError('host_insecure');
            }

            return rtrim($host, '/');
        }

        return 'https://' . rtrim($host, '/');
    }

    private static function storedId(array $params): ?string
    {
        return Store::ipId(self::serviceId($params));
    }

    private static function requireId(array $params): string
    {
        $id = self::storedId($params);
        if ($id === null) {
            throw new ModuleError('no_ip');
        }

        return $id;
    }

    private static function serviceId(array $params): int
    {
        return (int) ($params['serviceid'] ?? 0);
    }

    private static function tunnelId(array $params): string
    {
        $configured = trim((string) ($params['configoption2'] ?? ''));
        if ($configured !== '') {
            return $configured;
        }
        $tunnels = self::call($params, 'FindTunnel', [], static fn (Client $client): array => $client->tunnels());
        if (isset($tunnels['items']) && is_array($tunnels['items'])) {
            $tunnels = $tunnels['items'];
        }
        if (count($tunnels) === 1 && is_string($tunnels[array_key_first($tunnels)]['id'] ?? null)) {
            return $tunnels[array_key_first($tunnels)]['id'];
        }

        throw new ModuleError('tunnel_required');
    }

    private static function defaultPort(array $params): ?int
    {
        $raw = trim((string) ($params['configoption4'] ?? ''));
        if ($raw === '') {
            return null;
        }
        if (preg_match('/^\d{1,5}$/', $raw) !== 1 || (int) $raw < 1 || (int) $raw > 65535) {
            throw new ModuleError('port_invalid');
        }

        return (int) $raw;
    }

    private static function formula(array $params): string
    {
        return (Formula::tryFrom(strtoupper(trim((string) ($params['configoption1'] ?? '')))) ?? Formula::Standard)->value;
    }

    private static function profile(array $params): string
    {
        return (Profile::tryFrom(trim((string) ($params['configoption3'] ?? ''))) ?? Profile::Generic)->value;
    }

    private static function proto(array $params): string
    {
        return (PortProto::tryFrom(trim((string) ($params['configoption5'] ?? ''))) ?? PortProto::Both)->value;
    }

    private static function overage(array $params): string
    {
        return (OverageMode::tryFrom(trim((string) ($params['configoption6'] ?? ''))) ?? OverageMode::Throttle)->value;
    }

    private static function serviceName(array $params): string
    {
        $domain = trim((string) ($params['domain'] ?? ''));
        $name = $domain !== '' ? $domain : 'service-' . self::serviceId($params);

        return self::cutUtf16($name, self::NAME_MAX);
    }

    private static function marker(array $params): string
    {
        $installation = substr(str_replace('-', '', Store::installationId()), 0, 12);

        return ' · service #' . self::serviceId($params) . ' · ' . $installation;
    }

    private static function serviceLabel(array $params): string
    {
        $client = is_array($params['clientsdetails'] ?? null) ? $params['clientsdetails'] : [];
        $who = trim((string) ($client['companyname'] ?? ''));
        if ($who === '') {
            $who = trim(trim((string) ($client['firstname'] ?? '')) . ' ' . trim((string) ($client['lastname'] ?? '')));
        }
        if ($who === '') {
            $who = 'client #' . (int) ($params['userid'] ?? 0);
        }
        $marker = self::marker($params);

        return self::cutUtf16($who, self::LABEL_MAX - self::utf16Length($marker)) . $marker;
    }

    private static function cutUtf16(string $text, int $max): string
    {
        $out = '';
        $units = 0;
        foreach (preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $char) {
            $width = strlen($char) === 4 ? 2 : 1;
            if ($units + $width > $max) {
                break;
            }
            $out .= $char;
            $units += $width;
        }

        return $out;
    }

    private static function utf16Length(string $text): int
    {
        $units = 0;
        foreach (preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $char) {
            $units += strlen($char) === 4 ? 2 : 1;
        }

        return $units;
    }

    private static function adminLang(): string
    {
        return Lang::resolve(Store::adminLanguage());
    }

    private static function megabytes(mixed $bytes): int
    {
        return (int) round(max(0, (float) $bytes) / 1_000_000);
    }

    private static function sleep(int $milliseconds): void
    {
        if (self::$sleeper !== null) {
            (self::$sleeper)($milliseconds);

            return;
        }
        usleep($milliseconds * 1000);
    }

    private static function now(): int
    {
        return self::$clock === null ? time() : (int) (self::$clock)();
    }
}
