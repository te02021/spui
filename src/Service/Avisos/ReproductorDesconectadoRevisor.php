<?php

declare(strict_types=1);

namespace SPUI\Service\Avisos;

use DateTimeImmutable;
use SPUI\Entity\Pantalla;
use SPUI\Entity\Reproductor;
use SPUI\Repository\ProgramacionEnergeticaRepository;
use SPUI\Repository\ReproductorRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Un reproductor desconectado cuando su pantalla tendría que estar encendida.
 * Desconectado con el mismo criterio que el panel (SPUI_UMBRAL_CONEXION_SEG,
 * Reproductor::estadoCalculado): la campana y la tarjeta van juntas
 * (decisión de Mateo, 22/12/2026; el 21/12 eran 5 minutos y en la prueba se
 * notaba la diferencia). Además se revisa en el momento en que cambia la
 * conexión (ConexionPublisherService), no una vez por minuto. Una Pi apagada
 * fuera de su horario sigue sin avisar.
 */
final class ReproductorDesconectadoRevisor implements RevisorAvisos
{
    use DatosReproductorTrait;

    public const TIPO = 'reproductor_desconectado';

    public function __construct(
        private readonly ReproductorRepository $reproductores,
        private readonly ProgramacionEnergeticaRepository $energia,
        #[Autowire('%env(int:default:spui_umbral_conexion_default:SPUI_UMBRAL_CONEXION_SEG)%')]
        private readonly int $umbralConexionSeg,
    ) {
    }

    public function tipo(): string { return self::TIPO; }

    public function revisar(DateTimeImmutable $ahora): iterable
    {
        foreach ($this->reproductores->findAll() as $r) {
            $hb = $r->getUltimoHeartbeat();
            if ($hb === null || $ahora->getTimestamp() - $hb->getTimestamp() <= $this->umbralConexionSeg) {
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
