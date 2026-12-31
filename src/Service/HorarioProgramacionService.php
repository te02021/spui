<?php

declare(strict_types=1);

namespace SPUI\Service;

use DateTimeImmutable;
use SPUI\Entity\PlaylistItem;
use SPUI\Entity\Programacion;

/**
 * Cuándo rige una regla de Programación, en un solo lugar (15/12/2026).
 *
 * Lo usan el sync (qué regla vale ahora y cuándo es el próximo cambio, para que
 * la Pi vuelva a preguntar justo ahí) y el listado del CMS (si la regla está en
 * horario o no). Antes, la Pi sólo se enteraba de un cambio de horario en su
 * próximo sync periódico: una regla de 19:06 a 19:10 aparecía y se iba con
 * hasta 5 minutos de atraso, y el CMS la mostraba "Activa" aunque no estuviera
 * en pantalla.
 *
 * Las horas se comparan en minutos del día. Fin 00:00 = hasta la medianoche
 * ("Todo el día" se guarda 00:00 a 00:00, Programacion::esTodoElDia).
 */
final class HorarioProgramacionService
{
    public const INACTIVA    = 'inactiva';
    public const POR_EMPEZAR = 'por_empezar';
    public const VENCIDA     = 'vencida';
    public const EN_HORARIO  = 'en_horario';
    public const FUERA       = 'fuera_de_horario';

    /** [inicio, fin) de la regla en minutos del día, o null si le falta una hora. */
    public function rango(Programacion $prog): ?array
    {
        if ($prog->getHoraInicio() === null || $prog->getHoraFin() === null) {
            return null;
        }
        $inicio = $this->minutos($prog->getHoraInicio());
        $fin    = $this->minutos($prog->getHoraFin());

        return [$inicio, $fin === 0 ? 24 * 60 : $fin];
    }

    /** La regla está en horario en este momento (sin mirar si está activa ni sus fechas). */
    public function dentroDelHorario(Programacion $prog, DateTimeImmutable $ahora): bool
    {
        $rango = $this->rango($prog);
        if ($rango === null || !$prog->aplicaEl($ahora)) {
            return false;
        }
        $m = $this->minutos($ahora);

        return $m >= $rango[0] && $m < $rango[1];
    }

    /** Cómo está la regla en este momento, para el listado y el modal Ver. */
    public function estado(Programacion $prog, DateTimeImmutable $ahora): string
    {
        if (!$prog->isActivo()) {
            return self::INACTIVA;
        }
        $hoy = $ahora->format('Y-m-d');
        if ($prog->getFechaInicio() !== null && $prog->getFechaInicio()->format('Y-m-d') > $hoy) {
            return self::POR_EMPEZAR;
        }
        if ($prog->getFechaFin() !== null && $prog->getFechaFin()->format('Y-m-d') < $hoy) {
            return self::VENCIDA;
        }

        return $this->dentroDelHorario($prog, $ahora) ? self::EN_HORARIO : self::FUERA;
    }

    /**
     * Cuándo puede cambiar lo que corresponde mostrar: el próximo inicio o fin,
     * hoy, de alguna de estas reglas; el vencimiento de alguno de los ítems que
     * se están mostrando (un QR con "Vence el", diciembre 2026); o si no hay,
     * la medianoche (cambian el día de la semana y las fechas de vigencia, y
     * con ellas los cronogramas que empiezan o terminan).
     *
     * @param iterable<Programacion>  $progs las que rigen hoy (activas y vigentes)
     * @param iterable<PlaylistItem>  $items los de la playlist que va a mostrar la pantalla
     */
    public function proximoCambio(iterable $progs, DateTimeImmutable $ahora, iterable $items = []): DateTimeImmutable
    {
        $medianoche = $ahora->setTime(0, 0)->modify('+1 day');
        $proximo    = $medianoche;
        $m          = $this->minutos($ahora);

        foreach ($items as $item) {
            $vence = $item->getContenido()->visibleHasta();
            if ($vence !== null && $vence > $ahora && $vence < $proximo) {
                $proximo = $vence;
            }
        }

        foreach ($progs as $prog) {
            $rango = $this->rango($prog);
            if ($rango === null || !$prog->aplicaEl($ahora)) {
                continue;
            }
            foreach ($rango as $borde) {
                if ($borde > $m) {
                    $t = $ahora->setTime(0, 0)->modify('+' . $borde . ' minutes');
                    if ($t < $proximo) {
                        $proximo = $t;
                    }
                }
            }
        }

        return $proximo;
    }

    /** Segundos desde $ahora hasta $momento, como mínimo 1. */
    public function segundosHasta(DateTimeImmutable $momento, DateTimeImmutable $ahora): int
    {
        return max(1, $momento->getTimestamp() - $ahora->getTimestamp());
    }

    private function minutos(DateTimeImmutable $t): int
    {
        return (int) $t->format('H') * 60 + (int) $t->format('i');
    }
}
