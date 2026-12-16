<?php

namespace App\Services\Almacen\Kardex;

use App\Models\Almacen;
use App\Models\AlmacenProductoSalida;
use App\Models\Compra;
use App\Models\CompraDetalle;
use App\Models\InsKardex;
use App\Models\Maquinaria;
use App\Models\Producto;
use App\Services\Almacen\AlmacenPrincipalServicio;
use App\Services\Almacen\AlmacenServicio;
use App\Services\Campo\CampoServicio;
use App\Services\Campo\MaquinariaServicio;
use App\Services\Producto\ProductoServicio;
use DB;
use Exception;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\IOFactory;
use App\Services\Almacen\CompraService;
use App\Services\Almacen\StockService;
use App\Services\Almacen\Distribucion\AlmacenDistribucionVinculoProceso;
use App\Services\Almacen\Salida\AlmacenSalidaConciliacionReglas;
use App\Models\DistribucionCombustible;
use App\Services\Reporte\AuditoriaServicio;

class InsumoKardexImportarServicio
{
    // Constantes para mayor legibilidad
    private const INDICE_INICIO_DATOS = 16;
    private const COLUMNA_FECHA = 0; // Columna A
    private const COLUMNA_TIPO_OPERACION = 4; // Columna E (Tabla 12)
    private const COLUMNA_CAMPO_LOTE = 9; // Columna J (Campo/Lote en la cabecera)
    private const MAX_OBSERVACIONES = 100;

    /** Errores por fila de la hoja: se juntan todos y se informan de una vez (no se corta en el primero). */
    private array $observaciones = [];

    /** Avisos que no impiden importar (p. ej. tipo de comprobante deducido de la serie). */
    private array $advertencias = [];
    /** Filas con la Tabla 12 vacía a las que se puso el código por defecto: [código => [filas]] */
    private array $tabla12PorDefecto = [];

    /** Códigos válidos de la tabla 10 (tipo de comprobante), sin '00' (Otros): se deduce de la serie. */
    private ?array $codigosTabla10 = null;

    public function previsualizar($archivoExcelKardex, InsKardex $insumoKardex): array
    {
        return $this->previsualizarDesdeRuta($archivoExcelKardex->getRealPath(), $insumoKardex);
    }

