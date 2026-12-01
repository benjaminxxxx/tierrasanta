<?php

namespace App\Livewire\Campania;

use App\Constants\Permisos;
use App\Exceptions\SiembraYaRegistrada;
use App\Models\CampoCampania;
use App\Services\Campania\Sector\CampaniaSectorConsulta;
use App\Services\Campania\Sector\CampaniaSectorReglas;
use App\Services\Campania\SectorConflicto\CampaniaSectorConflictoConsulta;
use App\Services\Campania\SectorConflicto\CampaniaSectorConflictoProceso;
use Illuminate\Support\Carbon;
use Jantinnerezo\LivewireAlert\LivewireAlert;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Panel "La labor no corresponde a la etapa del campo" (DESIGN.md). Se abre al guardar horas de planilla o cuadrilla
 * (trait ConActividadesCampo, evento `resolverEtapas`): muestra cómo está la campaña, pregunta qué pasa en el campo y
 * corrige el mapa. Los conflictos se resuelven uno por uno; al terminar avisa con `etapasResueltas` (origen) y la
 * pantalla vuelve a guardar las horas, que siguen en ella. Cerrar el panel no guarda nada.
 */
class CampaniaResolverEtapaComponent extends Component
{
    use LivewireAlert, \App\Traits\HandlesAlerts;

    public bool $mostrar = false;
    /** Pantalla que espera para guardar */
    #[Locked]
    public string $origen = '';
    /** Conflictos por resolver (CampaniaSectorRevision::revisar); se atiende el primero */
    #[Locked]
    public array $conflictos = [];
    #[Locked]
    public int $total = 0;

    /** Respuesta (CampaniaSectorConflictoProceso::proponer) */
    public array $respuesta = [];
    /** La fecha de siembra ya existe como plantación: se confirma antes de guardar */
    public ?string $siembraExistenteMensaje = null;

    private function autorizar(): void
    {
        abort_unless(auth()->user()?->canAny([Permisos::PLANILLA_ACTIVIDAD_GESTIONAR, Permisos::CUADRILLA_DIARIO_GESTIONAR]), 403);
    }

    private function puedeEditarMapa(): bool
    {
        return (bool) auth()->user()?->canAny([Permisos::CAMPAÑA_GESTIONAR, Permisos::CAMPAÑA_POR_CAMPO_GESTIONAR]);
    }

    #[On('resolverEtapas')]
    public function abrir(array $conflictos, string $origen): void
    {
        try {
            $this->autorizar();
            // Viene del navegador: solo lo necesario y con su forma
            $this->conflictos = collect($conflictos)->filter(fn($c) => is_array($c) && isset(CampaniaSectorReglas::FAMILIAS[$c['familia'] ?? '']))
                ->map(fn($c) => [
                    'campania_id' => (int) ($c['campania_id'] ?? 0),
                    'fecha' => Carbon::parse($c['fecha'])->toDateString(),
                    'familia' => $c['familia'],
                    'labores' => array_map('strval', array_values((array) ($c['labores'] ?? []))),
                    'del_dia' => array_map('strval', array_intersect_key((array) ($c['del_dia'] ?? []), CampaniaSectorReglas::FAMILIAS)),
                    'mismo_dia' => (bool) ($c['mismo_dia'] ?? false),
                ])->values()->all();
            $this->origen = $origen;
            $this->total = count($this->conflictos);
            $this->preparar();
            $this->mostrar = $this->total > 0;
        } catch (\Throwable $e) {
            $this->errorAlert($e);
        }
    }

    private function campania(): CampoCampania
    {
        return CampoCampania::findOrFail($this->conflictos[0]['campania_id']);
    }

    /** Respuesta en blanco del conflicto actual: la persona elige (no hay opción marcada), con las fechas sugeridas. */
    private function preparar(): void
    {
        $this->siembraExistenteMensaje = null;
        $this->respuesta = [];
        if ($this->conflictos) {
            $siembras = app(CampaniaSectorConflictoConsulta::class)->datos($this->campania(), $this->conflictos[0])['siembras'];
            $this->respuesta = ['opcion' => '', 'sector_id' => count($siembras) === 1 ? $siembras[0]['id'] : '', 'fechas' => [],
                'hileras' => '', 'extremo' => 'ultimas', 'siembra_parte' => '', 'siembra_resto' => ''];
            $this->sugerir($siembras);
        }
    }

