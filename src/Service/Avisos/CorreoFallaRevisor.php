<?php

declare(strict_types=1);

namespace SPUI\Service\Avisos;

use DateTimeImmutable;
use SPUI\Entity\EnvioCorreo;
use SPUI\Repository\EnvioCorreoRepository;

/**
 * No se pudieron enviar correos (diciembre 2026, etapa 8, «Sistema»): el
 * último envío falló sus 3 intentos, o los 3 últimos envíos fallaron. Se
 * cierra con el primer envío que sale bien. El detalle técnico va al log
 * (var/log/spui) y a envio_correo; acá, sólo qué hacer.
 */
final class CorreoFallaRevisor implements RevisorAvisos
{
    public const TIPO = 'correo_falla';

    public function __construct(private readonly EnvioCorreoRepository $envios)
    {
    }

    public function tipo(): string { return self::TIPO; }

    public function revisar(DateTimeImmutable $ahora): iterable
    {
        $ultimos = $this->envios->ultimos(3);
        if ($ultimos === [] || $ultimos[0]->fueEnviado()) {
            return;
        }
        $agotado = $ultimos[0]->getIntentos() >= EnvioCorreo::MAX_INTENTOS;
        $tresSeguidos = count($ultimos) === 3 && array_filter($ultimos, static fn(EnvioCorreo $e) => $e->fueEnviado()) === [];
        if (!$agotado && !$tresSeguidos) {
            return;
        }
        yield new AvisoDetectado(
            clave: self::TIPO,
            categoria: 'sistema',
            nivel: 'atencion',
            titulo: 'No se pudieron enviar los correos de avisos',
            detalle: 'El último intento fue el ' . $ultimos[0]->getActualizadoEn()->format('d/m') . ' a las ' . $ultimos[0]->getActualizadoEn()->format('H:i') . '.' . "\n"
                . 'Revisá la configuración del correo del servidor (MAILER_DSN) y el registro de SPUI (var/log/spui). Se cierra solo cuando un correo sale bien.',
            ruta: 'spui_cms_notificaciones',
        );
    }
}
