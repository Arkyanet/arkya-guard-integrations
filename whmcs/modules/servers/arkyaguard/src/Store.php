<?php

declare(strict_types=1);

namespace ArkyaGuard\Whmcs;

use WHMCS\Database\Capsule;

final class Store
{
    public const FIELD = 'arkya_ip_id';

    public const SERVICES = 'mod_arkyaguard_services';

    public const SETTINGS = 'mod_arkyaguard_settings';

    public const PENDING_PAUSE = 'pause';

    public const PENDING_RESUME = 'resume';

    private static bool $ready = false;

    public static function forgetSchema(): void
    {
        self::$ready = false;
    }

    public static function ensureSchema(): void
    {
        if (self::$ready) {
            return;
        }
        $schema = Capsule::schema();
        if (!$schema->hasTable(self::SERVICES)) {
            try {
                $schema->create(self::SERVICES, static function ($table): void {
                    $table->unsignedInteger('serviceid')->primary();
                    $table->string('ip_id', 64)->default('');
                    $table->string('installation', 36)->default('');
                    $table->string('pending', 16)->default('');
                    $table->unsignedInteger('lock_until')->default(0);
                    $table->unsignedInteger('updated_at')->default(0);
                });
            } catch (\Throwable $error) {
                if (!$schema->hasTable(self::SERVICES)) {
                    throw $error;
                }
            }
        }
        if (!$schema->hasTable(self::SETTINGS)) {
            try {
                $schema->create(self::SETTINGS, static function ($table): void {
                    $table->string('name', 64)->primary();
                    $table->text('value');
                });
            } catch (\Throwable $error) {
                if (!$schema->hasTable(self::SETTINGS)) {
                    throw $error;
                }
            }
        }
        self::$ready = true;
    }

    public static function installationId(): string
    {
        $current = self::setting('installation');
        if ($current !== null && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $current) === 1) {
            return $current;
        }
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $uuid = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
        try {
            Capsule::table(self::SETTINGS)->insert(['name' => 'installation', 'value' => $uuid]);
        } catch (\Throwable $error) {
            $again = self::setting('installation');
            if ($again === null) {
                throw $error;
            }

            return $again;
        }

