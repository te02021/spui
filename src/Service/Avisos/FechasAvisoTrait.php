<?php

declare(strict_types=1);

namespace SPUI\Service\Avisos;

use DateTimeImmutable;

/**
 * Lo que comparten los avisos de vencimiento (diciembre 2026, etapa 6b-2):
 * en qué momento están y cómo se dice una fecha.
 */
trait FechasAvisoTrait
{
    /** Un «venció» se ve 7 días y se cierra solo (plan §3.1). */
    private static int $diasVencido = 7;

    /**
     * 'pronto' si vence dentro de la anticipación más larga de alguien,
     * 'vencio' si venció hace menos de 7 días, null si todavía no o ya pasó.
     */
    private static function momentoDe(DateTimeImmutable $vence, DateTimeImmutable $ahora, int $anticipacionDias): ?string
    {
        if ($vence <= $ahora) {
            return $ahora < $vence->modify('+' . self::$diasVencido . ' days') ? 'vencio' : null;
        }
        return $vence <= $ahora->modify('+' . $anticipacionDias . ' days') ? 'pronto' : null;
    }

    /** «el viernes 27/12» */
    private static function dia(DateTimeImmutable $d): string
    {
        $dias = [1 => 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado', 'domingo'];
        return 'el ' . $dias[(int) $d->format('N')] . ' ' . $d->format('d/m');
    }

    /** «el viernes 27/12 a las 18:00» */
    private static function diaYHora(DateTimeImmutable $d): string
    {
        return self::dia($d) . ' a las ' . $d->format('H:i');
    }
}
