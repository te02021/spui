<?php

declare(strict_types=1);

namespace SPUI\Service\Avisos;

use DateTimeImmutable;
use SPUI\Service\ReproductorAuthService;

/**
 * Pedidos de la API con una clave que no es válida, en la última hora. Si
 * alguno es la clave ANTERIOR de un reproductor (regenerada hace poco), se lo
 * nombra: no es un desconocido, es un equipo con la clave vieja.
 */
final class ClaveInvalidaRevisor implements RevisorAvisos
{
    public function __construct(private readonly ReproductorAuthService $auth)
    {
    }

    public function tipo(): string { return 'clave_invalida'; }

    public function revisar(DateTimeImmutable $ahora): iterable
    {
        $intentos = $this->auth->intentosFallidosUltimaHora();
        if ($intentos === []) {
            return;
        }
        $lineas = [];
        foreach (array_values(array_unique(array_filter(array_column($intentos, 'reproductor_clave_vieja')))) as $host) {
            $lineas[] = '«' . $host . '» usa la clave anterior: cargale la nueva en la Raspberry Pi y reiniciá el reproductor.';
        }
        $ips = array_values(array_unique(array_column(array_slice($intentos, -5), 'ip')));
        $lineas[] = 'Desde las direcciones: ' . implode(', ', $ips);
        $n = count($intentos);
        yield new AvisoDetectado(
            clave: $this->tipo(),
            categoria: 'seguridad',
            nivel: 'urgente',
            titulo: ($n === 1 ? '1 intento' : $n . ' intentos') . ' con una clave que no es válida, en la última hora',
            detalle: implode("\n", $lineas),
            ruta: 'spui_cms_reproductores_index',
        );
    }
}
