{{-- Un solo x-data cubre toda la vista incluyendo el modal --}}
<div x-data="distribucionCombustible()" x-init="init()" class="space-y-4">
    <x-flex class="justify-between">
        <x-title>Distribución de Combustible</x-title>
        <x-button variant="success" @click="$wire.dispatch('descargarReporteDistribuciones')">
            <i class="fas fa-download"></i> Descargar Reporte
        </x-button>
    </x-flex>

    {{-- Filtros --}}
    <x-card>
        <x-flex class="justify-between w-full">
            @include('comun.selector-mes-base')
            <x-flex>
                <div class="mt-4">
                    <x-label value="Maquinaria" />
                    <x-searchable-select wire:model="filtroMaquinariaId" buscar="getMaquinarias"
                        placeholder="Filtrar por maquinaria" />
                </div>
            </x-flex>
        </x-flex>
    </x-card>

    {{-- Distribuciones sin salida: su salida se eliminó o se reemplazó (p. ej. al importar un kardex). Nunca se esconden. --}}
    @php
        $chip = 'inline-block rounded-[6px] px-1.5 py-0.5 text-xs font-medium whitespace-nowrap';
        $chipEstado = [
            'segura' => [$chip . ' bg-green-50 text-green-700 dark:bg-green-400/10 dark:text-green-400', 'Segura'],
            'dudosa' => [$chip . ' bg-amber-50 text-amber-700 dark:bg-amber-400/10 dark:text-amber-400', 'Elegir salida'],
            'duplicado' => [$chip . ' bg-red-50 text-red-700 dark:bg-red-400/10 dark:text-red-400', 'Ya reingresada'],
            'reingresado' => [$chip . ' bg-amber-50 text-amber-700 dark:bg-amber-400/10 dark:text-amber-400', 'Día reingresado'],
            'sin_candidata' => [$chip . ' bg-red-50 text-red-700 dark:bg-red-400/10 dark:text-red-400', 'Sin salida'],
        ];
        $otrosMeses = collect($pendientesPorMes)->except(sprintf('%04d-%02d', $anio, $mes));
        $nSeguras = collect($pendientes)->where('estado', 'segura')->count();
        $nDuplicados = collect($pendientes)->where('estado', 'duplicado')->count();
    @endphp
    @if (count($pendientes) || $otrosMeses->isNotEmpty())
        <div class="rounded-[10px] border border-mist bg-white dark:bg-transparent">
            <div class="rounded-t-[10px] bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:bg-amber-400/10 dark:text-amber-300" role="alert">
                <p class="font-medium">
                    <i class="fa fa-triangle-exclamation"></i>
                    {{ count($pendientes) }} distribución(es) de este mes sin salida
                </p>
                <p class="mt-1 text-amber-700 dark:text-amber-400">
                    Su salida se eliminó o se reemplazó (por ejemplo al importar un kardex). No se perdieron: enlázalas a su
                    salida, o elimina las que ya se volvieron a ingresar a mano.
                </p>
                @if ($otrosMeses->isNotEmpty())
                    <p class="mt-1">
                        Otros meses:
                        @foreach ($otrosMeses as $m => $n)
                            <button type="button" wire:click="irAMesPendiente('{{ $m }}')" class="underline underline-offset-2 hover:no-underline mr-2">
                                {{ \Carbon\Carbon::parse($m . '-01')->format('m/Y') }} ({{ $n }})
                            </button>
                        @endforeach
                    </p>
                @endif
            </div>

            @if (count($pendientes))
                @can(\App\Constants\Permisos::INSUMO_DISTRIBUCION_GESTIONAR)
                    <div class="flex flex-wrap items-end gap-3 border-b border-hairline px-4 py-3">
                        @if ($nSeguras)
                            <x-button size="sm" wire:click="enlazarSeguras">
                                <i class="fa fa-link"></i> Enlazar las {{ $nSeguras }} seguras
                            </x-button>
                        @endif
                        <div class="min-w-[260px] flex-1">
                            <x-label value="Motivo (para eliminar)" />
                            <x-input type="text" wire:model="motivoPendientes" class="w-full" placeholder="Ej.: se volvió a ingresar a mano el 14/12" />
                        </div>
                        @if ($nDuplicados)
                            <x-button size="sm" variant="outline" wire:click="eliminarDuplicados"
                                wire:confirm="¿Eliminar las {{ $nDuplicados }} distribuciones que ya se reingresaron igual (mismo día, máquina, campo y horas)?">
                                <i class="fa fa-trash"></i> Eliminar {{ $nDuplicados }} ya reingresadas
                            </x-button>
                        @endif
                    </div>
                @endcan

                <div class="overflow-x-auto">
                    <table class="w-full text-[13px]">
                        <thead class="bg-fog text-left text-xs text-graphite">
                            <tr>
                                <th class="px-3 py-2 font-medium">Fecha</th>
                                <th class="px-3 py-2 font-medium">Máquina</th>
                                <th class="px-3 py-2 font-medium">Campo</th>
                                <th class="px-3 py-2 font-medium text-right">Horas</th>
                                <th class="px-3 py-2 font-medium">Labor</th>
                                <th class="px-3 py-2 font-medium">Estado</th>
                                <th class="px-3 py-2 font-medium">Salida</th>
                                <th class="px-3 py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($pendientes as $p)
                                <tr class="border-t border-hairline align-top hover:bg-fog" wire:key="pend-{{ $p['id'] }}">
                                    <td class="px-3 py-2 whitespace-nowrap tabular-nums">{{ \Carbon\Carbon::parse($p['fecha'])->format('d/m/Y') }}</td>
                                    <td class="px-3 py-2">{{ $p['maquinaria'] }}</td>
                                    <td class="px-3 py-2">{{ $p['campo'] }}</td>
                                    <td class="px-3 py-2 text-right tabular-nums whitespace-nowrap">
                                        {{ number_format($p['horas'], 2) }}
                                        <span class="block text-xs text-pewter">{{ $p['hora_inicio'] }}–{{ $p['hora_fin'] }}</span>
                                    </td>
                                    <td class="px-3 py-2 max-w-[180px] truncate" title="{{ $p['actividad'] }}">{{ $p['actividad'] }}</td>
                                    <td class="px-3 py-2">
                                        <span class="{{ $chipEstado[$p['estado']][0] }}">{{ $chipEstado[$p['estado']][1] }}</span>
                                        <span class="block mt-1 text-xs text-pewter max-w-[260px]">{{ $p['nota'] }}</span>
                                        @if ($p['salida_anterior'])
                                            <span class="block text-xs text-pewter max-w-[260px]">Tenía: {{ $p['salida_anterior'] }}</span>
                                        @endif
                                    </td>
                                    <td class="px-3 py-2">
                                        @if (count($p['candidatas']))
                                            <select wire:model="salidaElegida.{{ $p['id'] }}"
                                                class="rounded-[6px] border-mist bg-transparent py-1 text-[13px] focus:border-carmin focus:ring-carmin/25">
                                                <option value="">— Elegir —</option>
                                                @foreach ($p['candidatas'] as $c)
                                                    <option value="{{ $c['id'] }}">{{ $c['label'] }}{{ $c['id'] === $p['sugerida'] ? ' (sugerida)' : '' }}</option>
                                                @endforeach
                                            </select>
                                        @else
                                            <span class="text-xs text-pewter">Sin despachos cercanos</span>
                                        @endif
                                    </td>
                                    <td class="px-3 py-2 whitespace-nowrap">
                                        @can(\App\Constants\Permisos::INSUMO_DISTRIBUCION_GESTIONAR)
                                            @if (count($p['candidatas']))
                                                <x-button size="xs" wire:click="asignarPendiente({{ $p['id'] }})">Enlazar</x-button>
                                            @endif
                                            <x-button size="xs" variant="ghost" wire:click="eliminarPendiente({{ $p['id'] }})"
                                                wire:confirm="¿Eliminar esta distribución? Se usa el motivo escrito arriba." title="Eliminar">
                                                <i class="fa fa-trash"></i>
                                            </x-button>
                                        @endcan
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    @endif

    {{-- Tabla principal --}}
    <x-card class="overflow-x-auto">
        <table class="w-full text-sm border-separate border-spacing-0">
            <thead>
                <tr class="text-left text-xs uppercase text-muted-foreground">
                    <th class="py-2 px-3 border-b border-border">Fecha</th>
                    <th class="py-2 px-3 border-b border-border">Maquinaria / Campo</th>
                    <th class="py-2 px-3 border-b border-border text-right">Inicio</th>
                    <th class="py-2 px-3 border-b border-border text-right">Fin</th>
                    <th class="py-2 px-3 border-b border-border text-right">Horas</th>
                    <th class="py-2 px-3 border-b border-border text-right">Cant. Comb.</th>
                    <th class="py-2 px-3 border-b border-border text-right">Costo Comb.</th>
                    <th class="py-2 px-3 border-b border-border text-right">Ingreso</th>
                    <th class="py-2 px-3 border-b border-border">Labor</th>
                    <th class="py-2 px-3 border-b border-border text-right">Precio</th>
                    <th class="py-2 px-3 border-b border-border text-right">Ratio</th>
                    <th class="py-2 px-3 border-b border-border text-right">Costo</th>
                    <th class="py-2 px-3 border-b border-border"></th>
                </tr>
            </thead>
            <tbody>
                @forelse($filas as $fila)
                    @if($fila['es_salida'])
                        {{-- ── FILA SALIDA (cabecera de grupo) ─────────── --}}
                        <tr
                            class="bg-blue-50 dark:bg-blue-900/30 font-semibold
                                                           text-blue-800 dark:text-blue-200 border-t-2 border-blue-300 dark:border-blue-700">
                            <td class="py-2 px-3 border-b border-blue-200 dark:border-blue-800 whitespace-nowrap">
                                <span class="inline-block w-2 h-2 rounded-full bg-blue-500 mr-1 align-middle"></span>
                                {{ \Carbon\Carbon::parse($fila['fecha'])->format('d/m/Y') }}
                            </td>
                            <td class="py-2 px-3 border-b border-blue-200 dark:border-blue-800">
                                {{ $fila['maquinaria_nombre'] }}
                                <span class="ml-2 text-xs font-normal text-blue-400">
                                    {{ $fila['n_distribuciones'] }} dist.
                                    · {{ number_format($fila['horas_total'], 1) }}h
                                </span>
                            </td>
                            <td class="py-2 px-3 border-b border-blue-200 dark:border-blue-800 text-right text-blue-400">—</td>
                            <td class="py-2 px-3 border-b border-blue-200 dark:border-blue-800 text-right text-blue-400">—</td>
                            <td class="py-2 px-3 border-b border-blue-200 dark:border-blue-800 text-right text-blue-400">—</td>
                            <td class="py-2 px-3 border-b border-blue-200 dark:border-blue-800 text-right text-blue-400">—</td>
                            <td class="py-2 px-3 border-b border-blue-200 dark:border-blue-800 text-right text-blue-400">—</td>
                            <td class="py-2 px-3 border-b border-blue-200 dark:border-blue-800 text-right font-mono">
                                {{ number_format($fila['ingreso_salida'], 2) }}
                            </td>
                            <td class="py-2 px-3 border-b border-blue-200 dark:border-blue-800 text-blue-400">—</td>
                            <td class="py-2 px-3 border-b border-blue-200 dark:border-blue-800 text-right font-mono">
                                S/ {{ number_format($fila['precio'], 4) }}
                            </td>
                            <td class="py-2 px-3 border-b border-blue-200 dark:border-blue-800 text-right text-blue-400">—</td>
                            <td class="py-2 px-3 border-b border-blue-200 dark:border-blue-800 text-right font-mono">
                                S/ {{ number_format($fila['costo'], 2) }}
                            </td>
                            <td class="py-2 px-3 border-b border-blue-200 dark:border-blue-800 text-right">
                                @can(\App\Constants\Permisos::INSUMO_DISTRIBUCION_GESTIONAR)
                                    <x-button @click="$wire.dispatch('abrirModalDistribucion',{salidaId:{{ $fila['salida_id'] }}})"
                                        size="xs">
                                        <i class="fa fa-sliders"></i> Gestionar
                                    </x-button>
                                @endcan

                            </td>
                        </tr>
                    @else
                        {{-- ── FILA DISTRIBUCIÓN (hija) ─────────────────── --}}
                        <tr class="hover:bg-muted/30 text-card-foreground">
                            <td class="py-1.5 px-3 border-b border-border pl-8 text-xs text-muted-foreground whitespace-nowrap">
                                <span class="text-muted-foreground mr-1">↳</span>
                                {{ \Carbon\Carbon::parse($fila['fecha'])->format('d/m/Y') }}
                            </td>
                            <td class="py-1.5 px-3 border-b border-border text-xs">
                                {{ $fila['campo_nombre'] ?? '—' }}
                            </td>
                            <td class="py-1.5 px-3 border-b border-border text-xs text-right font-mono">
                                {{ $fila['hora_inicio'] ?? '—' }}
                            </td>
                            <td class="py-1.5 px-3 border-b border-border text-xs text-right font-mono">
                                {{ $fila['hora_fin'] ?? '—' }}
                            </td>
                            <td class="py-1.5 px-3 border-b border-border text-xs text-right font-mono">
                                {{ $fila['n_horas'] !== null ? number_format($fila['n_horas'], 2) : '—' }}
                            </td>
                            <td class="py-1.5 px-3 border-b border-border text-xs text-right font-mono">
                                {{ $fila['cant_combustible'] !== null ? number_format($fila['cant_combustible'], 3) : '—' }}
                            </td>
                            <td class="py-1.5 px-3 border-b border-border text-xs text-right font-mono">
                                {{ $fila['costo_combustible'] !== null ? 'S/ ' . number_format($fila['costo_combustible'], 4) : '—' }}
                            </td>
                            <td class="py-1.5 px-3 border-b border-border text-xs text-right text-muted-foreground">—</td>
                            <td class="py-1.5 px-3 border-b border-border text-xs max-w-[180px] truncate">
                                {{ $fila['labor_diaria'] ?? '—' }}
                            </td>
                            <td class="py-1.5 px-3 border-b border-border text-xs text-right font-mono">
                                S/ {{ number_format($fila['precio'], 4) }}
                            </td>
                            <td class="py-1.5 px-3 border-b border-border text-xs text-right font-mono">
                                {{ $fila['ratio'] !== null ? number_format($fila['ratio'] * 100, 2) . '%' : '—' }}
                            </td>
                            <td class="py-1.5 px-3 border-b border-border text-xs text-right font-mono">
                                S/ {{ number_format($fila['costo'], 4) }}
                            </td>
                            <td class="py-1.5 px-3 border-b border-border">
                                @can(\App\Constants\Permisos::INSUMO_DISTRIBUCION_GESTIONAR)
                                    <x-button wire:click="eliminarDistribucion({{ $fila['id'] }})" size="xs" variant="danger">
                                        <i class="fa fa-remove"></i>
                                    </x-button>
                                @endcan
                            </td>
                        </tr>
                    @endif
                @empty
                    <tr>
                        <td colspan="13" class="py-10 text-center text-sm text-muted-foreground">
                            No hay salidas de combustible para el período seleccionado.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </x-card>

    <x-loading wire:loading />
</div>

@script
<script>
    Alpine.data('distribucionCombustible', () => ({
        init() {

        }
    }));
</script>
@endscript