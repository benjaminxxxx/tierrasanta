<?php

namespace App\Livewire\Cochinilla;

use App\Models\CochinillaIngreso;
use App\Models\CochinillaVenteado;
use App\Services\Cochinilla\VenteadoServicio;
use App\Support\FormatoHelper;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Jantinnerezo\LivewireAlert\LivewireAlert;
use Livewire\Component;

class CochinillaVenteadoFormComponent extends Component
{
    use LivewireAlert, \App\Traits\HandlesAlerts, \App\Livewire\Traits\ConSelectorLoteCochinilla;
    public $mostrarFormulario = false;
    public $cochinillaIngreso;
    public $idTable;
    /** Al cambiar o borrar lo ya registrado: queda en la auditoría */
    public string $motivo = '';
    protected $listeners = ["agregarVenteado", "storeTableDataCochinillaIngresoVenteado"];
    public function mount()
    {
        $this->idTable = 'table_' . Str::random(10);
    }
    public function storeTableDataCochinillaIngresoVenteado($datos)
    {
        try {
            if (!is_array($datos)) {
                throw new \Exception("Datos inválidos para el registro de venteado.");
            }
            $servicio = app(VenteadoServicio::class);
            $loteManual = $this->cochinillaIngreso ? $this->cochinillaIngreso->lote : null;
            $ingresoId = $this->cochinillaIngreso ? $this->cochinillaIngreso->id : null;
            $conteo = $servicio->registrarVenteado($datos, $loteManual,$ingresoId, $this->motivo);
            $this->alert('success', $conteo ? 'Registro exitoso. Se procesaron ' . $conteo . ' filas.' : 'Venteado del lote eliminado. Quedó en la auditoría con tu nombre y el motivo.');
            if ($this->cochinillaIngreso) {
                $this->agregarVenteado($this->cochinillaIngreso->id);
            } else {
                $this->mostrarFormulario = false;
            }
            $this->dispatch('venteadoAgregado');

        } catch (\Throwable $e) {
            // El servicio lanzará excepciones si algo falla en la transacción
            $this->errorAlert($e, 'Error al guardar');
        }
    }
    /** Elegido en la lista de lotes del campo y mes: el formulario queda con ese lote. */
    protected function abrirConLote(int $ingresoId): void
    {
        $this->agregarVenteado($ingresoId);
    }

    public function agregarVenteado($ingresoId = null){
        $this->motivo = '';
        $this->resetErrorBag();
        if($ingresoId){
            $this->cochinillaIngreso = CochinillaIngreso::find($ingresoId);
            if ($this->cochinillaIngreso) {
                $venteados = $this->cochinillaIngreso->venteados->toArray();
                
                $this->dispatch('cargarDataVenteado', $venteados);
            }
        }else{
            $this->cochinillaIngreso = null;
            $this->reiniciarSelectorLote();
            $this->dispatch('cargarDataVenteado', []);
        }
        $this->mostrarFormulario = true;
    }
    public function render()
    {
        return view('livewire.cochinilla.cochinilla-venteado-form-component');
    }
}
