{{-- Filas del Excel que se parecen a algo del catálogo o a otra fila del archivo. --}}
<div class="w-full rounded-lg border border-gray-200 bg-white text-sm dark:border-white/10 dark:bg-gray-900" style="max-height: 24rem; overflow-y: auto">
    @foreach ($rows as $row)
        <div @class([
            'px-3 py-2',
            'border-t border-gray-200 dark:border-white/10' => ! $loop->first,
        ])>
            <p class="font-medium text-gray-950 dark:text-white">
                Fila {{ $row['row'] }}: {{ \Illuminate\Support\Str::limit($row['description'], 140) }}
            </p>

            <ul class="mt-1 space-y-1">
                @foreach ($row['matches'] as $match)
                    <li class="flex flex-wrap items-start gap-x-3 gap-y-1 pl-4">
                        <span class="w-12 shrink-0 font-semibold tabular-nums text-gray-950 dark:text-white">{{ $match['percentage'] }}%</span>

                        <span class="min-w-0 flex-1 text-gray-700 dark:text-gray-300">
                            <span class="block break-words">{{ \Illuminate\Support\Str::limit($match['description'], 140) }}</span>
                            @if (filled($match['code']))
                                <span class="text-xs text-gray-500 dark:text-gray-400">Código: {{ $match['code'] }}</span>
                            @endif
                        </span>

                        <span class="flex shrink-0 flex-wrap gap-1">
                            <x-filament::badge :color="match ($match['source']) {
                                'En catálogo' => 'success',
                                'Solicitud pendiente' => 'warning',
                                default => 'info',
                            }">{{ $match['source'] }}</x-filament::badge>

                            @if ($match['measuresDiffer'])
                                <x-filament::badge color="gray">Medidas distintas</x-filament::badge>
                            @endif
                        </span>
                    </li>
                @endforeach
            </ul>
        </div>
    @endforeach
</div>
