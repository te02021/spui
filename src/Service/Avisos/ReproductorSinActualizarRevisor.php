<?php

declare(strict_types=1);

namespace SPUI\Service\Avisos;

use DateTimeImmutable;
use SPUI\Repository\ReproductorRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Un reproductor que da señal pero no actualiza su contenido (diciembre 2026,
 * etapa 6b-1): el heartbeat llega, el sync no. La Pi muestra lo que tenía
 * guardado y no recibe los cambios. Un solo aviso para «no sincroniza hace
 * más del doble de su intervalo» y «usa la caché con el servidor prendido»,
 * que desde el servidor son lo mismo (decisión de Mateo, 22/12/2026).
 * Desconectado no cuenta: de eso avisa ReproductorDesconectadoRevisor.
 */
final class ReproductorSinActualizarRevisor implements RevisorAvisos
{
    use DatosReproductorTrait;

    public const TIPO = 'reproductor_sin_actualizar';

    public function __construct(
        private readonly ReproductorRepository $reproductores,
        #[Autowire('%env(int:default:spui_umbral_conexion_default:SPUI_UMBRAL_CONEXION_SEG)%')]
        private readonly int $umbralConexionSeg,
    ) {
    }

    public function tipo(): string { return self::TIPO; }

    public function revisar(DateTimeImmutable $ahora): iterable
    {
        foreach ($this->reproductores->findAll() as $r) {
            $hb = $r->getUltimoHeartbeat();
            if ($hb === null || $ahora->getTimestamp() - $hb->getTimestamp() > $this->umbralConexionSeg) {
                continue;
            }
            $limiteSeg = 2 * $r->getIntervaloSyncMin() * 60;
            $sync = $r->getUltimoSync();
            $desde = $sync ?? $r->getCreadoEn();
            if ($desde === null || $ahora->getTimestamp() - $desde->getTimestamp() <= $limiteSeg) {
                continue;
            }
            yield new AvisoDetectado(
                clave: self::TIPO . ':' . $r->getId(),
                categoria: 'conexion',
                nivel: 'atencion',
                titulo: '«' . $r->getHostname() . '» da señal pero no actualiza su contenido',
                detalle: ($sync !== null
                        ? 'Última actualización a las ' . $sync->format('H:i') . ' del ' . $sync->format('d/m')
                        : 'Nunca actualizó su contenido')
                    . ' · ' . self::pantallasDe($r) . "\n"
                    . ($sync !== null ? 'Muestra lo que tenía guardado y no recibe los cambios. ' : 'No tiene nada para mostrar. ')
                    . 'Puede ser la red entre la Pi y el servidor, o un error del servidor: mirá su Historial.',
                ruta: 'spui_cms_reproductores_historial',
                rutaParametros: ['id' => $r->getId()],
                entidadTipo: 'reproductor',
                entidadId: $r->getId(),
                edificioId: self::edificioDe($r),
            );
        }
    }
}
