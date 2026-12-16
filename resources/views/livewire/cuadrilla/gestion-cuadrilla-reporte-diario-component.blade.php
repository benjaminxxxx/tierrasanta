<div x-data="actividades_diarias_cuadrilleros">

    <x-flex class="w-full justify-between">
        <x-flex class="my-3">
            <a href="{{ route('cuadrilla.panel') }}" class="font-bold text-lg">
                Gestión de cuadrilleros
            </a>
            <span>/</span>
            <x-h3>
                Registro Diario Cuadrilla
            </x-h3>
        </x-flex>
        <x-flex>
            <x-selector-dia wire:model.live="fecha" label="Seleccionar Fecha" class="w-auto" />
            <x-button variant="success" wire:click="descargarReporteDiario" wire:loading.attr="disabled" wire:target="descargarReporteDiario"
                title="Descarga el Excel del reporte diario (planilla, cuadrilla y riego) de la fecha seleccionada">
                <i class="fa fa-file-excel"></i> Enviar reporte diario
            </x-button>
        </x-flex>
    </x-flex>

    <x-flex class="justify-center mb-4">
        @if ($tramos && $tramos->count() > 0)
            <x-select wire:model.live="tramoSeleccionadoId" class="w-full text-center lg:w-auto">
                @foreach ($tramos as $tramo)
                    <option value="{{ $tramo->id }}">Tramo: {{ $tramo->fecha_inicio }} - {{ $tramo->fecha_fin }}
                    </option>
                @endforeach
            </x-select>
        @endif
    </x-flex>
    @if ($tramos && $tramos->count() == 0)
        <x-steps-info title="No se ha registrado ningún tramo en esta fecha" class="mb-4">

            <p>Antes de registrar actividades, asegúrate de completar los tramos correspondientes.</p>

            <ul class="list-disc list-inside mt-2 space-y-1">
                <li>
                    Ir al módulo de registro semanal:
                    <a href="{{ route('cuadrilla.reporte_semanal') }}" target="_blank"
                        class="text-blue-700 dark:text-blue-300 underline">
                        abrir aquí
                    </a>.
                </li>

                <li>Crear un nuevo tramo con el rango de fechas correspondiente.</li>
                <li>Registrar grupos, cuadrilleros y sus horas trabajadas.</li>
                <li>Guardar la información y regresar a esta pantalla.</li>
            </ul>

        </x-steps-info>
    @endif
    <x-card>
        <div wire:ignore>
            @can(\App\Constants\Permisos::CUADRILLA_DIARIO_GESTIONAR)
            <x-flex class="justify-between mb-4">
                <x-h3>Detalle de trabajadores</x-h3>
                <x-flex class="lg:justify-end gap-3 space-y-2 md:space-y-0">
                    <x-button @click="agregarGrupo">
                        <i class="fa fa-plus"></i>
                    </x-button>
                    <x-button @click="quitarGrupo" variant="danger">
                        <i class="fa fa-minus"></i>
                    </x-button>
                </x-flex>
            </x-flex>
            @endcan

            {{-- Buscador: oculta las filas que no coinciden (siguen en la tabla, "Actualizar" guarda todo) --}}
            <div class="mb-3 flex flex-wrap items-end gap-3">
                <div class="w-56">
                    <x-label value="Buscar por nombre" />
                    <x-input x-model="filtro.nombre" @input.debounce.200ms="aplicarFiltro()" placeholder="Nombre o DNI" />
                </div>
                <div class="w-40">
                    <x-label value="Campo" />
                    <x-input x-model="filtro.campo" @input.debounce.200ms="aplicarFiltro()" placeholder="Ej. 9, B6" />
                </div>
                <div class="w-56">
                    <x-label value="Labor" />
                    <x-input x-model="filtro.labor" @input.debounce.200ms="aplicarFiltro()" placeholder="Código o nombre" />
                </div>
                <template x-if="filtroActivo()">
                    <div class="flex items-center gap-3 pb-2 text-xs text-graphite">
                        <span x-text="`Mostrando ${visibles} de ${totalFilas}`"></span>
                        <button type="button" class="underline-offset-4 hover:underline" @click="limpiarFiltro()">Limpiar</button>
                    </div>
                </template>
            </div>

            <div x-ref="tableReporteContainer"></div>

        </div>
        @can(\App\Constants\Permisos::CUADRILLA_DIARIO_GESTIONAR)
            <x-inferior-derecha>
                <x-button @click="guardarReporteActividadDiaria">
                    <i class="fa fa-sync"></i> Actualizar manualmente
                </x-button>
            </x-inferior-derecha>
        @endcan

    </x-card>

    <livewire:cuadrilla.gestion-cuadrilla-reporte-diario-form-component />

    {{-- Labor que no corresponde a la etapa del campo: se corrige el mapa aquí y se guardan las horas --}}
    <livewire:campania.campania-resolver-etapa-component />
    <livewire:campania.campania-mapa-etapas-component />

    {{-- ¿Trabajo extra, otro día u otra persona? Trabajadores de planilla que hoy también figuran en cuadrilla --}}
    <x-dialog-modal wire:model.live="mostrarPreguntaPlanilla" maxWidth="3xl">
        <x-slot name="title">¿También trabajó en planilla?</x-slot>
        <x-slot name="content">
            <div class="font-['Inter',ui-sans-serif,system-ui,sans-serif]">
                <p class="text-sm text-graphite">
                    Estos cuadrilleros parecen ser trabajadores de planilla que el
                    {{ \Illuminate\Support\Carbon::parse($fecha)->format('d/m/Y') }} también figuran en planilla. Indica qué pasó:
                    es solo informativo y evita que salga en Tareas pendientes. No cambia pagos ni costos.
                </p>
                <div class="mt-4 divide-y divide-hairline rounded-[10px] border border-mist">
                    @foreach ($preguntasPlanilla as $i => $p)
                        <div class="px-3 py-3" wire:key="pp-{{ $p['cuadrillero_id'] }}">
                            <p class="text-sm font-medium text-ink">{{ $p['cuadrillero'] }} <span class="font-normal text-pewter">(cuadrilla) = {{ $p['empleado'] }} (planilla)</span></p>
                            <p class="text-xs text-pewter">Planilla: {{ $p['planilla'] }} · Cuadrilla: {{ $p['cuadrilla'] }}</p>
                            <div class="mt-2 grid gap-2 sm:grid-cols-3">
                                @foreach (\App\Services\Cuadrilla\Persona\CuadrillaPersonaReglas::MOTIVOS as $valor => $titulo)
                                    <label class="flex cursor-pointer gap-2 rounded-[10px] border border-mist px-2.5 py-2 hover:bg-fog has-[:checked]:border-carmin has-[:checked]:bg-carmin/5">
                                        <input type="radio" value="{{ $valor }}" wire:model.live="preguntasPlanilla.{{ $i }}.motivo" class="mt-0.5 text-carmin focus:ring-carmin/25">
                                        <span>
                                            <span class="block text-sm font-medium text-ink">{{ $titulo }}</span>
                                            <span class="block text-xs text-pewter">{{ \App\Services\Cuadrilla\Persona\CuadrillaPersonaReglas::AYUDA[$valor] }}</span>
                                        </span>
                                    </label>
                                @endforeach
                            </div>
                            @if (($p['motivo'] ?? '') === 'otro_dia')
                                <label class="mt-2 flex items-center gap-2 text-sm text-graphite">
                                    Fecha en que realmente trabajó
                                    <x-input type="date" wire:model="preguntasPlanilla.{{ $i }}.fecha_real" class="!h-9 !w-auto" />
                                </label>
                            @endif
                        </div>
                    @endforeach
                </div>
            </div>
        </x-slot>
        <x-slot name="footer">
            <x-button variant="secondary" wire:click="$set('mostrarPreguntaPlanilla', false)">Decidir después</x-button>
            <x-button wire:click="confirmarPreguntaPlanilla" wire:loading.attr="disabled" wire:target="confirmarPreguntaPlanilla">
                <i class="fa fa-check"></i> Guardar
            </x-button>
        </x-slot>
    </x-dialog-modal>

    <x-loading wire:loading />
