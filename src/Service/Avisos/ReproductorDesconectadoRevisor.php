<?php

declare(strict_types=1);

namespace SPUI\Service\Avisos;

use DateTimeImmutable;
use SPUI\Entity\Pantalla;
use SPUI\Entity\Reproductor;
use SPUI\Repository\ProgramacionEnergeticaRepository;
use SPUI\Repository\ReproductorRepository;

/**
 * Un reproductor sin señal hace 5 minutos, cuando su pantalla tendría que
 * estar encendida. Más paciente que el estado del Dashboard (150 s): un corte
 * de Wi-Fi de dos minutos que se resuelve solo no merece un aviso urgente, y
 * una Pi apagada fuera de su horario tampoco (decisión de Mateo, 21/12/2026).
 */
final class ReproductorDesconectadoRevisor implements RevisorAvisos
{
    use DatosReproductorTrait;

    public const SIN_SENAL_SEG = 300;

    public function __construct(
        private readonly ReproductorRepository $reproductores,
        private readonly ProgramacionEnergeticaRepository $energia,
    ) {
    }

    public function tipo(): string { return 'reproductor_desconectado'; }

    public function revisar(DateTimeImmutable $ahora): iterable
    {
        foreach ($this->reproductores->findAll() as $r) {
            $hb = $r->getUltimoHeartbeat();
            if ($hb === null || $ahora->getTimestamp() - $hb->getTimestamp() < self::SIN_SENAL_SEG) {
                continue;
            }
            if (!$this->enHorario($r, $ahora)) {
                continue;
            }
            [$ruta, $param] = self::enlaceA($r);
            yield new AvisoDetectado(
                clave: $this->tipo() . ':' . $r->getId(),
                categoria: 'conexion',
                nivel: 'urgente',
                titulo: '«' . $r->getHostname() . '» está desconectado',
                detalle: 'Sin señal desde las ' . $hb->format('H:i') . ' del ' . $hb->format('d/m') . ' · ' . self::pantallasDe($r) . "\n"
                    . 'Revisá que esté encendido y con red: mientras tanto no recibe cambios.',
                ruta: $ruta,
                rutaParametros: $param,
                entidadTipo: 'reproductor',
                entidadId: $r->getId(),
                edificioId: self::edificioDe($r),
            );
        }
    }

    /**
     * Si alguna de sus pantallas activas tendría que estar encendida ahora,
     * con el mismo criterio que la Pi (pi-client/spui/energia.py): sin regla
     * para hoy, encendida; encendido igual a apagado, apagada todo el día.
     * Sin pantallas activas, no hay horario que lo excuse.
     */
    private function enHorario(Reproductor $r, DateTimeImmutable $ahora): bool
    {
        $activas = array_filter($r->getPantallas()->toArray(), static fn(Pantalla $p) => $p->isActiva());
        if ($activas === []) {
            return true;
        }
        $dia = (int) $ahora->format('N');
        $hora = $ahora->format('H:i');
        foreach ($activas as $p) {
            $regla = $this->energia->findByPantallaIndexadoPorDia($p)[$dia] ?? null;
            if ($regla === null) {
                return true;
            }
            $enciende = $regla->getHoraEncendido()?->format('H:i') ?? '00:00';
            $apaga = $regla->getHoraApagado()?->format('H:i') ?? '23:59';
            $encendida = $enciende <= $apaga
                ? $enciende <= $hora && $hora < $apaga
                : $hora >= $enciende || $hora < $apaga;
            if ($encendida) {
                return true;
            }
        }
        return false;
    }
}