    /**
     * Igual que previsualizar(), pero desde un archivo ya guardado y, opcionalmente, una hoja concreta (el macro
     * anual trae una hoja por código de existencia, que puede no coincidir con el del kardex del sistema).
     */
    public function previsualizarDesdeRuta(string $ruta, InsKardex $insumoKardex, ?string $hoja = null): array
    {
        $codigoExistencia = $hoja ?? $insumoKardex->codigo_existencia;
        $this->observaciones = [];
        $this->advertencias = [];
        $this->tabla12PorDefecto = [];

        $this->validarHojaExiste($ruta, $codigoExistencia);

        $reader = IOFactory::createReaderForFile($ruta);
        $reader->setReadDataOnly(true);
        $reader->setLoadSheetsOnly([$codigoExistencia]);
        $spreadsheet = $reader->load($ruta);
        $hoja = $spreadsheet->getActiveSheet();
        $filas = $hoja->toArray();

        // La hoja se elige por el código de existencia: si el kardex tiene otro código, se leería otro producto
        $this->validarProductoDeHoja($hoja, $filas, $insumoKardex, $ruta, $codigoExistencia);
        $this->validarEstructuraBasica($filas, $codigoExistencia);

        $saldoInicialPropuesto = $this->extraerSaldoInicialPropuesto($hoja, $filas);

        $filtroCampos = [];
        if ($insumoKardex->producto->categoria_codigo === 'combustible') {
            $nombresMaquinaria = collect($filas)->skip(self::INDICE_INICIO_DATOS)
                ->pluck(self::COLUMNA_CAMPO_LOTE)->filter()->toArray();
            MaquinariaServicio::validarMaquinariasDesdeExcel($nombresMaquinaria); // solo valida, no usa el resultado aquí
        } else {
            $filtroCampos = $this->obtenerYValidarCampos($filas);
        }

        $this->validarRangoFechas($hoja, $filas, $insumoKardex);

        [$comprasPropuestas, $salidasPropuestas] = $this->extraerDatosTransacciones($hoja, $filas, $insumoKardex, $filtroCampos);
        $this->lanzarObservaciones($codigoExistencia);

        // Agrupar entradas por documento (fecha+serie+numero) — es lo que en el Excel
        // representa "un solo comprobante", aunque acá solo tenga la línea de este producto.
        $comprasAgrupadas = $this->agruparComprasPorDocumento($comprasPropuestas);

        return [
            // Avisos que no impiden importar (tipo de comprobante deducido de la serie…)
            'advertencias' => $this->advertencias,
            'saldo_inicial' => [
                'actual' => [
                    'stock_inicial' => (float) $insumoKardex->stock_inicial,
                    'costo_total' => (float) $insumoKardex->costo_total,
                ],
                'propuesto' => $saldoInicialPropuesto,
            ],
            'compras' => [
                'actuales' => $this->obtenerComprasActuales($insumoKardex),
                'propuestas' => $comprasAgrupadas,
            ],
            'salidas' => [
                'actuales' => $this->obtenerSalidasActuales($insumoKardex),
                'propuestas' => $salidasPropuestas,
                'conciliacion' => $this->resumenConciliacion($insumoKardex, $salidasPropuestas),
            ],
        ];
    }
    public function confirmarImportacion(array $datosPropuestos, InsKardex $insumoKardex): array
    {
        $compraService = app(CompraService::class);

        return DB::transaction(function () use ($datosPropuestos, $insumoKardex, $compraService) {

            $insumoKardex->movimientos()->delete();

            // Las salidas NO se borran y recrean: se concilian por identidad física (producto, fecha, destino,
            // cantidad). La que sigue en el Excel conserva su id y lo que cuelga de ella (distribuciones de combustible).
            $propuestas = $datosPropuestos['salidas']['propuestas'];
            $plan = $this->planSalidas($insumoKardex, $propuestas);
            $origen = 'Importación del kardex ' . $insumoKardex->tipo . ' ' . $insumoKardex->anio . ' de ' . ($insumoKardex->producto?->nombre_comercial ?? '');
            AlmacenDistribucionVinculoProceso::liberar($plan['dudosas'], $origen . ' (salidas iguales, no se sabe cuál sigue)', dudosa: true);
            AlmacenDistribucionVinculoProceso::liberar($plan['eliminar'], $origen);
            $this->eliminarSalidas($plan['eliminar'], $origen);
            $this->eliminarComprasExistentes($insumoKardex);

            if ($datosPropuestos['saldo_inicial']['propuesto']) {
                $insumoKardex->update($datosPropuestos['saldo_inicial']['propuesto']);
            }

            $comprasCreadas = 0;
            $salidasCreadas = 0;

            foreach ($datosPropuestos['compras']['propuestas'] as $grupo) {
                $comprasCreadas += $this->insertarGrupoCompra($grupo, $insumoKardex, $compraService);
            }

            $salidasCreadas = $this->insertarSalidas($this->filasConId($propuestas, $plan['ids']), $insumoKardex);

            return compact('comprasCreadas', 'salidasCreadas') + [
                'salidasConservadas' => count($plan['ids']),
                'salidasEliminadas' => count($plan['eliminar']),
                'distribucionesPendientes' => DistribucionCombustible::whereNull('almacen_producto_salida_id')->count(),
            ];
        });
    }
    private function insertarGrupoCompra(array $grupo, InsKardex $insumoKardex, CompraService $compraService): int
    {
        // La búsqueda/creación de cabecera se mantiene manual, a propósito:
        // CompraService::crear() siempre crea una cabecera nueva, y aquí
        // necesitamos "reusar si ya existe una con este documento" (otro
        // producto del mismo comprobante pudo haberla creado primero).
        $compra = Compra::where('tipo_kardex', $insumoKardex->tipo)
            ->whereDate('fecha_emision', $grupo['fecha_compra'])
            ->where('serie', $grupo['serie'])
            ->where('numero', $grupo['numero'])
            ->first();

        if (!$compra) {
            $compra = Compra::create([
                //'proveedor_id' => $this->proveedorGenericoId(),
                'almacen_id' => Almacen::first()->id,
                'moneda' => 'PEN',
                'tipo_cambio' => 1.0000,
                'tipo_comprobante_codigo' => $grupo['tipo_compra_codigo'],
                'serie' => $grupo['serie'],
                'numero' => $grupo['numero'],
                'fecha_emision' => $grupo['fecha_compra'],
                'forma_pago' => 'contado',
                'tipo_kardex' => $insumoKardex->tipo,
                'subtotal_neto' => 0,
                'igv_total' => 0,
                'total' => 0,
            ]);
        }

        $creadas = 0;
        foreach ($grupo['lineas'] as $linea) {

            $cantidad = (float) $linea['stock'];
            $total = (float) $linea['total'];
            $costoUnitario = $cantidad > 0 ? $total / $cantidad : 0;
            //dd($linea,$costoUnitario);
            // Misma lógica de costeo y de registro de stock que el módulo
            // principal de Compras — sin duplicar código.
            // El total del Excel ya incluye IGV: se pasa tal cual para no perder centavos.
            $compraService->agregarDetalle($compra, [
                'producto_id' => $linea['producto_id'],
                'cantidad' => $cantidad,
                'costo_unitario' => $costoUnitario,
                'total_linea' => $total,
                'porcentaje_descuento' => 0,
                'porcentaje_igv' => 18,
            ]);

            $creadas++;
        }

        $compraService->recalcularTotales($compra);

        return $creadas;
    }