</div>
@script
<script>
    Alpine.data('actividades_diarias_cuadrilleros', () => ({
        listeners: [],
        ingresos: [],
        seleccionados: [],
        totalVenta: '0.00',
        fechaVenta: null,
        selectedRows: [],
        trabajadores: @json($trabajadores),
        totalColumnas: @json($totalColumnas),
        labores: @json($labores),
        laboresNombres: @json($laboresNombres),
        filtro: { nombre: '', campo: '', labor: '' },
        visibles: 0,
        totalFilas: 0,
        campos: @json($campos),
        hasUnsavedChanges: false,
        hot: null,
        hotFuente: null,
        isDark: JSON.parse(localStorage.getItem('darkMode')),
        init() {
            if (!this.horarios || this.horarios.length === 0) {
                this.horarios = [{
                    inicio: '',
                    fin: '',
                    horas: 0
                }];
            }
            this.$nextTick(() => {
                this.initTable();
            });
            Livewire.on('actualizarTablaCuadrilleros', (data) => {

                this.trabajadores = data[0];
                this.totalColumnas = data[1];
                this.hasUnsavedChanges = false;
                this.$nextTick(() => {
                    this.initTable();
                });
            });
            // Se corrigió el mapa de etapas: se vuelve a guardar lo que está en la tabla
            this._quitarEtapas = Livewire.on('etapasResueltas', ({ origen }) => {
                if (origen === 'guardarReporteActividadesConfirmado') this.guardarReporteActividadDiaria();
            });
            $watch('darkMode', value => {

                this.isDark = value;
                const columns = this.generarColumnasDinamicas();
                this.hot.updateSettings({
                    themeName: value ? 'ht-theme-main-dark' : 'ht-theme-main',
                    columns: columns
                });
                this.ajustarAncho();

            });
        },
        initTable() {

            if (this.hot != null) {
                this.hot.destroy();
                this.hot = null;
            }

            const tareas = this.tareas;

            const container = this.$refs.tableReporteContainer;
            const hot = new Handsontable(container, {
                data: this.trabajadores,
                colHeaders: true,
                themeName: this.isDark ? 'ht-theme-main-dark' : 'ht-theme-main',
                rowHeaders: true,
                columns: this.generarColumnasDinamicas(),
                // Alto de la pantalla con su propio scroll: la barra horizontal queda a la vista (antes había que bajar
                // hasta el final para mover a la derecha) y GRUPO / Trabajador quedan fijos al ir hasta TOTAL y DEBE.
                width: '100%',
                height: this.alturaTabla(),
                fixedColumnsLeft: 2,
                renderAllColumns: true,
                manualColumnResize: false,
                manualRowResize: true,
                autoColumnSize: true,
                // Buscador: las filas que no coinciden se ocultan (no se borran)
                hiddenRows: { rows: [], indicators: false },
                afterChange: (changes, source) => {
                    if (source === 'edit' ||
                        source === 'CopyPaste.paste' ||
                        source === 'Autofill.fill') {
                        // TOTAL y DEBE se calculan en sus renderers desde las horas de la fila
                        this.hasUnsavedChanges = true;
                    }
                },
                licenseKey: 'non-commercial-and-evaluation',
            });

            this.hot = hot;
            this.hot.render();
            this.aplicarFiltro();
            this.ajustarAncho();
            if (!this._alRedimensionar) {
                this._alRedimensionar = () => this.ajustarAncho();
                window.addEventListener('resize', this._alRedimensionar);
            }

            window.addEventListener('beforeunload', (event) => {
                if (this.hasUnsavedChanges) {
                    const confirmationMessage =
                        'Tienes cambios no guardados. ¿Estás seguro de que deseas salir?';
                    event.returnValue = confirmationMessage; // Mostrar el mensaje de advertencia
                    return confirmationMessage;
                }
            });
        },
        /** Alto de la tabla: el de la pantalla (mínimo 320 px), para que sus barras de scroll queden a la vista. */
        alturaTabla() {
            return Math.max(320, window.innerHeight - 170);
        },
        /** Reajusta la tabla al cambiar columnas o el tamaño de la ventana (ancho de la tarjeta, alto de la pantalla). */
        ajustarAncho() {
            requestAnimationFrame(() => {
                if (!this.hot) return;
                this.hot.updateSettings({ height: this.alturaTabla() });
            });
        },
        filtroActivo() {
            return Object.values(this.filtro).some(v => (v || '').trim() !== '');
        },
        limpiarFiltro() {
            this.filtro = { nombre: '', campo: '', labor: '' };
            this.aplicarFiltro();
        },
        /** Oculta las filas que no coinciden con nombre (o DNI), campo y labor (código o nombre) en algún tramo. */
        aplicarFiltro() {
            if (!this.hot) return;
            const norm = v => String(v ?? '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').trim();
            const nombre = norm(this.filtro.nombre), campo = norm(this.filtro.campo), labor = norm(this.filtro.labor);
            const plugin = this.hot.getPlugin('hiddenRows');
            const ocultar = [], mostrar = [];
            const total = this.hot.countSourceRows();
            for (let r = 0; r < total; r++) {
                const fila = this.hot.getSourceDataAtRow(r) || {};
                let ok = !nombre || norm(fila.cuadrillero_nombres).includes(nombre) || norm(fila.cuadrillero_dni).includes(nombre);
                if (ok && (campo || labor)) {
                    ok = false;
                    for (let i = 1; i <= this.totalColumnas; i++) {
                        const c = norm(fila[`campo_${i}`]);
                        const codigo = fila[`labor_${i}`];
                        const l = norm(codigo) + ' ' + norm(this.laboresNombres[codigo]);
                        if ((!campo || c === campo || c.includes(campo)) && (!labor || (codigo !== null && codigo !== '' && l.includes(labor)))) {
                            ok = true;
                            break;
                        }
                    }
                }
                (ok ? mostrar : ocultar).push(r);
            }
            plugin.showRows(mostrar);
            plugin.hideRows(ocultar);
            this.hot.render();
            this.totalFilas = total;
            this.visibles = mostrar.length;
        },
        agregarGrupo() {
            this.totalColumnas++;
            const columns = this.generarColumnasDinamicas();
            this.hot.updateSettings({
                columns: columns
            });
            this.ajustarAncho();
        },
        quitarGrupo() {
            this.totalColumnas--;
            const columns = this.generarColumnasDinamicas();
            this.hot.updateSettings({
                columns: columns
            });
            this.ajustarAncho();
        },
        /**
         * Minutos del detalle de una fila (suma de cada hora_inicio_N → hora_fin_N válida).
         * Por nombre de propiedad, no por posición de columna: así se pueden agregar columnas.
         */
        minutosDetalleFila(fila) {
            let total = 0;
            for (let n = 1; n <= this.totalColumnas; n++) {
                const inicio = fila[`hora_inicio_${n}`];
                const fin = fila[`hora_fin_${n}`];
                const ini = this.timeToMinutes(inicio);
                const fn = this.timeToMinutes(fin);
                if (ini === null || fn === null) continue;
                const minutos = fn - ini;
                if (minutos > 0) total += minutos;
            }
            return total;
        },
        /** ¿La fila cuadra con las horas registradas del día? null si no hay registro. */
        detalleCuadra(fila) {
            const registrado = parseFloat(fila.total_horas_registrado);
            if (isNaN(registrado)) return null;
            return Math.abs(this.minutosDetalleFila(fila) - registrado * 60) <= 1;
        },
        /** "HH:mm" → minutos. Las celdas hora24 ya llegan normalizadas; null si es inválido. */
        timeToMinutes(time) {
            const m = typeof time === 'string' ? time.match(/^(\d{1,2}):(\d{2})$/) : null;
            if (!m) return null;
            return (parseInt(m[1], 10) * 60) + parseInt(m[2], 10);
        },
        minutesToTime(minutes) {
            if (isNaN(minutes) || !isFinite(minutes) || minutes < 0) {
                return "00:00";
            }

            const hours = Math.floor(minutes / 60);
            const mins = Math.round(minutes % 60);

            return `${String(hours).padStart(2, '0')}:${String(mins).padStart(2, '0')}`;
        },
        generarColumnasDinamicas() {
            const cols = [{
                data: 'codigo_grupo',
                type: 'text',
                readOnly: true,
                className: '!bg-muted',
                title: 'GRUPO'
            },
            {
                data: 'cuadrillero_nombres',
                type: 'text',
                readOnly: true,
                className: '!bg-muted',
                title: 'Trabajador'
            }
            ];
            const classBgDark = this.isDark ? '!bg-blue-600' : '!bg-blue-300';
            // Agregar columnas dinámicas para cada actividad
            for (let i = 1; i <= this.totalColumnas; i++) {

                const bgClass = (i % 2 === 0) ? '' : classBgDark;

                cols.push({
                    data: `campo_${i}`,
                    type: 'dropdown',
                    source: this.campos,
                    strict: true, // solo permite valores de la lista
                    allowInvalid: false,
                    className: `text-center ${bgClass}`,
                    title: `Camp. ${i}`
                }, {
                    data: `labor_${i}`,
                    type: 'dropdown',
                    source: this.labores,
                    strict: true, // solo permite valores de la lista
                    allowInvalid: true,
                    className: `text-center ${bgClass}`,
                    title: `Lab. ${i}`
                }, {
                    data: `hora_inicio_${i}`,
                    type: 'hora24',
                    width: 60,
                    className: `text-center ${bgClass}`,
                    title: `Hora<br/>Ini. ${i}`
                }, {
                    data: `hora_fin_${i}`,
                    type: 'hora24',
                    width: 60,
                    className: `text-center ${bgClass}`,
                    title: `Hora<br/>Fin ${i}`
                });
            }

            cols.push({
                data: 'total_horas',
                width: 60,
                readOnly: true,
                className: this.isDark ? '!font-bold !bg-stone-700 !text-center' :
                    '!font-bold !bg-yellow-300 !text-center',
                title: 'TOTAL',
                // Rojo = la suma del detalle (esta fila) no coincide con las horas registradas del día.
                // Se calcula desde las horas de la fila, así también avisa mientras se edita.
                renderer: (instance, td, row, col, prop, value, cellProperties) => {
                    // El total se calcula siempre desde las horas de la fila (HH:mm)
                    const fila = instance.getSourceDataAtRow(row) || {};
                    const total = this.minutesToTime(this.minutosDetalleFila(fila));
                    Handsontable.renderers.TextRenderer(instance, td, row, col, prop, total, cellProperties);
                    td.style.setProperty('color', '', '');
                    if (this.detalleCuadra(fila) === false) {
                        td.style.setProperty('color', '#dc2626', 'important');
                    }
                }
            });

            // DEBE: "OK" (verde) si el detalle coincide con las horas registradas del día;
            // si no, la hora a la que debe llegar el detalle. Solo lectura y no se guarda
            // (guardarReporteActividadDiaria arma cada fila con sus propias claves).
            cols.push({
                data: 'total_horas_registrado',
                readOnly: true,
                width: 60,
                title: 'DEBE',
                className: '!text-center !font-bold',
                renderer: (instance, td, row, col, prop, value, cellProperties) => {
                    const fila = instance.getSourceDataAtRow(row) || {};
                    const cuadra = this.detalleCuadra(fila);
                    const texto = cuadra === null ? '' : (cuadra ? 'OK' : this.minutesToTime(Math.round(parseFloat(fila.total_horas_registrado) * 60)));
                    Handsontable.renderers.TextRenderer(instance, td, row, col, prop, texto, cellProperties);
                    td.style.setProperty('color', cuadra ? '#16a34a' : '#dc2626', 'important');
                    td.title = cuadra === false
                        ? `Registradas: ${fila.total_horas_registrado} h — el detalle debe sumar ${texto}`
                        : '';
                }
            });

            return cols;
        },
        guardarReporteActividadDiaria() {
            let allData = [];

            // Recorre todas las filas de la tabla y obtiene los datos completos
            // Todas las filas (también las ocultas por el buscador)
            for (let row = 0; row < this.hot.countSourceRows(); row++) {
                const rowData = this.hot.getSourceDataAtRow(row);

                // Crear una copia limpia con solo columnas activas
                let cleanedRow = {
                    codigo_grupo: rowData.codigo_grupo ?? null,
                    cuadrillero_id: rowData.cuadrillero_id ?? null,
                    cuadrillero_nombres: rowData.cuadrillero_nombres ?? '',
                    cuadrillero_dni: rowData.cuadrillero_dni ?? null,
                    asistencia: rowData.asistencia ?? true,
                };

                for (let i = 1; i <= this.totalColumnas; i++) {
                    cleanedRow[`campo_${i}`] = rowData[`campo_${i}`] ?? null;
                    cleanedRow[`labor_${i}`] = rowData[`labor_${i}`] ?? null;
                    cleanedRow[`hora_inicio_${i}`] = rowData[`hora_inicio_${i}`] ?? null;
                    cleanedRow[`hora_fin_${i}`] = rowData[`hora_fin_${i}`] ?? null;
                }

                allData.push(cleanedRow);
            }

            // Filtrar filas vacías
            const filteredData = allData.filter(row => {
                const tramos = Array.from({
                    length: this.totalColumnas
                }).some((_, i) => {
                    return row[`hora_inicio_${i + 1}`] || row[`hora_fin_${i + 1}`] || row[
                        `labor_${i + 1}`];
                });
                return row.cuadrillero_nombres !== '' || tramos;
            });


            // Queda como "sin guardar" hasta que el servidor guarde y recargue la tabla (actualizarTablaCuadrilleros)
            $wire.storeTableDataGuardarActividadDiaria(filteredData);
        },
        destroy() {
            this._quitarEtapas?.();
            if (this._alRedimensionar) window.removeEventListener('resize', this._alRedimensionar);
        }

    }));
</script>
@endscript