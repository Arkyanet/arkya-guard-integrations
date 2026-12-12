<?php

namespace Pterodactyl\Http\Controllers\Admin\Extensions\ipguard;

use Arkya\Guard\ApiException;
use Arkya\Guard\Model\PortProto;
use Arkya\Guard\Model\Profile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\Factory as ViewFactory;
use Illuminate\View\View;
use Prologue\Alerts\AlertsMessageBag;
use Pterodactyl\BlueprintFramework\Extensions\ipguard\Services\AllocationMatcher;
use Pterodactyl\BlueprintFramework\Extensions\ipguard\Services\AllocationNotProtected;
use Pterodactyl\BlueprintFramework\Extensions\ipguard\Services\Gateway;
use Pterodactyl\BlueprintFramework\Extensions\ipguard\Services\LockUnavailable;
use Pterodactyl\BlueprintFramework\Extensions\ipguard\Services\PortInRange;
use Pterodactyl\BlueprintFramework\Extensions\ipguard\Services\PortTable;
use Pterodactyl\BlueprintFramework\Extensions\ipguard\Services\ProfileAssigner;
use Pterodactyl\BlueprintFramework\Extensions\ipguard\Services\ScopeCheck;
use Pterodactyl\BlueprintFramework\Extensions\ipguard\Services\Texts;
use Pterodactyl\BlueprintFramework\Libraries\ExtensionLibrary\Admin\BlueprintAdminLibrary as BlueprintExtensionLibrary;
use Pterodactyl\Http\Controllers\Controller;
use Pterodactyl\Models\Allocation;

class ipguardExtensionController extends Controller
{
    public function __construct(
        private ViewFactory $view,
        private BlueprintExtensionLibrary $blueprint,
        private Gateway $gateway,
        private AlertsMessageBag $alert,
    ) {
    }

