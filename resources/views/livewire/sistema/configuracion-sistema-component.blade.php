<div class="space-y-4">
    <div>
        <x-title>Configuración</x-title>
        <x-subtitle>Parámetros de negocio. No son reglas estrictas: el sistema los usa para sugerir lo que normalmente toca.</x-subtitle>
    </div>

    <livewire:sistema.sistema-libro-excel-component libro="recursos" />

    {{-- Datos de la empresa: encabezados de reportes y Excel (también en la hoja "Empresa" del Excel de recursos) --}}
    <x-card class="space-y-4 max-w-3xl">
        <div>
            <h3 class="font-semibold text-foreground">Datos de la empresa</h3>
            <p class="text-sm text-muted-foreground">Aparecen en el encabezado de los reportes y archivos Excel (por ejemplo, el reporte diario de regadores).</p>
        </div>
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
            <div class="sm:col-span-2">
                <x-input wire:model="empresa.razon_social" label="Razón social" placeholder="Ej.: EMPRESA AGRÍCOLA S.A.C." />
            </div>
            <div>
                <x-input wire:model="empresa.ruc" label="RUC" maxlength="11" inputmode="numeric" placeholder="11 dígitos" />
            </div>
            <div class="sm:col-span-3">
                <x-input wire:model="empresa.establecimiento" label="Establecimiento (dirección)" />
            </div>
        </div>
        <div class="flex justify-end">
            <x-button wire:click="guardarEmpresa" wire:loading.attr="disabled"><i class="fa fa-save"></i> Guardar datos de la empresa</x-button>
        </div>
        <p class="text-xs text-pewter">
            La razón social es el nombre que se ve en el sistema (título del navegador, inicio de sesión, encabezados de planilla y Excel).
        </p>
    </x-card>

    {{-- Logos de la empresa: se guardan en este servidor (no van con el código), así cada sistema tiene los suyos --}}
    <x-card class="space-y-4 max-w-3xl">
        <div>
            <h3 class="font-semibold text-foreground">Logos de la empresa</h3>
            <p class="text-sm text-muted-foreground">
                Se guardan solo en este servidor: el otro sistema conserva los suyos. SVG, PNG, JPG o WEBP de hasta 1 MB.
                Si no subes uno, se usa el logo de siempre.
            </p>
        </div>
        <div class="divide-y divide-hairline rounded-[10px] border border-mist">
            @foreach (\App\Services\Sistema\Empresa\SistemaEmpresaProceso::LOGOS as $tipo => [$nombreLogo, $defecto])
                @php
                    $subido = \App\Services\Sistema\Empresa\SistemaEmpresaProceso::logoSubido($tipo);
                    $oscuro = $tipo === 'horizontal_claro';
                @endphp
                <div class="flex flex-wrap items-center gap-4 p-4" wire:key="logo-{{ $tipo }}">
                    {{-- Vista previa sobre el fondo en que se usa --}}
                    <div class="flex h-20 w-40 shrink-0 items-center justify-center rounded-[10px] border border-hairline {{ $oscuro ? 'bg-noche' : 'bg-white' }} p-2">
                        @if (($logos[$tipo] ?? null) && method_exists($logos[$tipo], 'temporaryUrl') && $logos[$tipo]->getClientOriginalExtension() !== 'svg')
                            <img src="{{ $logos[$tipo]->temporaryUrl() }}" alt="" class="max-h-full max-w-full object-contain" />
                        @else
                            <img src="{{ \App\Services\Sistema\Empresa\SistemaEmpresaProceso::logoUrl($tipo) }}" alt="" class="max-h-full max-w-full object-contain" />
                        @endif
                    </div>
                    <div class="min-w-[14rem] flex-1">
                        <p class="text-sm font-medium text-ink">{{ $nombreLogo }}</p>
                        <p class="text-xs text-pewter">{{ $subido ? 'Logo subido en este servidor.' : 'Usando el logo de siempre.' }}</p>
                        <input type="file" accept=".svg,.png,.jpg,.jpeg,.webp" wire:model="logos.{{ $tipo }}"
                            class="mt-2 block w-full text-xs text-graphite file:mr-3 file:rounded-[10px] file:border file:border-mist file:bg-paper file:px-3 file:py-1.5 file:text-xs file:font-medium file:text-ink hover:file:bg-fog" />
                    </div>
                    <div class="flex gap-2">
                        @if ($subido)
                            <x-button variant="secondary" wire:click="quitarLogo('{{ $tipo }}')" wire:confirm="¿Volver al logo de siempre?">Quitar</x-button>
                        @endif
                        <x-button wire:click="subirLogo('{{ $tipo }}')" wire:loading.attr="disabled" wire:target="logos.{{ $tipo }},subirLogo">
                            <i class="fa fa-upload"></i> Subir
                        </x-button>
                    </div>
                </div>
            @endforeach
        </div>
    </x-card>

    <x-card class="space-y-4 max-w-3xl">
        <div>
            <h3 class="font-semibold text-foreground">Evaluaciones de brotes por campaña</h3>
            <p class="text-sm text-muted-foreground">
                Días promedio desde el inicio de la campaña en que se hace cada evaluación de brotes (normalmente la primera a los 35–40 días y unas 4
                antes de la infestación). Si una campaña sin infestación pasa esos días sin su evaluación, aparece una sugerencia en tareas pendientes.
                Con fecha de infestación ya no se sugieren: solo se avisa si no tiene ninguna evaluación registrada.
            </p>
        </div>

        <div class="flex flex-wrap items-end gap-3">
            @forelse ($diasBrotes as $i => $dia)
                <div class="w-32" wire:key="dia-{{ $i }}">
                    <x-label>{{ $i + 1 }}ª evaluación</x-label>
                    <div class="flex items-center gap-1">
                        <x-input type="number" min="1" wire:model="diasBrotes.{{ $i }}" class="text-right" />
                        <button type="button" class="text-red-600 px-1" title="Quitar" wire:click="quitarEvaluacion({{ $i }})"><i class="fa fa-times"></i></button>
                    </div>
                    <span class="text-xs text-muted-foreground">días</span>
                </div>
            @empty
                <p class="text-sm text-muted-foreground">Sin evaluaciones configuradas: no se sugiere ninguna.</p>
            @endforelse
            <x-button variant="secondary" wire:click="agregarEvaluacion"><i class="fa fa-plus"></i> Agregar evaluación</x-button>
        </div>
        @error('dias') <p class="text-xs text-red-600">{{ $message }}</p> @enderror

        <div class="w-72">
            <x-input type="number" min="1" wire:model="diasMaximo" label="Dejar de sugerir después de (días desde el inicio)" error="dias_maximo" />
            <p class="text-xs text-muted-foreground mt-1">Evita sugerencias para campañas antiguas que siguen abiertas.</p>
        </div>

        <div class="flex justify-end">
            <x-button wire:click="guardarBrotes"><i class="fa fa-save"></i> Guardar</x-button>
        </div>
    </x-card>
    <x-card class="space-y-4 max-w-3xl">
        <div>
            <h3 class="font-semibold text-foreground">Evaluaciones de infestación</h3>
            <p class="text-sm text-muted-foreground">
                Días después de la infestación en que se cuenta la cochinilla por penca. Con ellos se arma el texto de la pantalla de evaluación
                (Evaluación → Infestación) y, si una campaña pasa esos días sin la evaluación registrada, aparece un aviso en tareas pendientes.
                La pantalla registra hasta {{ \App\Services\Campania\Etapa\CampaniaEtapaReglas::EVALUACIONES_INFESTACION_REGISTRABLES }} evaluaciones por campaña.
            </p>
        </div>

        <div class="flex flex-wrap items-end gap-3">
            @forelse ($diasInfestacion as $i => $dia)
                <div class="w-32" wire:key="dia-inf-{{ $i }}">
                    <x-label>{{ $i + 1 }}ª evaluación</x-label>
                    <div class="flex items-center gap-1">
                        <x-input type="number" min="1" wire:model="diasInfestacion.{{ $i }}" class="text-right" />
                        <button type="button" class="text-red-600 px-1" title="Quitar" wire:click="quitarEvaluacionInfestacion({{ $i }})"><i class="fa fa-times"></i></button>
                    </div>
                    <span class="text-xs text-muted-foreground">días</span>
                </div>
            @empty
                <p class="text-sm text-muted-foreground">Sin evaluaciones configuradas: no se avisa ninguna.</p>
            @endforelse
            <x-button variant="secondary" wire:click="agregarEvaluacionInfestacion"><i class="fa fa-plus"></i> Agregar evaluación</x-button>
        </div>
        @error('dias_infestacion') <p class="text-xs text-red-600">{{ $message }}</p> @enderror

        <label class="flex items-center gap-2 text-sm">
            <input type="checkbox" wire:model="avisarInfestacionCerradas" class="rounded">
            Avisar también en campañas cerradas
        </label>

        <div class="flex justify-end">
            <x-button wire:click="guardarInfestacion"><i class="fa fa-save"></i> Guardar</x-button>
        </div>
    </x-card>
    <x-card class="space-y-4 max-w-3xl">
        <div>
            <h3 class="font-semibold text-foreground">Labores: reutilizar códigos</h3>
            <p class="text-sm text-muted-foreground">
                Un código de labor que ya no se usa puede pasar a ser otra labor desde una fecha (Campo → Labores → Reasignar), sin cambiar sus
                registros ni reportes antiguos. Se sugieren los códigos sin registros hace más de estos meses.
            </p>
        </div>
        <div class="flex items-end gap-3">
            <div class="w-48">
                <x-input type="number" min="1" wire:model="mesesReutilizar" label="Meses sin uso" error="meses_reutilizar" />
            </div>
            <x-button wire:click="guardarLabores"><i class="fa fa-save"></i> Guardar</x-button>
        </div>
    </x-card>
    <x-card class="space-y-4 max-w-3xl">
        <div>
            <h3 class="font-semibold text-foreground">Campañas: duración proyectada por etapa</h3>
            <p class="text-sm text-muted-foreground">
                Meses que se proyectan para cada etapa al calcular el avance del periodo vegetativo (Campañas e informes mensuales).
                La 1ª etapa usa los meses reales hasta la infestación cuando ya está registrada; este valor solo se usa mientras no la hay.
            </p>
        </div>
        <div class="flex flex-wrap items-end gap-3">
            @foreach ([1 => '1ª etapa (sin infestación)', 2 => '2ª etapa', 3 => '3ª etapa'] as $e => $t)
                <div class="w-44" wire:key="etapa-{{ $e }}">
                    <x-input type="number" min="1" max="36" wire:model="mesesEtapas.{{ $e }}" label="{{ $t }}" />
                </div>
            @endforeach
            <x-button wire:click="guardarMesesEtapas"><i class="fa fa-save"></i> Guardar</x-button>
        </div>
        @error('meses_etapas') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
    </x-card>
    <x-card class="space-y-4 max-w-3xl">
        <div>
            <h3 class="font-semibold text-foreground">Planilla: jornada del día</h3>
            <p class="text-sm text-muted-foreground">
                Horas máximas por trabajador en el registro diario de planilla, según el día de la semana. No se guarda a quien las pase
                (asistencia, licencias con goce, AM, DM, vacaciones), salvo la vigilancia (labor 95). Para una fecha distinta se cambia en
                el mismo registro diario («Jornada del día»).
            </p>
        </div>
        <div class="flex flex-wrap items-end gap-3">
            @foreach (\App\Services\Planilla\Jornada\PlanillaJornadaReglas::DIAS as $dia => $nombre)
                <div class="w-24">
                    <x-input type="number" step="0.5" min="1" max="24" wire:model="jornadaSemana.{{ $dia }}" :label="$nombre" />
                </div>
            @endforeach
            <x-button wire:click="guardarJornada"><i class="fa fa-save"></i> Guardar</x-button>
        </div>
    </x-card>
    <x-card class="space-y-4 max-w-3xl">
        <div>
            <h3 class="font-semibold text-foreground">Cuadrilla: grupos inactivos</h3>
            <p class="text-sm text-muted-foreground">
                En Cuadrilla → Grupos se marca "Sin tramo" a los grupos que no están en ningún tramo desde hace más de estos meses (si nunca
                estuvieron en uno, se cuenta desde su creación). También sirve para filtrarlos.
            </p>
        </div>
        <div class="flex items-end gap-3">
            <div class="w-48">
                <x-input type="number" min="1" wire:model="mesesGrupoSinTramo" label="Meses sin tramo" error="meses_sin_tramo" />
            </div>
            <x-button wire:click="guardarGruposCuadrilla"><i class="fa fa-save"></i> Guardar</x-button>
        </div>
    </x-card>
    <x-card class="space-y-4 max-w-3xl">
        <div>
            <h3 class="font-semibold text-foreground">Cochinilla: recuperación de infestadores</h3>
            <p class="text-sm text-muted-foreground">
                Días desde la infestación sin darla por recuperada (Cochinilla → Por recuperar) para avisar en tareas pendientes, y factor fresco → seco
                de la mamá (1,000 kg frescos con factor 5 deberían volver como unos 200 kg secos).
            </p>
        </div>
        <div class="flex items-end gap-3">
            <div class="w-48">
                <x-input type="number" min="1" max="365" wire:model="diasRecuperacion" label="Días de aviso" error="dias_alerta" />
            </div>
            <div class="w-48">
                <x-input type="number" step="0.1" min="1" max="20" wire:model="factorSeco" label="Factor fresco → seco" error="factor_seco" />
            </div>
            <x-button wire:click="guardarRecuperacion"><i class="fa fa-save"></i> Guardar</x-button>
        </div>
    </x-card>
    <x-card class="space-y-4 max-w-3xl">
        <div>
            <h3 class="font-semibold text-foreground">Cochinilla: tipos de ingreso vendibles</h3>
            <p class="text-sm text-muted-foreground">
                La mamá que se cosecha para infestar no se vende: su cochinilla vuelve después como un ingreso de infestadores (con otro peso) y
                ese es el que se vende. Venderla también la duplicaría. Si un lote va parte a venta y parte a infestación, regístralo con sublotes
                de tipos distintos (p. ej. "Mama – Venta" y "Poda – Mama"): solo los kilos de los sublotes vendibles se ofrecen para la venta.
            </p>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
            @foreach ($tiposCochinilla as $codigo => $descripcion)
                <label class="flex items-center gap-2 text-sm" wire:key="vend-{{ $codigo }}">
                    <input type="checkbox" wire:model="vendibles.{{ $codigo }}" class="rounded">
                    {{ $descripcion }}
                </label>
            @endforeach
        </div>
        <div class="flex justify-end">
            <x-button wire:click="guardarVendibles"><i class="fa fa-save"></i> Guardar</x-button>
        </div>
    </x-card>
    <x-loading wire:loading wire:target="guardarBrotes,guardarInfestacion,guardarLabores,guardarGruposCuadrilla,guardarVendibles" />
</div>
