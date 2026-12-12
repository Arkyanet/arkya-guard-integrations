<?php

namespace ProtectedIps\Pelican\Filament\Admin\Pages;

use App\Models\Allocation;
use Arkya\Guard\ApiException;
use ProtectedIps\Pelican\Services\ApiKey;
use ProtectedIps\Pelican\Services\ErrorText;
use ProtectedIps\Pelican\Services\LockUnavailable;
use ProtectedIps\Pelican\Services\PortTable;
use ProtectedIps\Pelican\Services\ProfileWriter;
use ProtectedIps\Pelican\Services\ScopeCheck;
use ProtectedIps\Pelican\Support\Guard;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\SelectColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use InvalidArgumentException;

class GuardSettings extends Page implements HasTable
{
    use InteractsWithTable;

    private const NO_PROFILE = 'none';

    protected static string|BackedEnum|null $navigationIcon = 'tabler-shield-check';

    protected static ?string $slug = 'ip-protection';

    public ?array $data = [];

    private ?array $leased = null;

    public static function canAccess(): bool
    {
        return user()?->isRootAdmin() ?? false;
    }

    public static function getNavigationLabel(): string
    {
        return trans('arkya-guard::strings.admin.navigation');
    }

    public static function getNavigationGroup(): ?string
    {
        return trans('admin/dashboard.advanced');
    }

    public function getTitle(): string
    {
        return trans('arkya-guard::strings.admin.title');
    }

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        $masked = $this->guard()->maskedKey();

