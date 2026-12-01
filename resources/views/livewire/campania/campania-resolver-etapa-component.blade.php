{{-- Panel para resolver una labor que no corresponde a la etapa del campo, antes de guardar las horas (DESIGN.md) --}}
@php
    use App\Services\Campania\Sector\CampaniaSectorReglas as R;
    $f = fn($d) => $d ? formatear_fecha($d) : '—';
    $input = 'h-9 rounded-[10px] border border-mist bg-paper px-3 text-sm text-ink focus:border-carmin focus:outline-none focus:ring-[3px] focus:ring-carmin/25';
    $btn2 = 'inline-flex h-9 items-center gap-1.5 rounded-[10px] border border-mist bg-paper px-3 text-sm font-medium text-ink hover:bg-fog focus:outline-none focus:ring-[3px] focus:ring-carmin/25';
    $btnPrincipal = 'inline-flex h-9 items-center gap-1.5 rounded-[10px] bg-carmin px-4 text-sm font-semibold text-white hover:bg-carmin-hover focus:outline-none focus:ring-[3px] focus:ring-carmin/25 disabled:cursor-not-allowed disabled:opacity-50';
    $chip = 'inline-flex items-center gap-1 rounded-[6px] px-1.5 py-0.5 text-[11px] font-medium text-white';
    $tarjeta = 'flex cursor-pointer gap-2 rounded-[10px] border border-mist px-3 py-2 hover:bg-fog has-[:checked]:border-carmin has-[:checked]:bg-carmin/5';
    $aviso = 'rounded-[10px] bg-amber-50 px-3 py-2 text-sm text-amber-700 dark:bg-amber-400/10 dark:text-amber-400';
