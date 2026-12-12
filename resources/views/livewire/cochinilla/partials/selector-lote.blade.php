{{-- Elegir el lote por campo y mes (formulario de venteado o filtrado abierto sin lote). Requiere $proceso: venteado | filtrado --}}
@php
    $lotes = $this->lotesDelCampo();
    $clave = $proceso === 'venteado' ? 'venteados' : 'filtrados';
@endphp
<div class="rounded-[10px] border border-mist p-3">
    <p class="mb-2 text-sm font-medium text-ink">¿A qué lote corresponde? Elige el campo y el mes</p>
    <div class="flex flex-wrap items-end gap-3">
        <div class="w-56">
            <x-select-campo label="Campo" wire:model.live="campoLote" />
        </div>
        <div>
            <x-label value="Mes" />
            <x-input type="month" wire:model.live="mesLote" class="!w-auto" />
        </div>
    </div>
    @if ($campoLote)
        <div class="mt-3 max-h-56 overflow-y-auto rounded-[10px] border border-hairline">
            <table class="w-full text-sm">
                <thead class="sticky top-0 bg-fog text-left text-xs text-graphite">
                    <tr>
                        <th class="px-3 py-2 font-medium">Lote</th>
                        <th class="px-3 py-2 font-medium">Fecha</th>
                        <th class="px-3 py-2 text-right font-medium">Kilos</th>
                        <th class="px-3 py-2 font-medium">Observación</th>
                        <th class="px-3 py-2 font-medium">{{ ucfirst($proceso) }}</th>
                        <th class="px-3 py-2"></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($lotes as $l)
                        <tr class="border-t border-hairline" wire:key="lote-{{ $proceso }}-{{ $l['id'] }}">
                            <td class="px-3 py-2 font-semibold tabular-nums text-ink">{{ $l['lote'] }}</td>
                            <td class="px-3 py-2 tabular-nums">{{ formatear_fecha($l['fecha']) }}</td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ number_format($l['kilos'], 2) }}</td>
                            <td class="px-3 py-2 text-graphite">{{ $l['observacion'] }}</td>
                            <td class="px-3 py-2">
                                @if ($l[$clave])
                                    <span class="rounded-[6px] bg-green-50 px-1.5 py-0.5 text-xs font-medium text-green-700 dark:bg-green-400/10 dark:text-green-400">{{ $l[$clave] }} día(s)</span>
                                @else
                                    <span class="text-xs text-pewter">sin registrar</span>
                                @endif
                            </td>
                            <td class="px-3 py-2 text-right">
                                <x-button type="button" wire:click="elegirLote({{ $l['id'] }})" wire:loading.attr="disabled">Elegir</x-button>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="px-3 py-3 text-graphite">No hay lotes de {{ $campoLote }} en ese mes. Prueba con otro mes.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    @endif
    <p class="mt-2 text-xs text-pewter">Para pegar varios lotes desde el Excel, deja esto sin elegir y escribe el n° de lote en cada fila.</p>
</div>
