<?php

declare(strict_types=1);

namespace SPUI\Service\Avisos;

use SPUI\Entity\Pantalla;
use SPUI\Entity\Programacion;
use SPUI\Service\PlaylistsEnUsoService;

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

    /** A qué apunta una regla, en palabras (PlaylistsEnUsoService::alcanceDe). */
    private static function alcanceDe(Programacion $r): string
    {
        return PlaylistsEnUsoService::alcanceDe($r);
    }

    private static function edificioDeRegla(Programacion $r): ?int
    {
        return PlaylistsEnUsoService::edificioDeRegla($r);
    }

    private static function reglaEnJuego(Programacion $r, \DateTimeImmutable $ahora): bool
    {
        return PlaylistsEnUsoService::reglaEnJuego($r, $ahora);
    }
}
