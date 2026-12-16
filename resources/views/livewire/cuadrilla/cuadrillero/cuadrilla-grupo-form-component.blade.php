<div>

    <x-dialog-modal wire:model.live="mostrarFormularioGrupoCuadrilla">
        <x-slot name="title">
            <x-h3>
                Registrar Grupo de Cuadrilla
            </x-h3>
        </x-slot>

        <x-slot name="content">
            <form class="grid grid-cols-1 md:grid-cols-2 gap-4" x-data="form_cuadrilla_grupo" id="form_cuadrilla_grupo"
                wire:submit="registrar">
                <!-- Nombre -->
                <x-input id="nombre" type="text" class="w-full uppercase" label="Nombre del Grupo (*)" wire:model="nombre"
                    error="nombre" />

                <div>
                    <div class="flex items-end gap-2">
                        <div class="flex-1">
                            <x-input id="codigo" type="text" class="w-full uppercase" label="Código del Grupo (*)" wire:model="codigo"
                                error="codigo" />
                        </div>
                        <x-button type="button" variant="secondary" wire:click="sugerirCodigo" title="CM, CQ o CS según la modalidad + la última palabra del nombre">
                            <i class="fa fa-magic"></i> Sugerir
                        </x-button>
                    </div>
                    <p class="text-xs text-muted-foreground mt-1">Mensual CM…, quincenal CQ…, semanal CS… + la última palabra del nombre.</p>
                </div>

                <x-input id="costo_dia_sugerido" type="number" label="Costo Día Sugerido (*)" step="0.01"
                    class="w-full" error="costo_dia_sugerido" wire:model.live.debounce.500ms="costo_dia_sugerido" />

                <div>
                    <x-input id="costo_dia_maximo" type="number" label="Costo máximo por día (opcional)" step="0.01"
                        class="w-full" error="costo_dia_maximo" wire:model="costo_dia_maximo" placeholder="Vacío = hasta 3 veces el jornal" />
                    <p class="text-xs text-muted-foreground mt-1">Tope del costo personalizado de un día. Úsalo en grupos que cobran por producción (ej. cargadores, por camión). Vacío: se frena lo que pase de 3 veces el jornal del grupo.</p>
                </div>

                <!-- Color -->
                <div>
                    <x-label for="color" value="Color del Grupo" />
                    <div class="flex justify-center">
                        <div x-on:keydown.escape.prevent.stop="close($refs.button)"
                            x-on:focusin.window="! $refs.panel.contains($event.target) && close()"
                            x-id="['dropdown-button']" class="relative w-full">
                            <!-- Botón -->
                            <button x-ref="button" x-on:click="toggle()" :aria-expanded="open"
                                :aria-controls="$id('dropdown-button')" type="button"
                                class="relative flex items-center whitespace-nowrap justify-center gap-2 py-2 rounded-lg shadow-sm bg-primary dark:bg-primaryDark border border-primary dark:border-meta-4 px-4 w-full">
                                <div class="flex items-center gap-2">
                                    <!-- Cuadro de color seleccionado -->
                                    <div class="w-5 h-5 rounded border border-white"
                                        :style="`background-color: ${selected.hex}`"></div>
                                    <span x-text="selected.nombre || 'Seleccionar color'"></span>
                                </div>
                                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16" fill="currentColor"
                                    class="size-4">
                                    <path fill-rule="evenodd"
                                        d="M4.22 6.22a.75.75 0 0 1 1.06 0L8 8.94l2.72-2.72a.75.75 0 1 1 1.06 1.06l-3.25 3.25a.75.75 0 0 1-1.06 0L4.22 7.28a.75.75 0 0 1 0-1.06Z"
                                        clip-rule="evenodd" />
                                </svg>
                            </button>

                            <!-- Panel -->
                            <div x-ref="panel" x-show="open" x-transition.origin.top.left
                                x-on:click.outside="close($refs.button)" :id="$id('dropdown-button')" x-cloak
                                class="absolute left-0 min-w-48 rounded-lg shadow-sm mt-2 z-10 origin-top-left bg-white p-1.5 outline-none border border-gray-200 dark:bg-primaryDark">
                                <template x-for="color in colores" :key="color.hex">
                                    <button type="button"
                                        class="w-full flex items-center px-2 py-2 gap-2 rounded hover:bg-gray-50"
                                        @click="selectColor(color)">
                                        <div :style="'background-color:' + color.hex" class="w-5 h-5 rounded border">
                                        </div>
                                        <span x-text="color.nombre"></span>
                                    </button>
                                </template>
                            </div>
                        </div>
                    </div>

                </div>
                <x-select id="modalidad_pago" wire:model="modalidad_pago" fullWidth="true" label="Modalidad de Pago"
                    error="modalidad_pago" class="w-full">
                    <option value="semanal">Semanal</option>
                    <option value="quincenal">Quincenal</option>
                    <option value="mensual">Mensual</option>
                </x-select>
            </form>

            {{-- El costo del panel solo se copia al agregar el grupo a una semana: aquí se aplica a los días ya registrados --}}
            @php $resumen = $this->resumenAplicar(); @endphp
            @if ($resumen && ($resumen['cambian'] || $resumen['sin_costo_antes']))
                <div class="mt-4 space-y-2 rounded-[10px] border border-mist bg-fog px-3 py-3 text-[13px] text-graphite">
                    <label class="flex items-start gap-2 text-ink">
                        <input type="checkbox" wire:model.live="aplicarADias" class="mt-0.5 rounded border-mist text-carmin focus:ring-carmin/25">
                        <span>
                            Aplicar <b>S/ {{ number_format((float) $costo_dia_sugerido, 2) }}</b> también a los días ya registrados del grupo
                        </span>
                    </label>
                    <div class="flex flex-wrap items-center gap-2 pl-6">
                        <span>Desde</span>
                        <input type="date" wire:model.live="aplicarDesde"
                            class="rounded-[6px] border-mist bg-transparent py-1 text-[13px] focus:border-carmin focus:ring-carmin/25">
                        @if ($resumen['cambian'])
                            <span class="tabular-nums">
                                cambian <b>{{ $resumen['cambian'] }}</b> día(s)
                                ({{ \Carbon\Carbon::parse($resumen['desde'])->format('d/m/Y') }} al {{ \Carbon\Carbon::parse($resumen['hasta'])->format('d/m/Y') }}{{ $resumen['sin_costo'] ? ', ' . $resumen['sin_costo'] . ' sin costo' : '' }})
                            </span>
                        @else
                            <span>desde esa fecha ya está todo con este costo</span>
                        @endif
                    </div>
                    <p class="pl-6 text-xs text-pewter">
                        No cambia los días con algún pago ni lo personalizado por cuadrillero.
                        @if ($resumen['pagados']) Se saltan {{ $resumen['pagados'] }} día(s) con pagos. @endif
                    </p>
                    @if ($resumen['sin_costo_antes'])
                        <p class="pl-6 text-amber-700 dark:text-amber-400">
                            <i class="fa fa-triangle-exclamation"></i>
                            Antes de esa fecha hay {{ $resumen['sin_costo_antes'] }} día(s) con cuadrilleros y sin costo del grupo
                            (desde el {{ \Carbon\Carbon::parse($resumen['primer_sin_costo'])->format('d/m/Y') }}).
                            <button type="button" class="underline underline-offset-2" wire:click="$set('aplicarDesde', '{{ $resumen['primer_sin_costo'] }}')">Incluirlos</button>
                        </p>
                    @endif
                </div>
            @endif
        </x-slot>

        <x-slot name="footer">
            <div class="flex items-center gap-2">
                <x-button variant="secondary" wire:click="$set('mostrarFormularioGrupoCuadrilla', false)"
                    wire:loading.attr="disabled">
                    Cerrar
                </x-button>
                <x-button type="submit" form="form_cuadrilla_grupo" wire:loading.attr="disabled">
                    <i class="fa fa-save"></i>
                    @if (!$grupoId)
                        Registrar
                    @else
                        Actualizar
                    @endif
                </x-button>
            </div>
        </x-slot>
    </x-dialog-modal>

    <x-loading wire:loading />