    private function eliminarComprasExistentes(InsKardex $insumoKardex): void
    {
        $stockService = app(StockService::class);
        $compraService = app(CompraService::class);
        $detalles = $this->obtenerComprasActuales($insumoKardex);
        $headersAfectados = [];

        foreach ($detalles as $detalle) {
            $stockService->revertirMovimientosDeOrigen(CompraDetalle::class, $detalle->id);
            $headersAfectados[$detalle->compra_id] = true;
            $detalle->delete();
        }

        foreach (array_keys($headersAfectados) as $compraId) {
            $compra = Compra::withTrashed()->find($compraId);

            if (!$compra) {
                continue;
            }

            if ($compra->detalles()->exists()) {
                // Sobrevive con líneas de otros productos: sus totales deben
                // reflejar solo lo que queda, no lo que tenía antes del borrado.
                $compraService->recalcularTotales($compra);
            } else {
                $compra->forceDelete();
            }
        }
    }
    private function insertarSalidas(array $salidas, InsKardex $insumoKardex): int
    {
        $tipo = $insumoKardex->producto->categoria_codigo === 'combustible' ? 'combustible' : 'productos';
        $almacen = AlmacenPrincipalServicio::obtenerAlmacenPrincipal();
        app(AlmacenServicio::class)->guardarSalidaMasiva($salidas, $tipo, $almacen->id);
        return count($salidas);
    }
    /** Plan de conciliación de las salidas del Excel contra las del kardex (ver AlmacenSalidaConciliacionReglas). */
    private function planSalidas(InsKardex $insumoKardex, array $propuestas): array
    {
        $actuales = $this->obtenerSalidasActuales($insumoKardex);
        $conDistribuciones = DistribucionCombustible::whereIn('almacen_producto_salida_id', $actuales->pluck('id'))
            ->distinct()->pluck('almacen_producto_salida_id')->all();

        return AlmacenSalidaConciliacionReglas::conciliar($actuales, $propuestas, $conDistribuciones)
            + ['actuales' => $actuales, 'con_distribuciones' => $conDistribuciones];
    }

    /** Para la vista previa: cuántas salidas se conservan, crean y eliminan, y qué distribuciones se tocan. */
    private function resumenConciliacion(InsKardex $insumoKardex, array $propuestas): array
    {
        $plan = $this->planSalidas($insumoKardex, $propuestas);
        $conDist = array_flip($plan['con_distribuciones']);
        $eliminanConDist = array_values(array_filter($plan['eliminar'], fn($id) => isset($conDist[$id])));
        $afectadas = array_values(array_unique(array_merge($eliminanConDist, $plan['dudosas'])));

        return [
            'conservadas' => count($plan['ids']),
            'nuevas' => count($propuestas) - count($plan['ids']),
            'eliminadas' => count($plan['eliminar']),
            'salidas_con_distribuciones_afectadas' => count($afectadas),
            'distribuciones_afectadas' => $afectadas
                ? DistribucionCombustible::whereIn('almacen_producto_salida_id', $afectadas)->count() : 0,
        ];
    }

    /** Filas del Excel con el id de la salida que conservan (y sus datos que el Excel no trae: costo, uso). */
    private function filasConId(array $propuestas, array $ids): array
    {
        $existentes = AlmacenProductoSalida::whereIn('id', array_values($ids))->get()->keyBy('id');

        foreach ($ids as $i => $id) {
            $s = $existentes[$id];
            $propuestas[$i] += ['id' => $id, 'costo_por_kg' => $s->costo_por_kg, 'total_costo' => $s->total_costo, 'uso_id' => $s->uso_id];
        }

        return $propuestas;
    }

