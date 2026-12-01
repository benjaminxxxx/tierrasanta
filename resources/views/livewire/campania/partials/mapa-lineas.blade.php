{{-- Línea de tiempo de cada siembra. Requiere $sectores, $dibujo (CampaniaSectorConsulta::dibujo) y $etapas (CampaniaSectorReglas::ETAPAS) --}}
@php $chip ??= 'inline-flex items-center gap-1 rounded-[6px] px-1.5 py-0.5 text-[11px] font-medium text-white'; @endphp
<p class="mb-1 text-xs font-semibold uppercase text-graphite">Etapas de cada siembra en el tiempo</p>
<div class="space-y-3 rounded-[10px] border border-mist bg-paper p-3">
    @foreach ($dibujo['lineas'] as $linea)
        @php $s = $sectores[$linea['sector']] ?? null; @endphp
        <div>
            <div class="mb-1 flex items-center justify-between text-xs">
                <span class="font-medium text-ink">{{ $s['nombre'] ?? '' }} <span class="font-normal text-pewter">@if (!empty($s['fecha_siembra'])) · sembrada el {{ formatear_fecha($s['fecha_siembra']) }} @endif · hileras {{ $s['hilera_desde'] ?? '' }}–{{ $s['hilera_hasta'] ?? '' }}</span></span>
                @if (($s['origen'] ?? '') === 'detectado')
                    <span class="text-pewter" title="Armado por el sistema con las labores registradas; corrígelo si sabes cómo fue">detectado</span>
                @endif
            </div>
            <div class="relative h-6 overflow-hidden rounded-[6px] bg-fog">
                @foreach ($linea['tramos'] as $t)
                    <div class="absolute inset-y-0 flex items-center overflow-hidden whitespace-nowrap px-1 text-[10px] font-medium text-white"
                        style="left: {{ $t['izq'] }}%; width: {{ $t['ancho'] }}%; background: {{ \App\Services\Campania\Sector\CampaniaSectorReglas::color($t['etapa']) }}"
                        title="{{ \App\Services\Campania\Sector\CampaniaSectorReglas::nombre($t['etapa']) }} desde el {{ formatear_fecha($t['desde']) }}">
                        {{ $t['etapa'] ? \App\Services\Campania\Sector\CampaniaSectorReglas::nombre($t['etapa']) : '' }}
                    </div>
                @endforeach
                <div class="absolute inset-y-0 w-0.5 bg-ink" style="left: {{ $dibujo['marca'] }}%" title="{{ formatear_fecha($dibujo['fecha']) }}"></div>
            </div>
        </div>
    @endforeach
    <div class="flex justify-between text-[10px] tabular-nums text-pewter">
        <span>{{ formatear_fecha($dibujo['inicio']) }}</span><span>{{ formatear_fecha($dibujo['fin']) }}</span>
    </div>
    <div class="flex flex-wrap gap-1.5 border-t border-hairline pt-2">
        @foreach ($etapas as $clave => [$nombre, $color])
            <span class="{{ $chip }}" style="background: {{ $color }}">{{ $nombre }}</span>
        @endforeach
        <span class="{{ $chip }} !text-graphite" style="background: {{ \App\Services\Campania\Sector\CampaniaSectorReglas::SIN_ETAPA[1] }}">{{ \App\Services\Campania\Sector\CampaniaSectorReglas::SIN_ETAPA[0] }}</span>
    </div>
</div>
