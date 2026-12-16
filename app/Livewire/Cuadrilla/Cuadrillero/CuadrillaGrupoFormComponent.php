<?php

namespace App\Livewire\Cuadrilla\Cuadrillero;

use App\Models\CuaGrupo;
use App\Services\Cuadrilla\Grupo\CuadrillaGrupoReglas;
use App\Services\Cuadrilla\Grupo\CuadrillaGrupoCostoProceso;
use App\Services\Cuadrilla\GrupoServicio;
use Exception;
use Illuminate\Support\Facades\DB;
use Jantinnerezo\LivewireAlert\LivewireAlert;
use Livewire\Component;

class CuadrillaGrupoFormComponent extends Component
{
    use LivewireAlert, \App\Traits\HandlesAlerts;
    public $mostrarFormularioGrupoCuadrilla = false;
    public $grupoId;
    public $nombre;
    public $codigo;
    public $color;
    public $modalidad_pago = 'semanal';
    public $costo_dia_sugerido;
    public $costo_dia_maximo;

    // Aplicar el costo a los días ya registrados del grupo (el panel solo se copia al agregar el grupo a una semana)
    public bool $aplicarADias = true;
    public ?string $aplicarDesde = null;
    protected $listeners = ['registrarGrupo','editarGrupo'];

    public function registrarGrupo()
    {
        $this->resetErrorBag();
        $this->resetForm();
        $this->mostrarFormularioGrupoCuadrilla = true;
    }
    public function editarGrupo($codigo){
        $this->resetForm();        
        $grupo = CuaGrupo::where('codigo',$codigo)->first();
        if($grupo){
            $this->grupoId = $codigo;
            $this->nombre = $grupo->nombre;
            $this->codigo = $grupo->codigo;
            $this->color = $grupo->color;
            $this->modalidad_pago = $grupo->modalidad_pago;
            $this->costo_dia_sugerido = $grupo->costo_dia_sugerido;
            $this->costo_dia_maximo = $grupo->costo_dia_maximo;
            $this->aplicarDesde = CuadrillaGrupoCostoProceso::fechaSugerida($codigo);
            $this->aplicarADias = true;
            $this->mostrarFormularioGrupoCuadrilla = true;
        }else{
            $this->errorAlert('El grupo ha dejado de existir');
        }
    }
    public function registrar()
    {
        $this->validate([
            'nombre' => 'required|string|max:255',
            'codigo' => [
                'required',
                'string',
                'max:30',
                'regex:/^[a-zA-Z_][a-zA-Z0-9_]*$/', // Solo texto, no iniciar con número, permite solo guion bajo
            ],
            'color' => 'nullable|string|max:7', // Formato hexadecimal
            'modalidad_pago' => 'required|string|in:semanal,quincenal,mensual', // Valores específicos
            'costo_dia_sugerido' => 'required|numeric|min:0', // Número positivo
            'costo_dia_maximo' => 'nullable|numeric|gt:0',
        ], [
            'nombre.required' => 'El nombre es obligatorio',
            'codigo.required' => 'El código es obligatorio',
            'codigo.regex' => 'El código solo debe contener letras, números y guiones bajos, y no puede comenzar con un número',
            'modalidad_pago.required' => 'La modalidad de pago es obligatoria',
            'modalidad_pago.in' => 'La modalidad de pago no es válida',
            'costo_dia_sugerido.required' => 'El costo sugerido es obligatorio',
            'costo_dia_sugerido.numeric' => 'El costo debe ser un número',
            'costo_dia_maximo.gt' => 'El máximo debe ser mayor a 0 (o déjalo vacío)',
        ]);

        $data = [
            'nombre' => mb_strtoupper($this->nombre),
            'codigo' => $this->codigo ? mb_strtoupper($this->codigo):null,
            'color' => $this->color,
            'modalidad_pago' => $this->modalidad_pago,
            'costo_dia_sugerido' => $this->costo_dia_sugerido,
            'costo_dia_maximo' => $this->costo_dia_maximo === '' || $this->costo_dia_maximo === null ? null : $this->costo_dia_maximo,
        ];

        try {
            $aplicados = DB::transaction(function () use ($data) {
                GrupoServicio::guardarGrupo($data, $this->grupoId);
                if ($this->grupoId && $this->aplicarADias && $this->aplicarDesde && (float) $data['costo_dia_sugerido'] > 0) {
                    return CuadrillaGrupoCostoProceso::aplicar($data['codigo'], (float) $data['costo_dia_sugerido'], $this->aplicarDesde);
                }
                return 0;
            });
            $this->alert('success', ($this->grupoId ? 'Grupo actualizado' : 'Grupo registrado')
                . ($aplicados ? ". Costo aplicado a {$aplicados} día(s) ya registrados." : ''));
            $this->resetForm();
            $this->mostrarFormularioGrupoCuadrilla = false;
            $this->dispatch('grupoRegistrado', $data);
        } catch (\Throwable $e) {
            $this->errorAlert($e);
        }
    }
    /** Código según la modalidad (CM/CQ/CS) + la última palabra del nombre; si ya existe, le agrega 2, 3… */
    public function sugerirCodigo()
    {
        if (!trim((string) $this->nombre)) {
            $this->addError('nombre', 'Escribe primero el nombre del grupo para sugerir el código.');
            return;
        }
        $this->resetErrorBag(['nombre', 'codigo']);
        $existentes = CuaGrupo::withTrashed()->where('codigo', '!=', (string) $this->grupoId)->pluck('codigo')->all();
        $this->codigo = CuadrillaGrupoReglas::sugerirCodigo($this->nombre, $this->modalidad_pago, $existentes);
    }
    /** Qué días cambian si se aplica el costo (para el aviso del formulario). */
    public function resumenAplicar(): ?array
    {
        if (!$this->grupoId || !is_numeric($this->costo_dia_sugerido) || (float) $this->costo_dia_sugerido <= 0 || !$this->aplicarDesde) {
            return null;
        }
        $r = CuadrillaGrupoCostoProceso::resumen($this->grupoId, (float) $this->costo_dia_sugerido, $this->aplicarDesde);
        $antes = array_filter(CuadrillaGrupoCostoProceso::diasSinCosto($this->grupoId), fn($f) => $f < $this->aplicarDesde);
        $r['sin_costo_antes'] = count($antes);
        $r['primer_sin_costo'] = $antes ? min($antes) : null;
        return $r;
    }
    public function resetForm(){
        $this->reset(['grupoId','nombre','codigo','color','costo_dia_sugerido','costo_dia_maximo','aplicarDesde']);
        $this->aplicarADias = true;
        $this->modalidad_pago = 'semanal';
    }
    public function render()
    {
        return view('livewire.cuadrilla.cuadrillero.cuadrilla-grupo-form-component');
    }
}