    /** Salidas que ya no están en el Excel (sus distribuciones ya se movieron o quedaron pendientes). */
    private function eliminarSalidas(array $ids, string $origen): void
    {
        $stockService = app(StockService::class);
        $salidas = AlmacenProductoSalida::with('producto:id,nombre_comercial')->whereIn('id', $ids)->get();

        foreach ($salidas as $salida) {
            AuditoriaServicio::registrar(
                modelo: AlmacenProductoSalida::class,
                modeloId: $salida->id,
                accion: 'eliminar',
                antes: array_merge($salida->getAttributes(), ['producto' => $salida->producto?->nombre_comercial]),
                observacion: mb_substr($origen . ': ya no está en el Excel', 0, 255),
                camposIgnorados: ['creado_por', 'editado_por', 'created_at', 'updated_at'],
            );
            // Revierte el MovimientoStock asociado; si el kárdex de ese periodo
            // ya está "cerrado" en el sentido que discutimos, esto lanzará
            // RuntimeException y aborta toda la transacción — comportamiento correcto,
            // no se puede reemplazar data que ya fue usada para cerrar un kárdex.
            $stockService->revertirMovimientosDeOrigen(AlmacenProductoSalida::class, $salida->id);
            $salida->delete();
        }
    }

    private function extraerSaldoInicialPropuesto($hoja, array $filas): ?array
    {
        if (!$this->comprobarSaldoInicial($filas)) {
            return null;
        }

        return [
            'stock_inicial' => (float) $hoja->getCell('F17')->getCalculatedValue(),
            'costo_unitario' => (float) $hoja->getCell('G17')->getCalculatedValue(),
            'costo_total' => (float) $hoja->getCell('H17')->getCalculatedValue(),
        ];
    }

    private function agruparComprasPorDocumento(array $compras): array
    {
        $grupos = [];
        foreach ($compras as $compra) {
            $clave = $compra['fecha_compra'] . '|' . $compra['serie'] . '|' . $compra['numero'];
            $grupos[$clave]['fecha_compra'] ??= $compra['fecha_compra'];
            $grupos[$clave]['serie'] ??= $compra['serie'];
            $grupos[$clave]['numero'] ??= $compra['numero'];
            $grupos[$clave]['tipo_compra_codigo'] ??= $compra['tipo_compra_codigo'];
            $grupos[$clave]['lineas'][] = $compra;
        }
        return array_values($grupos);
    }

    private function obtenerComprasActuales(InsKardex $insumoKardex): Collection
    {
        [$fechaInicio, $fechaFin] = $this->rangoAnio($insumoKardex);

        return CompraDetalle::whereHas('compra', function ($q) use ($insumoKardex, $fechaInicio, $fechaFin) {
            $q->withTrashed() // Incluye compras eliminadas en la condición
                ->where('tipo_kardex', $insumoKardex->tipo)
                ->whereBetween('fecha_emision', [$fechaInicio, $fechaFin]);
        })
            ->where('producto_id', $insumoKardex->producto_id)
            ->with([
                'compra' => function ($q) {
                    $q->withTrashed(); // Carga el modelo de la compra aunque esté eliminado
                }
            ])
            ->get();
    }

    private function obtenerSalidasActuales(InsKardex $insumoKardex): Collection
    {
        [$fechaInicio, $fechaFin] = $this->rangoAnio($insumoKardex);

        return AlmacenProductoSalida::where('producto_id', $insumoKardex->producto_id)
            ->where('tipo_kardex', $insumoKardex->tipo)
            ->whereBetween('fecha_reporte', [$fechaInicio, $fechaFin])
            ->get();
    }

    private function rangoAnio(InsKardex $insumoKardex): array
    {
        $anio = (int) $insumoKardex->anio;
        return [
            Carbon::create($anio, 1, 1)->startOfDay(),
            Carbon::create($anio, 12, 31)->endOfDay(),
        ];
    }
    private function validarHojaExiste(string $ruta, string $codigoExistencia): void
    {
        $reader = IOFactory::createReaderForFile($ruta);
        $hojas = $reader->listWorksheetNames($ruta);

        if (!in_array($codigoExistencia, $hojas)) {
            throw new Exception("No se encontró la hoja con el nombre: **$codigoExistencia**");
        }
    }
    private function validarEstructuraBasica(array $filas, string $codigoHoja): void
    {
        $fila = self::INDICE_INICIO_DATOS + 1;

        if (!isset($filas[self::INDICE_INICIO_DATOS])) {
            throw new Exception("La hoja **{$codigoHoja}** no tiene datos: el primer registro (saldo inicial o primer movimiento) debe estar en la fila {$fila}.");
        }
        if (!isset($filas[self::INDICE_INICIO_DATOS][self::COLUMNA_FECHA])) {
            throw new Exception("La hoja **{$codigoHoja}** no tiene fecha en la celda **A{$fila}**. El primer registro (saldo inicial o primer movimiento) "
                . "debe estar en la fila {$fila}, con su fecha en la columna A. Si los datos empiezan en otra fila, se insertó o borró una fila arriba.");
        }
        if (!isset($filas[self::INDICE_INICIO_DATOS][self::COLUMNA_TIPO_OPERACION])) {
            throw new Exception("La hoja **{$codigoHoja}** no tiene el tipo de operación (Tabla 12) en la celda **E{$fila}**.");
        }
    }

