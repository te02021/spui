<?php

declare(strict_types=1);

namespace SPUI\Service\Avisos;

use DateTimeImmutable;
use SPUI\Repository\AlertaEmergenciaRepository;

/**
 * Una alerta activa hace más de 12 horas y sin vencimiento (diciembre 2026,
 * etapa 6b-2, categoría «Alertas»): sigue interrumpiendo las pantallas hasta
 * que alguien la desactive, y es fácil olvidarse. Se cierra al desactivarla.
 */
final class AlertaLargaRevisor implements RevisorAvisos
{
    public const TIPO = 'alerta_larga';
    public const HORAS = 12;

    public function __construct(private readonly AlertaEmergenciaRepository $alertas)
    {
    }

    public function tipo(): string { return self::TIPO; }

    public function revisar(DateTimeImmutable $ahora): iterable
    {
        foreach ($this->alertas->findBy(['activa' => true]) as $a) {
            $desde = $a->getActivadaEn();
            if ($a->getExpiraEn() !== null || $desde === null || $ahora->getTimestamp() - $desde->getTimestamp() < self::HORAS * 3600) {
                continue;
            }
            $horas = intdiv($ahora->getTimestamp() - $desde->getTimestamp(), 3600);
            yield new AvisoDetectado(
                clave: self::TIPO . ':' . $a->getId() . ':' . $desde->getTimestamp(),
                categoria: 'alertas',
                nivel: 'atencion',
                titulo: 'La alerta «' . $a->getTitulo() . '» está activa hace ' . ($horas >= 48 ? intdiv($horas, 24) . ' días' : $horas . ' horas'),
                detalle: 'Se activó el ' . $desde->format('d/m') . ' a las ' . $desde->format('H:i') . ' y no tiene vencimiento: sigue interrumpiendo sus pantallas hasta que alguien la desactive.' . "\n"
                    . 'Si ya no hace falta, desactivala en Alertas.',
                ruta: 'spui_cms_alertas_index',
                rutaParametros: ['q' => $a->getTitulo()],
                entidadTipo: 'alerta',
                entidadId: $a->getId(),
            );
        }
    }
}
