{{-- Stock → Items list: specialty → company → area → Implants / Instruments → the list. --}}
<x-filament-panels::page>
    @if ($this->showsList())
        {{ $this->table }}
    @else
        @php($windows = $this->windows())

        @if ($windows === [])
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ $this->emptyMessage() }}</p>
        @else
            <div class="grid grid-cols-2 gap-3 md:grid-cols-4 xl:grid-cols-6" data-items-windows>
                @foreach ($windows as $window)
                    <a href="{{ $window['url'] }}" wire:navigate
                       class="flex min-h-20 flex-col items-center justify-center gap-2 rounded-xl bg-white p-3 text-center font-semibold text-gray-800 shadow-sm ring-1 ring-gray-950/5 transition hover:bg-primary-50 hover:text-primary-700 hover:ring-primary-600/30 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-600 dark:bg-gray-900 dark:text-gray-100 dark:ring-white/10 dark:hover:bg-primary-500/10">
                        @svg($window['icon'], 'size-10 text-primary-600 dark:text-primary-400')
                        <span class="ot-section-window-label">{{ $window['label'] }}</span>
                        @if ($window['count'] !== null)
                            <span class="text-xs text-gray-500 dark:text-gray-400">{{ trans_choice(':count item|:count items', $window['count'], ['count' => \App\Support\Locale\Display::number($window['count'])]) }}</span>
                        @endif
                        @if (filled($window['note']))
                            <span class="text-xs text-gray-500 dark:text-gray-400">{{ $window['note'] }}</span>
                        @endif
                    </a>
                @endforeach
            </div>
        @endif
    @endif
</x-filament-panels::page>
