<?php

namespace ProtectedIps\Pelican\Filament\Server\Pages;

use App\Enums\SubuserPermission;
use App\Models\Allocation;
use App\Models\Server;
use App\Traits\Filament\BlockAccessInConflict;
use ProtectedIps\Pelican\Support\Guard;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Livewire\Attributes\Url;
use Throwable;

class Protection extends Page
{
    use BlockAccessInConflict {
        canAccess as protected canAccessOutsideConflict;
    }

    protected static string|BackedEnum|null $navigationIcon = 'tabler-shield-check';

    protected static ?string $slug = 'protection';

    protected static ?int $navigationSort = 25;

    protected string $view = 'arkya-guard::protection';

    #[Url(as: 'allocation')]
    public ?int $allocation = null;

    public static function canAccess(): bool
    {
        $server = Filament::getTenant();
        if (!$server instanceof Server || !static::canAccessOutsideConflict()) {
            return false;
        }
        if (!(user()?->can(SubuserPermission::AllocationRead, $server) ?? false)) {
            return false;
        }

        try {
            return app(Guard::class)->resolver()?->visible(self::allocationsOf($server)) ?? false;
        } catch (Throwable $error) {
            report($error);

            return false;
        }
    }

    public static function getNavigationLabel(): string
    {
        return trans('arkya-guard::strings.server.navigation');
    }

    public function getTitle(): string
    {
        return trans('arkya-guard::strings.server.title');
    }

    public function choose(int $allocation): void
    {
        $this->allocation = $allocation;
    }

    protected function getViewData(): array
    {
        $server = Filament::getTenant();
        $state = ['status' => 'unavailable', 'targets' => [], 'selected' => null, 'url' => null];
        if ($server instanceof Server) {
            try {
                $state = app(Guard::class)->resolver()?->resolve(
                    $server->uuid,
                    self::allocationsOf($server),
                    $server->allocation_id,
                    $this->allocation,
                ) ?? $state;
            } catch (Throwable $error) {
                report($error);
            }
        }

        return ['state' => $state];
    }

    private static function allocationsOf(Server $server): array
    {
        return $server->allocations
            ->map(fn (Allocation $allocation) => ['id' => $allocation->id, 'ip' => $allocation->ip, 'port' => $allocation->port])
            ->values()
            ->all();
    }
}
