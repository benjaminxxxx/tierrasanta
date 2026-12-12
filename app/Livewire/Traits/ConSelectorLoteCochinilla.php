<?php

namespace App\Livewire\Traits;

use App\Services\Cochinilla\Lote\CochinillaLoteConsulta;

/**
 * Formularios de venteado y filtrado abiertos sin lote: arriba se elige campo y mes, se listan sus lotes y al elegir
 * uno el formulario queda con ese lote (igual que entrar desde Cochinilla → Ingresos → acciones del lote).
 * El componente define abrirConLote(int $ingresoId).
 */
trait ConSelectorLoteCochinilla
{
    public ?string $campoLote = null;
    /** 'Y-m' */
    public ?string $mesLote = null;

    abstract protected function abrirConLote(int $ingresoId): void;

    protected function reiniciarSelectorLote(): void
    {
        $this->campoLote = null;
        $this->mesLote = now()->format('Y-m');
    }

    public function elegirLote(int $ingresoId): void
    {
        $this->abrirConLote($ingresoId);
    }

    /** Lotes del campo y mes elegidos (vacío hasta elegir el campo). */
    public function lotesDelCampo(): array
    {
        if (!$this->campoLote || !preg_match('/^\d{4}-\d{2}$/', (string) $this->mesLote)) {
            return [];
        }
        return app(CochinillaLoteConsulta::class)->delCampoEnMes($this->campoLote, $this->mesLote);
    }
}
