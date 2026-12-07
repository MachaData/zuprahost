{{-- El panel usa la hoja de estilos de Filament tal cual, así que la
     maquetación propia va en línea y no depende de utilidades que quizá no
     estén compiladas. --}}
<x-filament-widgets::widget>
    <x-filament::section
        heading="Próximos vencimientos"
        description="Servicios y dominios de los próximos 30 días, y lo vencido que sigue sin renovarse."
    >
        @if ($rows->isEmpty())
            <p class="text-sm text-gray-500 dark:text-gray-400">Nada vence en los próximos 30 días.</p>
        @else
            <div style="display: grid; margin: -0.5rem 0;">
                @foreach ($rows as $row)
                    <a
                        href="{{ $row['url'] }}"
                        style="display: flex; align-items: center; gap: 0.75rem; padding: 0.7rem 0; {{ $loop->first ? '' : 'border-top: 1px solid rgb(127 127 127 / 0.16);' }}"
                    >
                        <div style="min-width: 0; flex: 1;">
                            <p class="text-sm font-medium text-gray-950 dark:text-white" style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">
                                {{ $row['name'] }}
                            </p>
                            <p class="text-xs text-gray-500 dark:text-gray-400" style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">
                                {{ $row['type'] }} · {{ $row['client'] ?? 'Sin cliente' }}
                                @if ($showAmounts && $row['amount'])
                                    · S/ {{ number_format($row['amount'], 2) }}
                                @endif
                            </p>
                        </div>
                        <div style="flex-shrink: 0; display: grid; justify-items: end; gap: 0.25rem;">
                            <x-filament::badge :color="$row['days'] < 0 ? 'danger' : ($row['days'] <= 7 ? 'warning' : 'gray')">
                                @if ($row['days'] < 0)
                                    Venció hace {{ abs($row['days']) }} {{ abs($row['days']) === 1 ? 'día' : 'días' }}
                                @elseif ($row['days'] === 0)
                                    Vence hoy
                                @else
                                    En {{ $row['days'] }} {{ $row['days'] === 1 ? 'día' : 'días' }}
                                @endif
                            </x-filament::badge>
                            <span class="text-xs text-gray-500 dark:text-gray-400">{{ $row['date']->format('d/m/Y') }}</span>
                        </div>
                    </a>
                @endforeach
            </div>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