    public function index(Request $request): View
    {
        $texts = $this->texts($request);
        $ips = [];
        $rows = [];
        $error = null;
        $directory = $this->gateway->directory();

        if ($directory !== null) {
            try {
                $ips = $directory->fresh();
            } catch (ApiException $exception) {
                $error = $exception->getErrorCode();
            }
        }

        $addresses = array_values(array_unique(array_map(static fn (array $ip): string => trim($ip['ip']), $ips)));
        if ($addresses !== []) {
            $allocations = Allocation::query()
                ->with('server:id,name,uuidShort')
                ->where(static function ($query) use ($addresses): void {
                    $query->whereIn('ip', $addresses)->orWhereIn('ip_alias', $addresses);
                })
                ->orderBy('ip')
                ->orderBy('port')
                ->get();
            $byId = $allocations->keyBy('id');
            $matches = (new AllocationMatcher())->match($allocations->map(static fn (Allocation $allocation): array => [
                'id' => (int) $allocation->id,
                'ip' => (string) $allocation->ip,
                'ip_alias' => $allocation->ip_alias,
                'port' => (int) $allocation->port,
                'server_id' => $allocation->server_id === null ? null : (int) $allocation->server_id,
            ])->all(), $ips);
            foreach ($matches as $match) {
                $server = $byId[$match['allocationId']]->server ?? null;
                $rows[] = $match + [
                    'server' => $server?->name,
                    'current' => PortTable::profileFor(is_array($match['ip']['ports'] ?? null) ? $match['ip']['ports'] : [], $match['port']),
                ];
            }
        }

        return $this->view->make('admin.extensions.ipguard.index', [
            'root' => '/admin/extensions/ipguard',
            'blueprint' => $this->blueprint,
            'texts' => $texts,
            'keySuffix' => $this->gateway->keySuffix(),
            'error' => $error,
            'ips' => $ips,
            'rows' => $rows,
            'profiles' => array_map(static fn (Profile $profile): string => $profile->value, Profile::cases()),
            'protos' => array_map(static fn (PortProto $proto): string => $proto->value, PortProto::cases()),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $texts = $this->texts($request);
        $data = $request->validate(['api_key' => ['required', 'string', 'max:200']]);
        $key = trim($data['api_key']);
        if (!str_starts_with($key, 'agk_') || preg_match('/\s/', $key) === 1) {
            $this->alert->danger($texts->get('admin.keyInvalid'))->flash();

            return $this->back();
        }
        $this->gateway->saveKey($key);
        $this->alert->success($texts->get('admin.keySaved'))->flash();
        $this->checkScopes($texts);

        return $this->back();
    }

    public function post(Request $request): RedirectResponse
    {
        $texts = $this->texts($request);
        if ($this->gateway->client() === null) {
            $this->alert->danger($texts->get('admin.keyMissing'))->flash();

            return $this->back();
        }
        $this->checkScopes($texts);

        return $this->back();
    }

    public function put(Request $request): RedirectResponse
    {
        $texts = $this->texts($request);
        $profiles = array_map(static fn (Profile $profile): string => $profile->value, Profile::cases());
        $protos = array_map(static fn (PortProto $proto): string => $proto->value, PortProto::cases());
        $data = $request->validate([
            'allocation_id' => ['required', 'integer'],
            'profile' => ['nullable', 'string', 'in:' . implode(',', $profiles)],
            'proto' => ['nullable', 'string', 'in:' . implode(',', $protos)],
        ]);
        $client = $this->gateway->client();
        if ($client === null) {
            $this->alert->danger($texts->get('admin.keyMissing'))->flash();

            return $this->back();
        }
        $allocation = Allocation::query()->findOrFail((int) $data['allocation_id']);
        $address = ($allocation->ip_alias ?: $allocation->ip) . ':' . $allocation->port;

        try {
            (new ProfileAssigner($client, new AllocationMatcher(), $this->gateway->locker(), (string) $this->gateway->scope()))->assign([
                'id' => (int) $allocation->id,
                'ip' => (string) $allocation->ip,
                'ip_alias' => $allocation->ip_alias,
                'port' => (int) $allocation->port,
                'server_id' => $allocation->server_id === null ? null : (int) $allocation->server_id,
            ], $data['profile'] ?? null, $data['proto'] ?? null);
            $this->alert->success($texts->get('admin.saved', ['address' => $address]))->flash();
        } catch (PortInRange $exception) {
            $this->alert->danger($texts->get('admin.inRange', ['range' => $exception->row['from'] . '-' . $exception->row['to']]))->flash();
        } catch (AllocationNotProtected) {
            $this->alert->danger($texts->get('admin.notProtected'))->flash();
        } catch (LockUnavailable) {
            $this->alert->danger($texts->get('admin.locked'))->flash();
        } catch (ApiException $exception) {
            $this->alert->danger($texts->get('admin.apiError', ['code' => $exception->getErrorCode()]))->flash();
        } finally {
            $this->gateway->directory()?->forget();
        }

        return $this->back();
    }

    public function delete(Request $request, string $target, string $id): RedirectResponse
    {
        $texts = $this->texts($request);
        if ($target === 'key') {
            $this->gateway->forgetKey();
            $this->alert->success($texts->get('admin.keyRemoved'))->flash();
        } elseif ($target === 'links') {
            $this->gateway->issuer()?->purge();
            $this->alert->success($texts->get('admin.linksPurged'))->flash();
        }

        return $this->back();
    }

    private function checkScopes(Texts $texts): void
    {
        $client = $this->gateway->client();
        $gate = $this->gateway->keyGate();
        if ($client === null || $gate === null) {
            return;
        }
        try {
            $result = ScopeCheck::run($client);
        } catch (ApiException $exception) {
            if ($exception->isKeyProblem()) {
                $gate->refuse(time());
                $this->alert->danger($texts->get('admin.keyRefused'))->flash();
            } else {
                $this->alert->danger($texts->get('admin.apiError', ['code' => $exception->getErrorCode()]))->flash();
            }

            return;
        }
        $gate->clear();
        $this->gateway->directory()?->forget();
        if ($result['missing'] !== []) {
            $this->alert->warning($texts->get('admin.scopesMissing', ['scopes' => implode(', ', $result['missing'])]))->flash();

            return;
        }
        $this->alert->success($texts->get('admin.testOk', ['count' => $result['ips']]))->flash();
    }

    private function texts(Request $request): Texts
    {
        $language = $request->user()?->language;
        if (!is_string($language) || $language === '' || $language === 'en') {
            $language = $request->getPreferredLanguage(['en', 'fr']) ?? 'en';
        }

        return Texts::for($language);
    }

    private function back(): RedirectResponse
    {
        return redirect()->route('admin.extensions.ipguard.index');
    }
}
