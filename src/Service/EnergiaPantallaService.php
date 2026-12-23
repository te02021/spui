<?php

declare(strict_types=1);

namespace SPUI\Service;

use DateTimeImmutable;
use SPUI\Entity\Pantalla;
use SPUI\Repository\ProgramacionEnergeticaRepository;

/**
 * Si una pantalla tendría que estar encendida ahora según su horario de
 * energía, con el mismo criterio que la Pi (pi-client/spui/energia.py): sin
 * regla para hoy, encendida; encendido igual a apagado, apagada todo el día;
 * un horario que cruza la medianoche (encender 20:00, apagar 02:00) también.
 *
 * Lo usan los avisos que sólo importan en horario de encendido (diciembre
 * 2026): un reproductor desconectado o una pantalla sin nada para mostrar
 * fuera de su horario no molestan a nadie.
 */
final class EnergiaPantallaService
{
    public function __construct(private readonly ProgramacionEnergeticaRepository $energia)
    {
    }

    public function encendida(Pantalla $pantalla, DateTimeImmutable $ahora): bool
    {
        $regla = $this->energia->findByPantallaIndexadoPorDia($pantalla)[(int) $ahora->format('N')] ?? null;
        if ($regla === null) {
            return true;
        }
        $hora = $ahora->format('H:i');
        $enciende = $regla->getHoraEncendido()?->format('H:i') ?? '00:00';
        $apaga = $regla->getHoraApagado()?->format('H:i') ?? '23:59';
        return $enciende <= $apaga
            ? $enciende <= $hora && $hora < $apaga
            : $hora >= $enciende || $hora < $apaga;
    }
}
