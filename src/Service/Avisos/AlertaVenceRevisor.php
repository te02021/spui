<?php

declare(strict_types=1);

namespace SPUI\Service\Avisos;

use DateTimeImmutable;
use SPUI\Repository\AlertaEmergenciaRepository;

/**
 * Una alerta activa que vence en menos de una hora (diciembre 2026, etapa
 * 6b-2, categoría «Alertas», informativo): por si tiene que seguir. Se cierra
 * al vencer, al desactivarla o al cambiarle el vencimiento.
 */
final class AlertaVenceRevisor implements RevisorAvisos
{
    public const TIPO = 'alerta_vence';

    public function __construct(private readonly AlertaEmergenciaRepository $alertas)
    {
    }

    public function tipo(): string { return self::TIPO; }

    public function revisar(DateTimeImmutable $ahora): iterable
    {
        foreach ($this->alertas->findBy(['activa' => true]) as $a) {
            $vence = $a->getExpiraEn();
            if ($vence === null || $vence <= $ahora || $vence > $ahora->modify('+1 hour')) {
                continue;
            }
            yield new AvisoDetectado(
                clave: self::TIPO . ':' . $a->getId() . ':' . $vence->getTimestamp(),
                categoria: 'alertas',
                nivel: 'informativo',
                titulo: 'La alerta «' . $a->getTitulo() . '» termina a las ' . $vence->format('H:i'),
                detalle: 'Después, sus pantallas vuelven a lo que estaban mostrando.' . "\n"
                    . 'Si tiene que seguir, cambiale el vencimiento en Alertas.',
                ruta: 'spui_cms_alertas_index',
                rutaParametros: ['q' => $a->getTitulo()],
                entidadTipo: 'alerta',
                entidadId: $a->getId(),
            );
        }
    }
}