    /**
     * La hoja debe ser del producto del kardex: su DESCRIPCIÓN (B9) no puede ser otro producto del sistema ni estar
     * vacía si la hoja no tiene datos. Si no coincide, dice en qué hoja está el producto según el ÍNDICE del Excel.
     */
    private function validarProductoDeHoja($hoja, array $filas, InsKardex $insumoKardex, string $ruta, string $codigoHoja): void
    {
        $producto = $insumoKardex->producto;
        $normalizar = fn($t) => \App\Support\FormatoHelper::normalizarNombre($t);
        $descripcion = trim((string) $hoja->getCell('B9')->getValue());
        $sinDatos = !isset($filas[self::INDICE_INICIO_DATOS][self::COLUMNA_FECHA]);
        if ($descripcion !== '' && $normalizar($descripcion) === $normalizar($producto->nombre_comercial)) {
            return;
        }

        $otro = $descripcion !== '' ? Producto::get(['id', 'nombre_comercial'])
            ->first(fn($p) => $p->id !== $producto->id && $normalizar($p->nombre_comercial) === $normalizar($descripcion)) : null;
        if (!$otro && !($descripcion === '' && $sinDatos)) {
            if ($descripcion !== '') {
                $this->advertencias[] = "La hoja **{$codigoHoja}** dice **{$descripcion}** y el kardex es de **{$producto->nombre_comercial}**: revisa que sea el mismo producto.";
            }
            return;
        }

        $correcta = $this->hojaDelProductoEnIndice($ruta, $producto->nombre_comercial);
        throw new Exception("El kardex es de **{$producto->nombre_comercial}** y tiene el código de existencia **{$codigoHoja}**, pero en este Excel la hoja **{$codigoHoja}** "
            . ($otro ? "es de **{$descripcion}**" : 'está vacía (sin producto ni datos)') . '. No se importó nada. '
            . ($correcta
                ? "Según el índice del Excel, {$producto->nombre_comercial} está en la hoja **{$correcta}**: corrige el código de existencia del kardex ({$codigoHoja} → {$correcta}) o súbelo desde la carga del macro."
                : "{$producto->nombre_comercial} no aparece en el índice del Excel: revisa el nombre del producto o el código de existencia."));
    }

    /** Código de la hoja de un producto según la hoja ÍNDICE del macro (columna B código, C nombre). */
    private function hojaDelProductoEnIndice(string $ruta, string $nombre): ?string
    {
        try {
            $lector = IOFactory::createReaderForFile($ruta);
            $hojaIndice = collect($lector->listWorksheetNames($ruta))
                ->first(fn($h) => in_array(\App\Support\FormatoHelper::normalizarNombre($h), ['indice'], true));
            if (!$hojaIndice) {
                return null;
            }
            $lector->setReadDataOnly(true);
            $lector->setLoadSheetsOnly([$hojaIndice]);
            $clave = \App\Support\FormatoHelper::normalizarNombre($nombre);
            foreach ($lector->load($ruta)->getActiveSheet()->toArray(null, true, false, false) as $fila) {
                if (filled($fila[1] ?? null) && \App\Support\FormatoHelper::normalizarNombre((string) ($fila[2] ?? '')) === $clave) {
                    return trim((string) $fila[1]);
                }
            }
        } catch (\Throwable) {
            // Sin índice legible: el mensaje lo dice sin sugerir hoja
        }
        return null;
    }
    /**
     * Extrae los nombres de campo/lote del Excel y los valida con el servicio correspondiente.
     *
     * @param array $filas
     * @return array
     * @throws Exception
     */
    private function obtenerYValidarCampos(array $filas): array
    {
        $nombresCampoExcel = collect($filas)
            ->skip(self::INDICE_INICIO_DATOS)
            ->pluck(self::COLUMNA_CAMPO_LOTE)
            ->filter()
            ->toArray();

        $resultadoValidacion = CampoServicio::validarCamposDesdeExcel($nombresCampoExcel);

        if (!empty($resultadoValidacion['invalidos'])) {
            throw new Exception("Los siguientes campos no existen en la base de datos: " . implode(', ', $resultadoValidacion['invalidos']));
        }

        return $resultadoValidacion['filtro'];
    }

