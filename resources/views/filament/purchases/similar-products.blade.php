{{-- Productos/servicios del catálogo parecidos a la descripción capturada. --}}
@php($acknowledgedIds ??= [])
<ul class="w-full rounded-lg border border-gray-200 bg-white text-sm dark:border-white/10 dark:bg-gray-900">
    @foreach ($matches as $match)
        <li @class([
            'flex flex-wrap items-start gap-x-3 gap-y-1 px-3 py-2',
            'border-t border-gray-200 dark:border-white/10' => ! $loop->first,
        ])>
            <span class="w-12 shrink-0 font-semibold tabular-nums text-gray-950 dark:text-white">{{ $match->percentage() }}%</span>

            <span class="min-w-0 flex-1 text-gray-700 dark:text-gray-300">
                <span class="block break-words">{{ \Illuminate\Support\Str::limit(trim($match->product->name), 180) }}</span>
                <span class="text-xs text-gray-500 dark:text-gray-400">Código: {{ $match->product->code }}</span>
            </span>

            <span class="flex shrink-0 flex-wrap gap-1">
                @if ($match->product->status === 'pendiente')
                    <x-filament::badge color="warning">Solicitud pendiente</x-filament::badge>
                @else
                    <x-filament::badge color="success">En catálogo</x-filament::badge>
                @endif

                @if ($match->measuresDiffer)
                    <x-filament::badge color="gray">Medidas distintas</x-filament::badge>
                @endif

                @if (in_array($match->product->id, $acknowledgedIds, true))
                    <x-filament::badge color="info">El solicitante la vio</x-filament::badge>
                @endif
            </span>
        </li>
    @endforeach
</ul>
