<?php

declare(strict_types=1);

namespace Pterodactyl\BlueprintFramework\Extensions\ipguard\Http\Controllers;

use Arkya\Guard\ApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Pterodactyl\BlueprintFramework\Extensions\ipguard\Services\AllocationMatcher;
use Pterodactyl\BlueprintFramework\Extensions\ipguard\Services\Gateway;
use Pterodactyl\BlueprintFramework\Extensions\ipguard\Services\ProtectionService;
use Pterodactyl\BlueprintFramework\Extensions\ipguard\Services\Texts;
use Pterodactyl\Http\Controllers\Controller;
use Pterodactyl\Models\Permission;
use Pterodactyl\Models\Server;

class ProtectionController extends Controller
{
    public function __construct(private readonly Gateway $gateway)
    {
    }

    public function status(Request $request, Server $server): JsonResponse
    {
        $texts = $this->texts($request);
        if (!$this->allowed($request, $server)) {
            return $this->json(['visible' => false, 'label' => $texts->get('client.tab')]);
        }

        return $this->json($this->service($texts)->status($this->allocations($server)));
    }

    public function show(Request $request, Server $server): JsonResponse
    {
        $texts = $this->texts($request);
        if (!$this->allowed($request, $server)) {
            return $this->json(['state' => 'none', 'title' => $texts->get('client.title'), 'targets' => [], 'selected' => null, 'url' => null, 'texts' => $texts->all('client.')], 403);
        }

        $selected = $request->query('allocation');
        $selectedId = is_string($selected) && ctype_digit($selected) ? (int) $selected : null;
        $page = $this->service($texts)->page($server->uuid, $this->allocations($server), $selectedId);
        $page['texts'] = $texts->all('client.');

        return $this->json($page);
    }

    private function service(Texts $texts): ProtectionService
    {
        return new ProtectionService(
            $this->gateway->directory(),
            $this->gateway->issuer(),
            new AllocationMatcher(),
            $texts,
            static function (\Throwable $error): void {
                Log::warning('ipguard: protection unavailable', [
                    'code' => $error instanceof ApiException ? $error->getErrorCode() : get_class($error),
                    'status' => $error instanceof ApiException ? $error->getStatus() : null,
                ]);
            },
        );
    }

    private function allowed(Request $request, Server $server): bool
    {
        $user = $request->user();

        return $user !== null && $user->can(Permission::ACTION_ALLOCATION_READ, $server);
    }

    private function allocations(Server $server): array
    {
        $primary = (int) $server->allocation_id;

        return $server->allocations()
            ->get(['id', 'ip', 'ip_alias', 'port', 'server_id'])
            ->sortBy(static fn ($allocation): int => (int) $allocation->id === $primary ? 0 : 1)
            ->map(static fn ($allocation): array => [
                'id' => (int) $allocation->id,
                'ip' => (string) $allocation->ip,
                'ip_alias' => $allocation->ip_alias,
                'port' => (int) $allocation->port,
                'server_id' => (int) $allocation->server_id,
            ])
            ->values()
            ->all();
    }

    private function texts(Request $request): Texts
    {
        $language = $request->user()?->language;
        if (!is_string($language) || $language === '' || $language === 'en') {
            $language = $request->getPreferredLanguage(['en', 'fr']) ?? 'en';
        }

        return Texts::for($language);
    }

    private function json(array $body, int $status = 200): JsonResponse
    {
        return new JsonResponse($body, $status, ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }
}