    /**
     * Valida que todas las fechas en las filas de datos estén dentro del rango del año del Kardex.
     *
     * @param \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $hoja
     * @param array $filas
     * @param InsKardex $insumoKardex
     * @throws Exception
     */
    private function validarRangoFechas($hoja, array $filas, InsKardex $insumoKardex): void
    {
        $anio = (int) $insumoKardex->anio;
        $fechaMinima = Carbon::create($anio, 1, 1)->startOfDay();
        $fechaMaxima = Carbon::create($anio, 12, 31)->endOfDay();
        $indiceInicio = self::INDICE_INICIO_DATOS;

        for ($i = $indiceInicio; $i < count($filas); $i++) {
            $numFilaExcel = $i + 1;
            $valorCeldaFecha = $hoja->getCell('A' . $numFilaExcel)->getValue();

            if ($valorCeldaFecha === '' || $valorCeldaFecha === null) {
                continue;
            }

            try {
                $fechaPura = $this->obtenerFechaPuraDesdeCelda($valorCeldaFecha, $numFilaExcel);
            } catch (Exception $e) {
                $this->observaciones[] = $e->getMessage();
                continue;
            }

            // Validación de rangos usando between
            if (!$fechaPura->between($fechaMinima, $fechaMaxima, true)) {
                $this->observaciones[] = "Fila **{$numFilaExcel}**: la fecha **{$fechaPura->toDateString()}** está fuera del rango permitido "
                    . "({$fechaMinima->toDateString()} - {$fechaMaxima->toDateString()}).";
            }
        }
    }
    private function obtenerFechaPuraDesdeCelda($valorCeldaFecha, int $numFilaExcel): Carbon
    {
        $fechaCurrent = null;

        if (is_numeric($valorCeldaFecha)) {
            // Desde número de serie de Excel (como flotante)
            $dateTimeObject = Date::excelToDateTimeObject($valorCeldaFecha);
            $fechaCurrent = Carbon::instance($dateTimeObject);
        } else {
            // Fecha guardada como texto ("15/09/2026"): día/mes/año. Carbon::parse la leía como mes/día.
            try {
                $fechaCurrent = Carbon::parse(\App\Support\DateHelper::normalizarFecha($valorCeldaFecha));
            } catch (Exception $e) {
                throw new Exception("Fecha inválida en la fila **{$numFilaExcel}**: $valorCeldaFecha");
            }
        }

        // Forzar a un string puro 'Y-m-d' y re-parsear para eliminar hora/zona horaria
        $fechaString = $fechaCurrent->format('Y-m-d');
        return Carbon::parse($fechaString)->startOfDay();
    }
    private function extraerDatosTransacciones($hoja, array $filas, InsKardex $insumoKardex, array $filtroCampos): array
    {
        $datosCompra = [];
        $datosSalida = [];
        $indiceInicio = self::INDICE_INICIO_DATOS;
        $tieneSaldoInicial = $this->comprobarSaldoInicial($filas);

        for ($i = $indiceInicio; $i < count($filas); $i++) {
            $numFilaExcel = $i + 1;
            $fila = $filas[$i];

            if ($i == $indiceInicio && $tieneSaldoInicial) {
                continue;
            }

            $tipoOperacion = trim((string) $fila[self::COLUMNA_TIPO_OPERACION]);
            $valorCeldaFecha = $hoja->getCell('A' . $numFilaExcel)->getValue();

            // Cada fila se valida por separado: su error se anota y se sigue con la siguiente
            try {
                $fechaPura = $this->obtenerFechaPuraDesdeCelda($valorCeldaFecha, $numFilaExcel);
            } catch (Exception) {
                continue; // ya anotado en validarRangoFechas()
            }
            try {
                $datosCompra = array_merge($datosCompra, $this->procesarEntrada($fila, $hoja, $numFilaExcel, $insumoKardex, $fechaPura, $tipoOperacion, $i === $indiceInicio));
            } catch (Exception $e) {
                $this->observaciones[] = $e->getMessage();
            }
            try {
                $datosSalida = array_merge($datosSalida, $this->procesarSalida($hoja, $numFilaExcel, $insumoKardex, $fechaPura, $filtroCampos, $tipoOperacion, $i === $indiceInicio));
            } catch (Exception $e) {
                $this->observaciones[] = $e->getMessage();
            }
        }

        $nombres = ['2' => 'compra', '10' => 'salida a campo'];
        foreach ($this->tabla12PorDefecto as $codigo => $filasCorregidas) {
            $lista = implode(', ', array_slice($filasCorregidas, 0, 15)) . (count($filasCorregidas) > 15 ? '…' : '');
            $this->advertencias[] = 'Tabla 12 vacía en ' . count($filasCorregidas) . " fila(s) ({$lista}): se tomó **{$codigo}** ({$nombres[$codigo]}).";
        }

        return [$datosCompra, $datosSalida];
    }
    /**
     * Procesa la entrada (Compra) de una fila de Excel si aplica.
     *
     * @param array $fila
     * @param \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $hoja
     * @param int $numFilaExcel
     * @param InsKardex $insumoKardex
     * @param Carbon $fechaPura
     * @param string $tipoOperacion
     * @return array
     * @throws Exception
     */
    private function procesarEntrada(array $fila, $hoja, int $numFilaExcel, InsKardex $insumoKardex, Carbon $fechaPura, string $tipoOperacion, bool $esPrimeraFila = false): array
    {
        $datosCompra = [];
        $entradaCantidad = (float) $hoja->getCell('F' . $numFilaExcel)->getCalculatedValue();
        $entradaCostoTotal = (float) $hoja->getCell('H' . $numFilaExcel)->getCalculatedValue();

        if ($entradaCantidad > 0 && $entradaCostoTotal > 0) {
            // Compra (Entrada)
            $tabla10 = trim((string) $fila[1]);
            $serie = trim((string) $fila[2]);
            $numero = trim((string) $fila[3]);

            // Tabla 12 olvidada: una entrada con costo es compra (2). La primera fila no se corrige: puede ser saldo inicial (16).
            if ($tipoOperacion === '' && !$esPrimeraFila) {
                $tipoOperacion = '2';
                $this->tabla12PorDefecto['2'][] = $numFilaExcel;
            }
            if ((int) $tipoOperacion !== 2) {
                throw new Exception("Fila **{$numFilaExcel}**: hay valores de compra, pero el tipo de operación (Tabla 12) no es **2**.");
            }

            $tipoCompraCodigo = $this->resolverTipoComprobante($tabla10, $serie, $numFilaExcel);

            $datosCompra[] = [
                'producto_id' => $insumoKardex->producto_id,
                'fecha_compra' => $fechaPura->format('Y-m-d'),
                'costo_por_kg' => $entradaCostoTotal / $entradaCantidad,
                'total' => $entradaCostoTotal,
                'stock' => $entradaCantidad,
                'tipo_compra_codigo' => $tipoCompraCodigo,
                'serie' => $serie,
                'numero' => $numero,
                'tabla12_tipo_operacion' => $tipoOperacion,
                'tipo_kardex' => $insumoKardex->tipo,
                'estado' => 1
            ];
        }

        return $datosCompra;
    }

