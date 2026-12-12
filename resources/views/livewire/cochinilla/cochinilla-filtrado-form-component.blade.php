<div>
    <!--MODULO COCHINILLA INGRESO VENTEADO-->
    <x-dialog-modal wire:model.live="mostrarFormulario">
        <x-slot name="title">
           Registro de Filtrado de Cochinilla
        </x-slot>     
        
        <x-slot name="content">
            @if ($cochinillaIngreso)
            <x-success>
                <table>
                    <tbody>
                        <tr>
                            <th class="text-left">Campo</th>
                            <td>{{$cochinillaIngreso->campo}}</td>
                        </tr>
                        <tr>
                            <th class="text-left">Campaña</th>
                            <td>{{$cochinillaIngreso->campania_duena?->nombre_campania}}</td>
                        </tr>
                        <tr>
                            <th class="text-left">Lote principal</th>
                            <td>{{$cochinillaIngreso->lote}}</td>
                        </tr>
                        <tr>
                            <th class="text-left">Total de kilos</th>
                            <td>{{$cochinillaIngreso->total_kilos}}</td>
                        </tr>
                        <tr>
                            <th class="text-left">Fecha (puede cambiar después)</th>
                            <td>{{$cochinillaIngreso->fecha}}</td>
                        </tr>
                        <tr>
                            <th class="text-left">Observación</th>
                            <td>{{$cochinillaIngreso->observacionRelacionada?->descripcion}}</td>
                        </tr>
                    </tbody>
                </table>
            </x-success>
            <div class="mt-2 text-right">
                <button type="button" class="text-sm text-graphite underline hover:text-ink" wire:click="agregarFiltrado">Elegir otro lote</button>
            </div>
            @else
                @include('livewire.cochinilla.partials.selector-lote', ['proceso' => 'filtrado'])
            @endif
            
            <ul class="space-y-1 text-gray-500 list-disc list-inside dark:text-gray-400 mt-4">
                <li>
                    Todos estos registros pertenecen al lote indicado en la parte superior, de pertenecer a un campo diferente debe crear un nuevo lote.
                </li>
                <li>
                    Debe ingresar como mínimo la fecha del proceso y los kilos ingresados para realizar el registro.
                </li>
            </ul>
            <div>{{-- contenedor fijo: la tabla de abajo no se mueve al aparecer el motivo --}}
            @if ($cochinillaIngreso && $cochinillaIngreso->filtrados()->exists())
                <div class="mt-4 rounded-lg border border-amber-400 bg-amber-50 dark:bg-amber-900/20 p-3">
                    <x-input type="text" wire:model="motivo" class="w-full"
                        label="Motivo del cambio (obligatorio si corriges o eliminas lo registrado)"
                        placeholder="Ej. se digitó mal la 2da del 12/03" />
                    <p class="text-xs text-muted-foreground mt-1">El filtrado de este lote ya estaba registrado. Para agregar otro día de proceso no hace falta motivo; si corriges o eliminas, el antes y después, quién lo cambió y el motivo quedan en la auditoría. Para eliminarlo, borra todas las filas y guarda.</p>
                </div>
            @endif
            </div>
            <div x-data="{{ $idTable }}" wire:ignore class="my-4">
                <div x-ref="tableContainerFiltrado" ></div>
            </div>

        </x-slot>

        <x-slot name="footer">
            <x-flex class="justify-end w-full">
                <x-button variant="secondary" wire:click="$set('mostrarFormulario', false)" wire:loading.attr="disabled">
                    Cerrar
                </x-button>
                <x-button type="button" @click="$wire.dispatch('guardadoConfirmadoFiltrado')">
                    <i class="fa fa-save"></i> Registrar detalle
                </x-button>
            </x-flex>
        </x-slot>
    </x-dialog-modal>

    <x-loading wire:loading />
</div>
@script
    <script>
        Alpine.data('{{ $idTable }}', () => ({
            listeners: [],
            tableData: [],
            hot: null,
            init() {
                this.initTable();
                this.listeners.push(
                    Livewire.on('cargarDataFiltrado', (data) => {
                    
                        // Misma tabla con datos nuevos (destruirla y recrearla dejaba listeners de la tabla destruida)
                        this.tableData = data[0];
                        this.hot.loadData(this.tableData);
                    })
                );
                this.listeners.push(

                    Livewire.on('guardadoConfirmadoFiltrado', () => {
                        this.senDataCochinillaFiltrado();
                    })
                );
            },
            initTable() {
                const container = this.$refs.tableContainerFiltrado;
                const hot = new Handsontable(container, {
                    data: this.tableData,
                    colHeaders: true,                    
                    rowHeaders: true,
                    themeName: 'ht-theme-main',
                    columns: [{
                            data: 'lote',
                            className: '!text-center',
                            title: 'Lote'
                        },
                        {
                            data: 'fecha_proceso',
                            type: 'date',
                            className: '!text-center',
                            width: 90,
                            title: 'Fecha de proceso'
                        },
                        {
                            data: 'kilos_ingresados',
                            type: 'numeric',
                            className: '!text-center',
                            width: 70,
                            title: 'Kilos ingresados'
                        },
                        {
                            data: 'primera',
                            type: 'numeric',
                            className: '!text-center',
                            width: 70,
                            title: 'Primera'
                        },
                        {
                            data: 'segunda',
                            type: 'numeric',
                            className: '!text-center',
                            width: 70,
                            title: 'Segunda'
                        },
                        {
                            data: 'tercera',
                            type: 'numeric',
                            className: '!text-center',
                            width: 70,
                            title: 'Tercera'
                        },
                        {
                            data: 'piedra',
                            type: 'numeric',
                            className: '!text-center',
                            width: 70,
                            title: 'Piedra'
                        },
                        {
                            data: 'basura',
                            type: 'numeric',
                            className: '!text-center !bg-gray-100',
                            readOnly: true,
                            width: 70,
                            title: 'Basura'
                        }
                    ],

                    height: '200',
                    manualColumnResize: false,
                    manualRowResize: true,
                    minSpareRows: 1,
                    stretchH: 'all',
                    autoColumnSize: false,
                    licenseKey: 'non-commercial-and-evaluation',

                });

                this.hot = hot;
            },
            senDataCochinillaFiltrado() {
                let allData = [];

                // Recorre todas las filas de la tabla y obtiene los datos completos
                for (let row = 0; row < this.hot.countRows(); row++) {
                    const rowData = this.hot.getSourceDataAtRow(row);
                    allData.push(rowData);
                }

                // Filtra las filas vacías
                const filteredData = allData.filter(row => row && Object.values(row).some(cell => cell !==
                    null && cell !== ''));

                const data = {
                    datos: filteredData
                };
                $wire.dispatchSelf('storeTableDataCochinillaIngresoFiltrado', data);
            }
        }));
    </script>
@endscript