        return $uuid;
    }

    public static function setting(string $name): ?string
    {
        self::ensureSchema();
        $value = Capsule::table(self::SETTINGS)->where('name', $name)->value('value');

        return is_string($value) ? $value : null;
    }

    public static function putSetting(string $name, string $value): void
    {
        self::ensureSchema();
        Capsule::table(self::SETTINGS)->updateOrInsert(['name' => $name], ['value' => $value]);
    }

    public static function ipId(int $serviceId): ?string
    {
        self::ensureSchema();
        $value = Capsule::table(self::SERVICES)->where('serviceid', $serviceId)->value('ip_id');
        $value = is_string($value) ? trim($value) : '';

        return $value === '' ? null : $value;
    }

    public static function link(int $serviceId, string $ipId, int $productId): void
    {
        self::ensureSchema();
        Capsule::table(self::SERVICES)->updateOrInsert(
            ['serviceid' => $serviceId],
            ['ip_id' => $ipId, 'installation' => self::installationId(), 'pending' => '', 'updated_at' => time()],
        );
        self::showInField($serviceId, $productId, $ipId);
    }

    public static function unlink(int $serviceId): void
    {
        self::ensureSchema();
        Capsule::table(self::SERVICES)->where('serviceid', $serviceId)->update(['ip_id' => '', 'pending' => '', 'updated_at' => time()]);
        $fieldIds = self::fieldIds();
        if ($fieldIds !== []) {
            Capsule::table('tblcustomfieldsvalues')
                ->whereIn('fieldid', $fieldIds)
                ->where('relid', $serviceId)
                ->update(['value' => '']);
        }
    }

    public static function showInField(int $serviceId, int $productId, string $ipId): void
    {
        if ($productId <= 0) {
            return;
        }
        $fieldId = self::fieldIds($productId)[0] ?? self::createField($productId);
        Capsule::table('tblcustomfieldsvalues')->updateOrInsert(
            ['fieldid' => $fieldId, 'relid' => $serviceId],
            ['value' => $ipId],
        );
    }

    public static function pending(int $serviceId): string
    {
        self::ensureSchema();
        $value = Capsule::table(self::SERVICES)->where('serviceid', $serviceId)->value('pending');

        return is_string($value) ? $value : '';
    }

    public static function setPending(int $serviceId, string $pending): void
    {
        self::ensureSchema();
        Capsule::table(self::SERVICES)->where('serviceid', $serviceId)->update(['pending' => $pending]);
    }

    public static function acquireCreateLock(int $serviceId, int $now, int $ttl): bool
    {
        self::ensureSchema();
        $installation = self::installationId();
        try {
            return (bool) Capsule::connection()->transaction(static function () use ($serviceId, $now, $ttl, $installation): bool {
                $row = Capsule::table(self::SERVICES)->where('serviceid', $serviceId)->lockForUpdate()->first();
                if ($row === null) {
                    Capsule::table(self::SERVICES)->insert([
                        'serviceid' => $serviceId,
                        'ip_id' => '',
                        'installation' => $installation,
                        'pending' => '',
                        'lock_until' => $now + $ttl,
                        'updated_at' => $now,
                    ]);

                    return true;
                }
                if ((int) ($row->lock_until ?? 0) > $now) {
                    return false;
                }
                Capsule::table(self::SERVICES)->where('serviceid', $serviceId)->update(['lock_until' => $now + $ttl]);

                return true;
            });
        } catch (\Throwable $error) {
            if (self::isLockConflict($error)) {
                return false;
            }
            throw $error;
        }
    }

    public static function isLockConflict(\Throwable $error): bool
    {
        for ($current = $error; $current !== null; $current = $current->getPrevious()) {
            $state = (string) $current->getCode();
            $driver = $current instanceof \PDOException && is_array($current->errorInfo) ? (int) ($current->errorInfo[1] ?? 0) : 0;
            if (in_array($state, ['23000', '23505', '40001', '40P01'], true) || in_array($driver, [1062, 1213], true)) {
                return true;
            }
        }

        return false;
    }

    public static function releaseCreateLock(int $serviceId): void
    {
        Capsule::table(self::SERVICES)->where('serviceid', $serviceId)->update(['lock_until' => 0]);
    }

    public static function setDedicatedIp(int $serviceId, string $ip): void
    {
        Capsule::table('tblhosting')->where('id', $serviceId)->update(['dedicatedip' => $ip]);
    }

    public static function servicesOfServer(int $serverId): array
    {
        $services = [];
        $rows = Capsule::table('tblhosting')
            ->where('server', $serverId)
            ->whereIn('domainstatus', ['Active', 'Suspended'])
            ->orderBy('id')
            ->get(['id', 'packageid']);
        foreach ($rows as $row) {
            $services[] = ['id' => (int) $row->id, 'packageid' => (int) $row->packageid];
        }

        return $services;
    }

    public static function updateUsage(int $serviceId, int $usageMb, int $limitMb, string $now): void
    {
        Capsule::table('tblhosting')->where('id', $serviceId)->update([
            'bwusage' => $usageMb,
            'bwlimit' => $limitMb,
            'lastupdate' => $now,
        ]);
    }

    public static function adminLanguage(): ?string
    {
        $adminId = (int) ($_SESSION['adminid'] ?? 0);
        if ($adminId <= 0) {
            return null;
        }
        try {
            $language = Capsule::table('tbladmins')->where('id', $adminId)->value('language');
        } catch (\Throwable) {
            return null;
        }

        return is_string($language) ? $language : null;
    }

    private static function fieldIds(?int $productId = null): array
    {
        $query = Capsule::table('tblcustomfields')->where('type', 'product');
        if ($productId !== null) {
            $query = $query->where('relid', $productId);
        }
        $ids = [];
        foreach ($query->get(['id', 'fieldname']) as $row) {
            if (trim(explode('|', (string) $row->fieldname, 2)[0]) === self::FIELD) {
                $ids[] = (int) $row->id;
            }
        }

        return $ids;
    }

    private static function createField(int $productId): int
    {
        return (int) Capsule::table('tblcustomfields')->insertGetId([
            'type' => 'product',
            'relid' => $productId,
            'fieldname' => self::FIELD,
            'fieldtype' => 'text',
            'description' => '',
            'fieldoptions' => '',
            'regexpr' => '',
            'adminonly' => 'on',
            'required' => '',
            'showorder' => '',
            'showinvoice' => '',
            'sortorder' => 0,
        ]);
    }
}
