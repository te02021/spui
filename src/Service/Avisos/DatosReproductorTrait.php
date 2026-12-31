<?php

declare(strict_types=1);

namespace SPUI\Service\Avisos;

use SPUI\Entity\Reproductor;

/** Lo que comparten los revisores de reproductores: el edificio y el enlace. */
trait DatosReproductorTrait
{
    /** El edificio de su primera pantalla (para filtrar por ámbito), o null. */
    private static function edificioDe(Reproductor $r): ?int
    {
        foreach ($r->getPantallas() as $p) {
            return $p->getUbicacion()->getEdificio()->getId();
        }
        return null;
    }

    /** «Monitor Philips, Aula 3», o «Sin pantallas asignadas». */
    private static function pantallasDe(Reproductor $r): string
    {
        $nombres = [];
        foreach ($r->getPantallas() as $p) {
            $nombres[] = $p->getNombre();
        }
        return $nombres ? implode(', ', $nombres) : 'Sin pantallas asignadas';
    }

    /** @return array{0: string, 1: array<string, string>} el listado de Reproductores, buscándolo */
    private static function enlaceA(Reproductor $r): array
    {
        return ['spui_cms_reproductores_index', ['q' => $r->getHostname()]];
    }
}
