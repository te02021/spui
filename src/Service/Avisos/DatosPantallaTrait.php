<?php

declare(strict_types=1);

namespace SPUI\Service\Avisos;

use SPUI\Entity\Pantalla;
use SPUI\Entity\Programacion;

/**
 * Lo que comparten los revisores de pantallas, playlists y reglas (diciembre
 * 2026, etapa 6b-1): dónde está cada cosa, en palabras, y su edificio.
 */
trait DatosPantallaTrait
{
    /** «Edificio Central · Aula 3» (el mismo texto que el pie de la plantilla). */
    private static function lugarDe(Pantalla $p): string
    {
        $u = $p->getUbicacion();
        return implode(' · ', array_filter([$u->getEdificio()->getNombre(), $u->getSector()]));
    }

    private static function edificioDePantalla(Pantalla $p): ?int
    {
        return $p->getUbicacion()->getEdificio()->getId();
    }

    /** @return array{0: string, 1: array<string, string>} el listado de Pantallas, buscándola */
    private static function enlaceAPantalla(Pantalla $p): array
    {
        return ['spui_cms_pantallas_index', ['q' => $p->getNombre()]];
    }

    /** A qué apunta una regla, en palabras: «la pantalla «Aula 3»», «todas las pantallas»… */
    private static function alcanceDe(Programacion $r): string
    {
        if ($r->getPantalla() !== null) {
            return 'la pantalla «' . $r->getPantalla()->getNombre() . '»';
        }
        if ($r->getUbicacion() !== null) {
            $u = $r->getUbicacion();
            return 'la ubicación «' . implode(' · ', array_filter([$u->getEdificio()->getNombre(), $u->getSector()])) . '»';
        }
        if ($r->getEdificio() !== null) {
            return 'el edificio «' . $r->getEdificio()->getNombre() . '»';
        }
        return 'todas las pantallas';
    }

    /** El edificio al que apunta una regla, o null si es de todas. */
    private static function edificioDeRegla(Programacion $r): ?int
    {
        return $r->getPantalla()?->getUbicacion()->getEdificio()->getId()
            ?? $r->getUbicacion()?->getEdificio()->getId()
            ?? $r->getEdificio()?->getId();
    }

    /** Si una regla sigue en juego: activa y sin terminar (su fecha de fin no pasó). */
    private static function reglaEnJuego(Programacion $r, \DateTimeImmutable $ahora): bool
    {
        return $r->isActivo() && ($r->getFechaFin() === null || $r->getFechaFin()->format('Y-m-d') >= $ahora->format('Y-m-d'));
    }
}
