<?php

declare(strict_types=1);

namespace SPUI\Service\Avisos;

use DateTimeImmutable;
use SPUI\Entity\Pantalla;
use SPUI\Entity\Programacion;
use SPUI\Repository\PantallaRepository;
use SPUI\Repository\ProgramacionRepository;

/**
 * Una regla de Programación activa y sin terminar que no llega a ninguna
 * pantalla activa (diciembre 2026, etapa 6b-1): apunta a una pantalla
 * inactiva, a una ubicación o un edificio sin pantallas activas. No se ve en
 * ningún lado, y quien la cargó cree que sí.
 */
final class ReglaSinPantallasRevisor implements RevisorAvisos
{
    use DatosPantallaTrait;

    public const TIPO = 'regla_sin_pantallas';

    public function __construct(
        private readonly ProgramacionRepository $programaciones,
        private readonly PantallaRepository $pantallas,
    ) {
    }

    public function tipo(): string { return self::TIPO; }

    public function revisar(DateTimeImmutable $ahora): iterable
    {
        $todas = null;
        foreach ($this->programaciones->findAll() as $r) {
            if (!self::reglaEnJuego($r, $ahora)) {
                continue;
            }
            $alcance = $this->pantallasDe($r, $todas);
            if (array_filter($alcance, static fn(Pantalla $p) => $p->isActiva()) !== []) {
                continue;
            }
            $playlist = $r->getPlaylist()?->getNombre();
            $n = count($alcance);
            yield new AvisoDetectado(
                clave: self::TIPO . ':' . $r->getId(),
                categoria: 'programacion',
                nivel: 'atencion',
                titulo: 'Una regla ' . ($playlist !== null ? 'de «' . $playlist . '» ' : '') . 'no llega a ninguna pantalla',
                detalle: 'Es para ' . self::alcanceDe($r) . ', ' . match (true) {
                        $n === 0 => 'que no tiene pantallas.',
                        $n === 1 && $r->getPantalla() !== null => 'que está inactiva.',
                        $n === 1 => 'y su única pantalla está inactiva.',
                        default => 'y sus ' . $n . ' pantallas están inactivas.',
                    } . "\n"
                    . 'No se muestra en ningún lado: cambiá su alcance o activá una pantalla.',
                ruta: 'spui_cms_programacion_index',
                rutaParametros: $playlist !== null ? ['q' => $playlist] : [],
                entidadTipo: 'programacion',
                entidadId: $r->getId(),
                edificioId: self::edificioDeRegla($r),
            );
        }
    }

    /**
     * Las pantallas a las que apunta, con el mismo criterio que
     * ProgramacionRepository::findVigentesParaPantalla() (en el otro sentido).
     *
     * @param Pantalla[]|null $todas se cargan una vez, para las reglas de todas
     * @return Pantalla[]
     */
    private function pantallasDe(Programacion $r, ?array &$todas): array
    {
        if ($r->getPantalla() !== null) {
            return [$r->getPantalla()];
        }
        if ($r->getUbicacion() !== null) {
            return $r->getUbicacion()->getPantallas()->toArray();
        }
        if ($r->getEdificio() !== null) {
            $out = [];
            foreach ($r->getEdificio()->getUbicaciones() as $u) {
                array_push($out, ...$u->getPantallas()->toArray());
            }
            return $out;
        }
        return $todas ??= $this->pantallas->findAll();
    }
}
