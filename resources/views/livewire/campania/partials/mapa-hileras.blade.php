{{-- El campo con sus hileras. Requiere $campania, $hileras, $sectores y $dibujo (CampaniaSectorConsulta::dibujo) --}}
@php $chip ??= 'inline-flex items-center gap-1 rounded-[6px] px-1.5 py-0.5 text-[11px] font-medium text-white'; @endphp
@php
    // Bloques seguidos de hileras del mismo grupo (o sin grupo)
    $bloques = [];
    foreach ($dibujo['filas'] as $fila) {
        $ultimo = count($bloques) - 1;
        if ($ultimo >= 0 && $bloques[$ultimo]['sector'] === $fila['sector']) {
            $bloques[$ultimo]['filas'][] = $fila;
        } else {
            $bloques[] = ['sector' => $fila['sector'], 'filas' => [$fila]];
        }
    }
    $alto = max(6, min(22, intdiv($altoMapa ?? 340, max(1, count($dibujo['filas'])))));
    $numerar = count($dibujo['filas']) <= 30;
@endphp
<div>
    <p class="mb-1 text-xs font-semibold uppercase text-graphite">Campo {{ $campania->campo }} · {{ $hileras }} hileras</p>
    <div class="space-y-1 rounded-[10px] border border-mist bg-paper p-2">
        @foreach ($bloques as $b)
            @php
                $s = $b['sector'] !== null ? ($sectores[$b['sector']] ?? null) : null;
                $etapa = $b['filas'][0]['etapa'];
            @endphp
            <div class="flex items-stretch gap-2">
                <div class="flex-1 space-y-[2px]">
                    @foreach ($b['filas'] as $fila)
                        <div class="flex items-center gap-1" title="Hilera {{ $fila['hilera'] }}{{ $s ? ' · ' . $s['nombre'] . ' · ' . \App\Services\Campania\Sector\CampaniaSectorReglas::nombre($fila['etapa']) : ' · sin siembra' }}">
                            <span class="w-5 text-right text-[10px] tabular-nums text-pewter">{{ $numerar || $fila['hilera'] % 5 === 0 || $fila['hilera'] === 1 ? $fila['hilera'] : '' }}</span>
                            <div class="flex-1 rounded-[3px]" style="height: {{ $alto }}px; background: {{ $fila['color'] }}; {{ $s ? '' : 'background-image: repeating-linear-gradient(45deg, transparent 0 4px, rgb(0 0 0 / .06) 4px 8px)' }}"></div>
                        </div>
                    @endforeach
                </div>
                <div class="w-28 shrink-0 border-l-2 pl-2 text-xs" style="border-color: {{ $s ? \App\Services\Campania\Sector\CampaniaSectorReglas::color($etapa) : '#CBD5E1' }}">
                    @if ($s)
                        <p class="font-semibold text-ink">{{ $s['nombre'] }}</p>
                        <p class="text-graphite">hileras {{ $s['hilera_desde'] }}–{{ $s['hilera_hasta'] }}</p>
                        <p class="mt-0.5"><span class="{{ $chip }}" style="background: {{ \App\Services\Campania\Sector\CampaniaSectorReglas::color($etapa) }}">{{ \App\Services\Campania\Sector\CampaniaSectorReglas::nombre($etapa) }}</span></p>
                    @else
                        <p class="text-pewter">Sin siembra</p>
                    @endif
                </div>
            </div>
        @endforeach
    </div>
</div>