    /**
     * Tipo de comprobante (Tabla 10) de una compra:
     * 1. El código de la columna, si es uno válido de la tabla 10 (no '00' Otros).
     * 2. Si está vacío, es 0 o no se reconoce: se deduce de la serie (B… = 03 boleta, F… = 01 factura).
     * 3. Si tampoco se puede deducir: error.
     */
    private function resolverTipoComprobante(string $tabla10, string $serie, int $numFilaExcel): string
    {
        $this->codigosTabla10 ??= DB::table('sunat_tabla10_tipo_comprobantes_pago')
            ->where('codigo', '<>', '00')
            ->pluck('codigo')
            ->all();

        $codigo = $tabla10 !== '' && is_numeric($tabla10) ? str_pad((string) (int) $tabla10, 2, '0', STR_PAD_LEFT) : $tabla10;
        $inicial = mb_strtoupper(mb_substr(trim($serie), 0, 1));
        $deducido = ['B' => ['03', 'boleta'], 'F' => ['01', 'factura']][$inicial] ?? null;

        if ($codigo !== '' && in_array($codigo, $this->codigosTabla10, true)) {
            // Código válido: se respeta, pero se avisa si contradice la serie (p. ej. 01 factura con serie B…)
            if ($deducido && $deducido[0] !== $codigo) {
                $this->advertencias[] = "Fila **{$numFilaExcel}**: tipo de comprobante **{$codigo}** con serie \"{$serie}\" "
                    . "(por la serie sería {$deducido[0]} {$deducido[1]}); se usa {$codigo}, revísalo.";
            }
            return $codigo;
        }
        if ($deducido) {
            // Se puede deducir: no bloquea, solo se avisa
            $this->advertencias[] = "Fila **{$numFilaExcel}**: tipo de comprobante (Tabla 10) "
                . ($tabla10 === '' ? 'vacío' : "\"{$tabla10}\" no válido")
                . "; se usa **{$deducido[0]}** ({$deducido[1]}) por la serie \"{$serie}\".";
            return $deducido[0];
        }

        throw new Exception("Fila **{$numFilaExcel}**: tipo de comprobante (Tabla 10) "
            . ($tabla10 === '' ? 'vacío' : "\"{$tabla10}\" no válido")
            . " y la serie \"{$serie}\" no permite deducirlo (B… = boleta 03, F… = factura 01).");
    }

