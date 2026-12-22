<?php

declare(strict_types=1);

namespace SPUI\Service;

use Doctrine\Persistence\ManagerRegistry;
use SPUI\Entity\Aviso;
use SPUI\Entity\PreferenciaNotificacion;
use SPUI\Repository\PreferenciaNotificacionRepository;

/**
 * Qué avisos ve cada usuario (diciembre 2026, etapa 5): la campana, su número y
 * «marcar todo como leído» pasan por acá.
 *
 * Un aviso se ve si su categoría está prendida para ese usuario y es de uno de
 * los edificios que eligió. Los avisos que no son de ningún edificio (tareas
 * automáticas detenidas, clave inválida, un reproductor sin pantallas) se ven
 * siempre: son del sistema entero (decisión de Mateo, 22/12/2026).
 */
final class PreferenciasService
{
    /** Las categorías que hoy tienen avisos: sólo esas se ofrecen en la página (decisión del 22/12). */
    public const CATEGORIAS_CON_AVISOS = ['conexion', 'rendimiento', 'problemas_pi', 'seguridad', 'sistema'];

    public function __construct(
        private readonly PreferenciaNotificacionRepository $repo,
        private readonly ManagerRegistry $doctrine,
    ) {
    }

    /** La del usuario, o una nueva con los valores por defecto (sin guardar). */
    public function paraUsuario(int $usuarioId): PreferenciaNotificacion
    {
        return $this->repo->deUsuario($usuarioId) ?? new PreferenciaNotificacion($usuarioId);
    }

    public function visiblePara(Aviso $aviso, PreferenciaNotificacion $p): bool
    {
        if (!$p->verEnCampana($aviso->getCategoria())) {
            return false;
        }
        $edificio = $aviso->getEdificioId();
        return $edificio === null || $p->todosLosEdificios() || in_array($edificio, $p->getAmbitoEdificios(), true);
    }

    public function guardar(PreferenciaNotificacion $p): void
    {
        $em = $this->doctrine->getManager('SPUI');
        $em->persist($p);
        $em->flush();
    }
}