        return $schema
            ->components([
                Section::make(trans('arkya-guard::strings.admin.connection'))
                    ->description(trans('arkya-guard::strings.admin.connection_help'))
                    ->schema([
                        TextInput::make('api_key')
                            ->label(trans('arkya-guard::strings.admin.api_key'))
                            ->password()
                            ->autocomplete('off')
                            ->placeholder($masked ?? 'agk_…')
                            ->helperText(match (true) {
                                $masked === null => trans('arkya-guard::strings.admin.api_key_missing'),
                                $this->guard()->refused() => trans('arkya-guard::strings.admin.api_key_refused', ['key' => $masked]),
                                default => trans('arkya-guard::strings.admin.api_key_set', ['key' => $masked]),
                            })
                            ->required($masked === null)
                            ->maxLength(256),
                    ]),
            ])
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([
                        Action::make('save')
                            ->label(trans('arkya-guard::strings.admin.save'))
                            ->submit('save'),
                    ])->key('form-actions'),
                ]),
            Section::make(trans('arkya-guard::strings.admin.allocations'))
                ->description(trans('arkya-guard::strings.admin.allocations_help'))
                ->schema([EmbeddedTable::make()]),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('test')
                ->label(trans('arkya-guard::strings.admin.test'))
                ->icon('tabler-plug-connected')
                ->visible(fn () => $this->guard()->configured())
                ->action(fn () => $this->testConnection()),
            Action::make('purge')
                ->label(trans('arkya-guard::strings.admin.purge'))
                ->icon('tabler-refresh')
                ->visible(fn () => $this->guard()->configured())
                ->action(function () {
                    $this->guard()->purgeLinks();
                    Notification::make()->title(trans('arkya-guard::strings.admin.purged'))->success()->send();
                }),
            Action::make('forget')
                ->label(trans('arkya-guard::strings.admin.forget'))
                ->icon('tabler-trash')
                ->color('danger')
                ->requiresConfirmation()
                ->modalDescription(trans('arkya-guard::strings.admin.forget_confirm'))
                ->visible(fn () => $this->guard()->configured())
                ->action(function () {
                    $this->guard()->forgetKey();
                    $this->leased = null;
                    Notification::make()->title(trans('arkya-guard::strings.admin.forgotten'))->success()->send();
                }),
        ];
    }

    public function save(): void
    {
        $value = (string) ($this->form->getState()['api_key'] ?? '');
        $this->data = ['api_key' => null];
        if (trim($value) === '') {
            return;
        }

        try {
            $key = ApiKey::normalise($value);
        } catch (InvalidArgumentException) {
            Notification::make()->title(trans('arkya-guard::strings.admin.api_key_invalid'))->danger()->send();

            return;
        }

        try {
            $check = ScopeCheck::run($this->guard()->client($key));
        } catch (ApiException $error) {
            if ($error->isKeyProblem()) {
                $this->notifyError($error);

                return;
            }
            $this->guard()->saveKey($key);
            $this->leased = null;
            $this->notifyError($error, trans('arkya-guard::strings.admin.saved_unverified'));

            return;
        }

        $this->guard()->saveKey($key);
        $this->leased = null;
        $this->notifyCheck(trans('arkya-guard::strings.admin.saved'), $check);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => Allocation::query()
                ->with(['node', 'server'])
                ->whereIn('ip', array_keys($this->leased())))
            ->defaultSort('ip')
            ->paginated([25, 50, 100])
            ->emptyStateHeading(trans('arkya-guard::strings.admin.no_allocations'))
            ->emptyStateDescription(fn () => match (true) {
                !$this->guard()->configured() => trans('arkya-guard::strings.admin.api_key_missing'),
                $this->guard()->refused() => trans('arkya-guard::strings.errors.key'),
                default => trans('arkya-guard::strings.admin.no_allocations_help'),
            })
            ->columns([
                TextColumn::make('address')
                    ->label(trans('arkya-guard::strings.admin.column_address'))
                    ->state(fn (Allocation $allocation) => $allocation->ip . ':' . $allocation->port),
                TextColumn::make('node.name')
                    ->label(trans('arkya-guard::strings.admin.column_node')),
                TextColumn::make('server.name')
                    ->label(trans('arkya-guard::strings.admin.column_server'))
                    ->placeholder(trans('arkya-guard::strings.admin.unassigned')),
                TextColumn::make('status')
                    ->label(trans('arkya-guard::strings.admin.column_status'))
                    ->badge()
                    ->state(fn (Allocation $allocation) => $this->statusLabel($this->leased()[$allocation->ip]['status'] ?? null)),
                SelectColumn::make('profile')
                    ->label(trans('arkya-guard::strings.admin.column_profile'))
                    ->options($this->profileOptions())
                    ->selectablePlaceholder(false)
                    ->state(fn (Allocation $allocation) => PortTable::profileFor($this->leased()[$allocation->ip]['ports'] ?? [], $allocation->port) ?? self::NO_PROFILE)
                    ->updateStateUsing(fn (Allocation $allocation, ?string $state) => $this->applyProfile($allocation, $state)),
            ]);
    }

    private function applyProfile(Allocation $allocation, ?string $state): ?string
    {
        $writer = $this->guard()->profileWriter();
        if ($writer === null) {
            return null;
        }
        $profile = $state === null || $state === self::NO_PROFILE ? null : $state;
        $address = $allocation->ip . ':' . $allocation->port;

        try {
            $result = $writer->apply($allocation->ip, (int) $allocation->port, $profile);
        } catch (LockUnavailable) {
            Notification::make()->title(trans('arkya-guard::strings.admin.busy'))->warning()->send();

            return null;
        } catch (InvalidArgumentException) {
            Notification::make()->title(trans('arkya-guard::strings.errors.ports'))->danger()->send();

            return null;
        } catch (ApiException $error) {
            $this->notifyError($error);

            return null;
        } finally {
            $this->leased = null;
        }

        match ($result) {
            ProfileWriter::GONE => Notification::make()->title(trans('arkya-guard::strings.admin.ip_gone'))->warning()->send(),
            ProfileWriter::UNCHANGED => Notification::make()->title(trans('arkya-guard::strings.admin.profile_unchanged', ['address' => $address]))->success()->send(),
            default => Notification::make()->title(trans('arkya-guard::strings.admin.profile_saved', ['address' => $address]))->success()->send(),
        };

        return $result === ProfileWriter::GONE ? null : $state;
    }

    private function testConnection(): void
    {
        $client = $this->guard()->client();
        if ($client === null) {
            return;
        }

        try {
            $this->guard()->directory()?->fresh();
            $check = ScopeCheck::run($client);
        } catch (ApiException $error) {
            $this->notifyError($error);

            return;
        }
        $this->leased = null;
        $this->notifyCheck(trans('arkya-guard::strings.admin.test_ok'), $check);
    }

    private function notifyCheck(string $title, array $check): void
    {
        $count = trans_choice('arkya-guard::strings.admin.ips_found', $check['ips'], ['count' => $check['ips']]);
        if ($check['missing'] !== []) {
            Notification::make()
                ->title($title)
                ->body($count . ' ' . trans('arkya-guard::strings.errors.scope', ['scopes' => implode(', ', $check['missing'])]))
                ->warning()
                ->persistent()
                ->send();

            return;
        }

        Notification::make()->title($title)->body($count)->success()->send();
    }

    private function leased(): array
    {
        if ($this->leased !== null) {
            return $this->leased;
        }
        $this->leased = [];
        foreach ($this->guard()->directory()?->ips() ?? [] as $ip) {
            if (is_string($ip['ip'] ?? null) && ($ip['status'] ?? null) !== 'DELETED') {
                $this->leased[$ip['ip']] = $ip;
            }
        }

        return $this->leased;
    }

    private function profileOptions(): array
    {
        $options = [self::NO_PROFILE => trans('arkya-guard::strings.profiles.none')];
        foreach (PortTable::profiles() as $profile) {
            $options[$profile] = trans('arkya-guard::strings.profiles.' . str_replace('-', '_', $profile));
        }

        return $options;
    }

    private function statusLabel(?string $status): string
    {
        return match ($status) {
            'ACTIVE' => trans('arkya-guard::strings.statuses.active'),
            'SIMULATION' => trans('arkya-guard::strings.statuses.simulation'),
            'PAUSED' => trans('arkya-guard::strings.statuses.paused'),
            'SUSPENDED' => trans('arkya-guard::strings.statuses.suspended'),
            default => trans('arkya-guard::strings.statuses.unknown'),
        };
    }

    private function notifyError(ApiException $error, ?string $title = null): void
    {
        [$key, $replace] = ErrorText::for($error);

        Notification::make()
            ->title($title ?? trans('arkya-guard::strings.admin.error'))
            ->body(trans('arkya-guard::strings.' . $key, $replace))
            ->danger()
            ->send();
    }

    private function guard(): Guard
    {
        return app(Guard::class);
    }
}
