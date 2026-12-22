<?php

declare(strict_types=1);

namespace SPUI\Service\Avisos;

use DateTimeImmutable;
use SPUI\Service\TelemetriaRollupService;

/**
 * Las tareas automáticas (mantenimiento y rollup, dentro de spui-telemetria)
 * no corren. Lo revisa el mismo proceso que se detiene, así que además lo
 * revisa el panel cuando lo pide un navegador (AvisosService::revisarSistema).
 */
final class TareasDetenidasRevisor implements RevisorAvisos
{
    public const TIPO = 'tareas_detenidas';

    public function __construct(private readonly TelemetriaRollupService $rollup)
    {
    }

    public function tipo(): string { return self::TIPO; }

    public function revisar(DateTimeImmutable $ahora): iterable
    {
        if (!$this->rollup->estaDesactualizado()) {
            return;
        }
        yield new AvisoDetectado(
            clave: $this->tipo(),
            categoria: 'sistema',
            nivel: 'urgente',
            titulo: 'Las tareas automáticas no están corriendo',
            detalle: "Hace más de dos horas que el servidor no marca los reproductores caídos, ni vence alertas, ni resume la telemetría.\n"
                . 'Pedile a quien administra el servidor que reinicie el servicio spui-telemetria.',
            ruta: 'spui_cms_dashboard',
        );
    }
}