@endphp
<div>
    <x-dialog-modal wire:model="mostrar" maxWidth="full">
        <x-slot name="title">
            La labor no corresponde a la etapa del campo
            @if ($c)
                <span class="text-base font-normal text-graphite">· campo {{ $c->campo }} · {{ $c->nombre_campania }}
                    @if ($total > 1) ({{ $total - count($conflictos) + 1 }} de {{ $total }}) @endif
                </span>
            @endif
        </x-slot>
        <x-slot name="content">
            @if ($c)
                @php
                    $familia = $conflicto['familia'];
                    $nombreFamilia = R::FAMILIAS[$familia];
                    $opcion = $respuesta['opcion'] ?? '';
                    $elegida = collect($datos['siembras'])->firstWhere('id', (int) ($respuesta['sector_id'] ?? 0));
                    $otras = collect($conflicto['del_dia'])->except($familia);
                @endphp
                <div class="space-y-4 text-sm">
                    <div class="{{ $aviso }}" role="alert">
                        <p class="font-medium">
                            <i class="fa fa-triangle-exclamation"></i>
                            Las horas aún no se guardan: el {{ $f($conflicto['fecha']) }} registras {{ implode(', ', $conflicto['labores']) }},
                            que es de {{ $nombreFamilia }}, y el mapa tiene:
                        </p>
                        <ul class="mt-1 list-disc pl-6">
                            @foreach ($datos['siembras'] as $s)
                                <li>
                                    {{ $s['nombre'] }} (hileras {{ $s['hileras'] }}{{ $s['fecha_siembra'] ? ', sembrada el ' . $f($s['fecha_siembra']) : '' }}):
                                    <strong>{{ mb_strtolower(R::nombre($s['actual'])) }}</strong>@if ($s['faltantes']). Se saltaría: {{ implode(', ', array_map(fn($x) => R::FAMILIAS[$x['etapa']], $s['faltantes'])) }}@endif
                                </li>
                            @endforeach
                        </ul>
                        @if ($conflicto['mismo_dia'])
                            <p class="mt-1">Ese día también se registra {{ $otras->map(fn($l, $k) => "{$l} (" . R::FAMILIAS[$k] . ')')->implode('; ') }}: una misma siembra no puede estar en dos etapas el mismo día.</p>
                        @endif
                    </div>

                    {{-- Cómo está la campaña --}}
                    <div>
                        <p class="mb-2 font-semibold text-ink">Así está la campaña el {{ $f($conflicto['fecha']) }}</p>
                        <div class="grid grid-cols-1 gap-4 lg:grid-cols-[minmax(0,22rem)_minmax(0,1fr)]">
                            @include('livewire.campania.partials.mapa-hileras', ['campania' => $c, 'altoMapa' => 140])
                            <div>@include('livewire.campania.partials.mapa-lineas', ['etapas' => R::ETAPAS])</div>
                        </div>
                    </div>

                    {{-- Qué está pasando --}}
                    <fieldset class="space-y-2">
                        <legend class="mb-2 font-semibold text-ink">¿Qué está pasando en el campo?</legend>
                        @if ($datos['previas'])
                            <p class="rounded-[10px] bg-fog px-3 py-2 text-graphite">
                                Ya hay {{ $nombreFamilia }} registrada en esta campaña: {{ $datos['previas']['dias'] }} día(s),
                                del {{ $f($datos['previas']['desde']) }} al {{ $f($datos['previas']['hasta']) }}.
                                ¿La labor de hoy es de hileras sembradas en otra fecha?
                            </p>
                        @endif
                        <div class="grid gap-2 lg:grid-cols-2">
                            @if (!$conflicto['mismo_dia'])
                                <label class="{{ $tarjeta }}">
                                    <input type="radio" value="pasa" wire:model.live="respuesta.opcion" class="mt-0.5 text-carmin focus:ring-carmin/25">
                                    <span>
                                        <span class="block font-medium text-ink">Desde el {{ $f($conflicto['fecha']) }} empieza {{ $nombreFamilia }}</span>
                                        <span class="block text-xs text-pewter">Toda la siembra pasa a esa etapa. Puedes completar las etapas que faltan.</span>
                                    </span>
                                </label>
                            @endif
                            @if ($familia !== 'preparacion')
                                <label class="{{ $tarjeta }}">
                                    <input type="radio" value="parte" wire:model.live="respuesta.opcion" class="mt-0.5 text-carmin focus:ring-carmin/25">
                                    <span>
                                        <span class="block font-medium text-ink">Son hileras sembradas en otra fecha</span>
                                        <span class="block text-xs text-pewter">Solo esas hileras están en {{ $nombreFamilia }}; las demás siguen como están.</span>
                                    </span>
                                </label>
                            @endif
                        </div>
                    </fieldset>

                    @if ($opcion)
                        <div class="space-y-3 rounded-[10px] border border-mist p-3">
                            <div class="flex flex-wrap items-end gap-3">
                                @if (count($datos['siembras']) > 1)
                                    <label class="block"><span class="mb-1 block text-xs font-medium text-graphite">{{ $opcion === 'parte' ? 'Las hileras están dentro de' : 'Siembra que pasa de etapa' }} *</span>
                                        <select wire:model.live="respuesta.sector_id" class="{{ $input }} w-64">
                                            <option value="">Elige la siembra…</option>
                                            @foreach ($datos['siembras'] as $s)
                                                <option value="{{ $s['id'] }}">{{ $s['nombre'] }} · hileras {{ $s['hileras'] }}</option>
                                            @endforeach
                                        </select></label>
                                @endif
                                @if ($opcion === 'parte')
                                    <label class="block"><span class="mb-1 block text-xs font-medium text-graphite">¿Cuántas hileras son?{{ $elegida ? " (de {$elegida['n']})" : '' }} *</span>
                                        <input type="number" min="1" max="{{ max(1, ($elegida['n'] ?? 2) - 1) }}" wire:model.live.debounce.400ms="respuesta.hileras" class="{{ $input }} w-32" /></label>
                                    <label class="block"><span class="mb-1 block text-xs font-medium text-graphite">¿Cuáles?</span>
                                        <select wire:model.live="respuesta.extremo" class="{{ $input }} w-36">
                                            <option value="ultimas">Las últimas</option>
                                            <option value="primeras">Las primeras</option>
                                        </select></label>
                                    <label class="block"><span class="mb-1 block text-xs font-medium text-graphite">Fecha de siembra de esas hileras *</span>
                                        <input type="date" wire:model.live="respuesta.siembra_parte" max="{{ $conflicto['fecha'] }}" class="{{ $input }}" /></label>
                                    <label class="block"><span class="mb-1 block text-xs font-medium text-graphite">Fecha de siembra de las demás *</span>
                                        <input type="date" wire:model.live="respuesta.siembra_resto" max="{{ $conflicto['fecha'] }}" class="{{ $input }}" /></label>
                                @endif
                            </div>

                            @php
                                $faltantes = $opcion === 'parte'
                                    ? array_map(fn($e) => ['etapa' => $e, 'sugerida' => null], R::familiasFaltantes('siembra', $familia))
                                    : ($elegida['faltantes'] ?? []);
                            @endphp
                            @if ($faltantes)
                                <div class="rounded-[10px] bg-fog p-3">
                                    <p class="text-xs text-graphite">
                                        Antes de {{ $nombreFamilia }} faltan etapas. Indica desde cuándo empezó cada una; si la dejas vacía,
                                        quedará sin registrar.
                                        @if ($datos['minima'] < \Illuminate\Support\Carbon::parse($c->fecha_inicio)->toDateString())
                                            Puede ser antes del {{ $f($c->fecha_inicio) }}, porque es la primera campaña del campo en el sistema.
                                        @endif
                                    </p>
                                    <div class="mt-2 flex flex-wrap items-end gap-3">
                                        @foreach ($faltantes as $x)
                                            <label class="block" wire:key="falta-{{ $opcion }}-{{ $x['etapa'] }}">
                                                <span class="mb-1 flex items-center gap-1 text-xs font-medium text-graphite">
                                                    <span class="h-2.5 w-2.5 rounded-full" style="background: {{ R::color($x['etapa']) }}"></span>
                                                    {{ ucfirst(R::FAMILIAS[$x['etapa']]) }} desde
                                                </span>
                                                <input type="date" wire:model.live="respuesta.fechas.{{ $x['etapa'] }}" min="{{ $datos['minima'] }}" max="{{ $conflicto['fecha'] }}" class="{{ $input }}" />
                                                @if ($x['sugerida'])
                                                    <span class="mt-0.5 block text-[11px] text-pewter">Primera fecha registrada: {{ $f($x['sugerida']) }}</span>
                                                @endif
                                            </label>
                                        @endforeach
                                    </div>
                                </div>
                            @endif
                            @if ($opcion === 'pasa' && ($elegida['regresa'] ?? false))
                                <p class="{{ $aviso }}">
                                    <i class="fa fa-triangle-exclamation"></i>
                                    La siembra regresaría de {{ mb_strtolower(R::nombre($elegida['actual'])) }} a {{ $nombreFamilia }}.
                                    Si ya terminó su cosecha, quizá falta cerrar esta campaña y abrir la siguiente.
                                </p>
                            @endif

                            @if ($falta)
                                <p class="text-sm text-graphite"><i class="fa fa-circle-info"></i> {{ $falta }}</p>
                            @elseif ($propuesta)
                                <div>
                                    <p class="mb-2 font-semibold text-ink">Así quedará el {{ $f($conflicto['fecha']) }}</p>
                                    <div class="grid grid-cols-1 gap-4 lg:grid-cols-[minmax(0,22rem)_minmax(0,1fr)]">
                                        @include('livewire.campania.partials.mapa-hileras', ['campania' => $c, 'sectores' => $propuesta, 'dibujo' => $dibujoPropuesta, 'altoMapa' => 140])
                                        <div>@include('livewire.campania.partials.mapa-lineas', ['sectores' => $propuesta, 'dibujo' => $dibujoPropuesta, 'etapas' => R::ETAPAS])</div>
                                    </div>
                                </div>
                            @endif

                            @if ($siembraExistenteMensaje)
                                <div class="{{ $aviso }}" role="alert">
                                    <p class="font-medium"><i class="fa fa-triangle-exclamation"></i> {{ $siembraExistenteMensaje }}</p>
                                    <p class="mt-1 text-xs">Si confirmas, pasa a ser una siembra parcial de esta campaña y los registros repetidos se unen en uno.</p>
                                    <div class="mt-2 flex flex-wrap gap-2">
                                        <button type="button" class="{{ $btn2 }}" wire:click="aplicar(true)" wire:loading.attr="disabled"><i class="fa fa-check"></i> Sí, es esta siembra</button>
                                        <button type="button" class="{{ $btn2 }}" wire:click="noEsSiembraExistente">No, corregir la fecha</button>
                                    </div>
                                </div>
                            @endif
                        </div>
                    @endif
                </div>
            @endif
        </x-slot>
        <x-slot name="footer">
            <div class="flex w-full flex-wrap items-center justify-between gap-2">
                <div>
                    @if ($c && $puedeEditarMapa)
                        <button type="button" class="{{ $btn2 }}" wire:click="abrirMapa"><i class="fa fa-pen"></i> Corregir en el mapa completo</button>
                    @endif
                </div>
                <div class="flex flex-wrap gap-2">
                    <button type="button" class="{{ $btn2 }}" wire:click="cerrar">El código está mal: volver a la tabla</button>
                    <button type="button" class="{{ $btnPrincipal }}" wire:click="aplicar" wire:loading.attr="disabled"
                        @disabled(!$c || !$propuesta || $siembraExistenteMensaje)>
                        <i class="fa fa-check"></i> {{ count($conflictos) > 1 ? 'Corregir y ver el siguiente' : 'Corregir y guardar las horas' }}
                    </button>
                </div>
            </div>
        </x-slot>
    </x-dialog-modal>
</div>
