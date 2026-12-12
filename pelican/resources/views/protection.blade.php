<x-filament-panels::page>
    @if (count($state['targets']) > 1)
        <div style="display: flex; flex-wrap: wrap; gap: 0.5rem;">
            @foreach ($state['targets'] as $target)
                <x-filament::button
                    size="sm"
                    :color="$target['id'] === $state['selected'] ? 'primary' : 'gray'"
                    :outlined="$target['id'] !== $state['selected']"
                    wire:click="choose({{ (int) $target['id'] }})"
                >
                    {{ $target['address'] }}
                </x-filament::button>
            @endforeach
        </div>
    @endif

    @if ($state['status'] === 'ready' && $state['url'])
        <iframe
            src="{{ $state['url'] }}"
            title="{{ trans('arkya-guard::strings.server.frame_title') }}"
            referrerpolicy="no-referrer"
            sandbox="allow-scripts allow-same-origin allow-popups"
            loading="lazy"
            style="display: block; width: 100%; min-height: 80vh; border: 0; border-radius: 0.75rem;"
        ></iframe>
    @elseif ($state['status'] === 'hidden')
        <x-filament::section>
            {{ trans('arkya-guard::strings.server.none') }}
        </x-filament::section>
    @else
        <x-filament::section>
            {{ trans('arkya-guard::strings.server.unavailable') }}
        </x-filament::section>
    @endif
</x-filament-panels::page>