    /** Al elegir la opción o la siembra se vuelven a sugerir sus fechas. */
    public function updatedRespuesta($valor, $clave): void
    {
        $this->siembraExistenteMensaje = null;
        if (in_array($clave, ['opcion', 'sector_id'], true) && $this->conflictos) {
            $this->sugerir(app(CampaniaSectorConflictoConsulta::class)->datos($this->campania(), $this->conflictos[0])['siembras']);
        }
    }

    private function sugerir(array $siembras): void
    {
        $s = collect($siembras)->firstWhere('id', (int) $this->respuesta['sector_id']);
        $this->respuesta['siembra_resto'] = $s['fecha_siembra'] ?? '';
        // Las fechas registradas son de todo el campo: no se sugieren para unas hileras
        $this->respuesta['fechas'] = $s && $this->respuesta['opcion'] === 'pasa'
            ? collect($s['faltantes'])->mapWithKeys(fn($f) => [$f['etapa'] => $f['sugerida'] ?? ''])->all() : [];
    }

    /** Corrige el mapa con lo elegido y pasa al siguiente conflicto (o guarda las horas). */
    public function aplicar(bool $unir = false): void
    {
        try {
            $this->autorizar();
            if (!$this->conflictos) {
                return;
            }
            $unir = $unir && $this->siembraExistenteMensaje !== null;
            $this->siembraExistenteMensaje = null;
            app(CampaniaSectorConflictoProceso::class)->aplicar($this->campania(), $this->conflictos[0], $this->respuesta, $unir);
            $this->siguiente();
        } catch (SiembraYaRegistrada $e) {
            $this->siembraExistenteMensaje = $e->getMessage();
        } catch (\Throwable $e) {
            $this->errorAlert($e);
        }
    }

    public function noEsSiembraExistente(): void
    {
        $this->siembraExistenteMensaje = null;
    }

    private function siguiente(): void
    {
        array_shift($this->conflictos);
        $this->preparar();
        if (!$this->conflictos) {
            $this->mostrar = false;
            $this->dispatch('etapasResueltas', origen: $this->origen);
        }
    }

    public function abrirMapa(): void
    {
        abort_unless($this->puedeEditarMapa(), 403);
        $this->dispatch('verMapaEtapas', campaniaId: $this->conflictos[0]['campania_id'], editar: true, fecha: $this->conflictos[0]['fecha']);
    }

    /** Se guardó el mapa completo: si con eso la labor ya cabe, sigue; si no, el panel muestra cómo quedó. */
    #[On('campaniaInsertada')]
    public function mapaCorregido(): void
    {
        if (!$this->mostrar || !$this->conflictos) {
            return;
        }
        try {
            if (app(CampaniaSectorConflictoConsulta::class)->resuelto($this->campania(), $this->conflictos[0])) {
                $this->siguiente();
                return;
            }
            $this->preparar();
            $this->alert('warning', 'El mapa se guardó, pero la labor todavía no corresponde a ninguna etapa de ese día.', ['timer' => 8000]);
        } catch (\Throwable $e) {
            $this->errorAlert($e);
        }
    }

    public function cerrar(): void
    {
        $this->reset();
    }

    public function render()
    {
        $vista = ['c' => null];
        if ($this->mostrar && $this->conflictos && ($c = CampoCampania::find($this->conflictos[0]['campania_id']))) {
            $conflicto = $this->conflictos[0];
            $consulta = app(CampaniaSectorConsulta::class);
            $sectores = $consulta->sectores($c);
            $hileras = CampaniaSectorConsulta::hilerasDelCampo($c->campo);
            $vista = [
                'c' => $c,
                'conflicto' => $conflicto,
                'hileras' => $hileras,
                'datos' => app(CampaniaSectorConflictoConsulta::class)->datos($c, $conflicto),
                'sectores' => $sectores,
                'dibujo' => $consulta->dibujo($c, $hileras, $sectores, $conflicto['fecha']),
                'propuesta' => null,
                'dibujoPropuesta' => null,
                'falta' => null,
                'puedeEditarMapa' => $this->puedeEditarMapa(),
            ];
            if ($this->respuesta['opcion'] ?? '') {
                try {
                    $vista['propuesta'] = app(CampaniaSectorConflictoProceso::class)->proponer($c, $conflicto, $this->respuesta);
                    $vista['dibujoPropuesta'] = $consulta->dibujo($c, $hileras, $vista['propuesta'], $conflicto['fecha']);
                } catch (\App\Exceptions\ErrorControlado $e) {
                    $vista['falta'] = $e->getMessage();
                }
            }
        }
        return view('livewire.campania.campania-resolver-etapa-component', $vista);
    }
}