    /** Lanza todas las observaciones de la hoja juntas (si hay). */
    private function lanzarObservaciones(string $hoja): void
    {
        if (!$this->observaciones) {
            return;
        }
        $total = count($this->observaciones);
        $lista = array_slice($this->observaciones, 0, self::MAX_OBSERVACIONES);
        $mensaje = "Se encontraron {$total} observación(es) en la hoja **{$hoja}**:\n- " . implode("\n- ", $lista)
            . ($total > self::MAX_OBSERVACIONES ? "\n- … y " . ($total - self::MAX_OBSERVACIONES) . ' más.' : '');
        $this->observaciones = [];

        throw new Exception($mensaje);
    }

    /**
     * Procesa la salida de producción de una fila de Excel si aplica.
     *
     * @param array $fila
     * @param \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $hoja
     * @param int $numFilaExcel
     * @param InsKardex $insumoKardex
     * @param Carbon $fechaPura
     * @param array $filtroCampos
     * @param string $tipoOperacion
     * @return array
     * @throws Exception
     */
    private function procesarSalida($hoja, int $numFilaExcel, InsKardex $insumoKardex, Carbon $fechaPura, array $filtroCampos, string $tipoOperacion, bool $esPrimeraFila = false): array
    {
        $datosSalida = [];
        $salidaCantidad = (float) $hoja->getCell('I' . $numFilaExcel)->getCalculatedValue();
        $salidaLoteNombre = trim($hoja->getCell('J' . $numFilaExcel)->getValue()); // J es la columna 9 (Columna Lote/Campo)

        if ($salidaCantidad > 0 && $salidaLoteNombre != '') {
            // Salida a Producción
            // Tabla 12 olvidada: toda salida es a campo (10), no se vende nada. La primera fila no se corrige.
            if ($tipoOperacion === '' && !$esPrimeraFila) {
                $tipoOperacion = '10';
                $this->tabla12PorDefecto['10'][] = $numFilaExcel;
            }
            if ((int) $tipoOperacion !== 10) {
                throw new Exception("Fila **{$numFilaExcel}**: hay valores de salida, pero el tipo de operación (Tabla 12) no es **10**.");
            }

            // Aplicar el filtro de alias de campo si existe
            $claveLote = mb_strtolower($salidaLoteNombre);
            $nombreCampoFinal = array_key_exists($claveLote, $filtroCampos) ? $filtroCampos[$claveLote] : $salidaLoteNombre;
            $maquinariaId = null;

            if (Producto::esCombustible($insumoKardex->producto_id)) {
                $maquinariaId = $this->obtenerMaquinariaId($nombreCampoFinal);
                $nombreCampoFinal = ''; // Si es combustible, el nombre del campo se limpia.
            }

            $datosSalida[] = [
                'producto_id' => $insumoKardex->producto_id,
                'campo_nombre' => $nombreCampoFinal,
                'cantidad' => $salidaCantidad,
                'fecha_reporte' => $fechaPura->format('Y-m-d'),
                'maquinaria_id' => $maquinariaId,
                'tipo_kardex' => $insumoKardex->tipo,
            ];
        }

        return $datosSalida;
    }

    /**
     * Busca el ID de maquinaria basado en el nombre o alias para productos combustible.
     *
     * @param string $nombreLote
     * @return int|null
     * @throws Exception
     */
    private function obtenerMaquinariaId(string $nombreLote): ?int
    {
        // Usar LOWER() en la base de datos para búsqueda *case-insensitive*
        $nombreLoteBajo = strtolower($nombreLote);

        $maquinaria = Maquinaria::where(DB::raw('LOWER(nombre) COLLATE utf8mb4_general_ci'), $nombreLoteBajo)
            ->orWhere(DB::raw('LOWER(alias_blanco) COLLATE utf8mb4_general_ci'), $nombreLoteBajo)
            ->first();

        if (!$maquinaria) {
            throw new Exception("No existe una Maquinaria con el nombre o alias: **" . $nombreLote . "**");
        }

        return $maquinaria->id;
    }
    private function comprobarSaldoInicial(array $filas): bool
    {
        if (!isset($filas[self::INDICE_INICIO_DATOS])) {
            return false;
        }
        $codigo = (int) $filas[self::INDICE_INICIO_DATOS][self::COLUMNA_TIPO_OPERACION];
        return $codigo === 16;
    }
}