</div>
@script
<script>
    Alpine.data('form_cuadrilla_grupo', () => ({
        open: false,
        colorSeleccionado: @entangle('color'),
        mostrarFormularioGrupoCuadrilla: @entangle('mostrarFormularioGrupoCuadrilla'),
        selected: {
            hex: '',
            nombre: ''
        },
        colores: [
            { hex: '#FF6467', nombre: 'Rojo Coral' },
            { hex: '#FF8904', nombre: 'Naranja Intenso' },
            { hex: '#FFB900', nombre: 'Amarillo Mostaza' },
            { hex: '#9AE600', nombre: 'Verde Lima' },
            { hex: '#05DF72', nombre: 'Verde Esmeralda' },
            { hex: '#51A2FF', nombre: 'Azul Claro' },
            { hex: '#7C86FF', nombre: 'Azul Lavanda' },
            { hex: '#A684FF', nombre: 'Violeta Suave' },
            { hex: '#ED6BFF', nombre: 'Fucsia' },
            { hex: '#FF637E', nombre: 'Rosa Brillante' },
            { hex: '#90A1B9', nombre: 'Gris Azulado' },
            { hex: '#A6A09B', nombre: 'Gris Cálido' }
        ],
        init() {
            this.$watch('mostrarFormularioGrupoCuadrilla', () => this.resetearColor());
        },
        resetearColor() {
            this.selected = {
                hex: '',
                nombre: ''
            }
        },
        toggle() {
            this.open = !this.open
        },
        close(focusAfter) {
            this.open = false
            focusAfter && focusAfter.focus()
        },
        selectColor(color) {
            this.colorSeleccionado = color.hex;
            this.selected = color;
            this.close();
        }
    }));
</script>
@endscript