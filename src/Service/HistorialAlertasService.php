<?php

declare(strict_types=1);

namespace SPUI\Service;

use DateTimeImmutable;
use Doctrine\Persistence\ManagerRegistry;
use SPUI\Entity\ActivacionAlerta;
use SPUI\Entity\AlertaEmergencia;
use SPUI\Repository\ActivacionAlertaRepository;

/**
 * La historia de cada alerta (diciembre 2026, etapa 9): cuándo se activó,
 * quién, cuándo terminó y cómo, para el reporte semanal. La anotan los tres
 * lugares donde una alerta empieza o termina: Activar y Desactivar del panel
 * (AlertaCmsController) y el mantenimiento, que desactiva las vencidas. No
 * hace flush: va en el de quien llama.
 */
final class HistorialAlertasService
{
    public function __construct(
        private readonly ManagerRegistry $doctrine,
        private readonly ActivacionAlertaRepository $repo,
    ) {
    }

    public function activada(AlertaEmergencia $alerta, ?string $quien): void
    {
        // Si quedó una abierta (una activación anterior que no se cerró), se cierra.
        $this->repo->abiertaDe($alerta)?->terminar(new DateTimeImmutable(), ActivacionAlerta::DESACTIVADA);
        $this->doctrine->getManager('SPUI')->persist(new ActivacionAlerta($alerta, $alerta->getActivadaEn() ?? new DateTimeImmutable(), $quien));
    }

    /** @param string $como ActivacionAlerta::DESACTIVADA o ::VENCIO */
    public function terminada(AlertaEmergencia $alerta, string $como, ?DateTimeImmutable $en = null): void
    {
        $this->repo->abiertaDe($alerta)?->terminar($en ?? new DateTimeImmutable(), $como);
    }
}
