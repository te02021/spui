<?php

declare(strict_types=1);

namespace SPUI\Service;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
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
 *
 * Un edificio elegido no impide borrarlo (22/12/2026, también decisión de
 * Mateo): al leer las preferencias se descartan los que ya no existen, y si no
 * queda ninguno vale «Todos los edificios». Si no, quien eligió sólo ese
 * edificio dejaba de ver todos los avisos de edificios sin enterarse.
 */
final class PreferenciasService
{
    /**
     * Las categorías que hoy tienen avisos, en el orden de Aviso::CATEGORIAS:
     * sólo esas se ofrecen en la página (decisión del 22/12). La etapa 6b-1
     * sumó «Pantallas sin contenido», «Programación» y «Acciones remotas».
     */
    public const CATEGORIAS_CON_AVISOS = ['conexion', 'sin_contenido', 'rendimiento', 'problemas_pi', 'seguridad', 'sistema', 'programacion', 'contenidos', 'alertas', 'acciones'];

    public function __construct(
        private readonly PreferenciaNotificacionRepository $repo,
        private readonly ManagerRegistry $doctrine,
    ) {
    }

    /**
     * La del usuario, o una nueva con los valores por defecto (sin guardar),
     * sin los edificios que ya no existen. El descarte se guarda en el momento
     * (22/12/2026, decisión de Mateo): si quedaba en la base, una versión de
     * MySQL que reutiliza el número de un edificio borrado le cambiaría a ese
     * usuario el ámbito por un edificio nuevo que nunca eligió. Va con un
     * UPDATE propio, no con flush(), para no grabar de paso otra cosa que esté
     * a medio hacer en el mismo pedido.
     */
    public function paraUsuario(int $usuarioId): PreferenciaNotificacion
    {
        $p = $this->repo->deUsuario($usuarioId) ?? new PreferenciaNotificacion($usuarioId);
        $elegidos = $p->getAmbitoEdificios();
        if ($elegidos !== []) {
            $existen = array_map('intval', $this->doctrine->getConnection('spui')->fetchFirstColumn(
                'SELECT id FROM edificio WHERE id IN (?)', [$elegidos], [ArrayParameterType::INTEGER]));
            if (count($existen) !== count($elegidos)) {
                $p->setAmbitoEdificios(array_values(array_intersect($elegidos, $existen)));   // vacío: todos
                if ($p->getId() !== null) {
                    $this->doctrine->getConnection('spui')->executeStatement(
                        'UPDATE preferencia_notificacion SET ambito_edificios = ?, actualizado_en = ? WHERE id = ?',
                        [$p->todosLosEdificios() ? null : json_encode($p->getAmbitoEdificios()), $p->getActualizadoEn()->format('Y-m-d H:i:s'), $p->getId()]);
                }
            }
        }
        return $p;
    }

    public function visiblePara(Aviso $aviso, PreferenciaNotificacion $p): bool
    {
        if ($this->todaviaNo($aviso, $p) || !$p->verEnCampana($aviso->getCategoria())) {
            return false;
        }
        $edificio = $aviso->getEdificioId();
        return $edificio === null || $p->todosLosEdificios() || in_array($edificio, $p->getAmbitoEdificios(), true);
    }

    /**
     * Un «vence pronto» (etapa 6b-2) se abre con la anticipación más larga
     * que tenga alguien; cada usuario lo ve recién dentro de la suya. Lo que
     * ya venció se ve siempre.
     */
    public function todaviaNo(Aviso $aviso, PreferenciaNotificacion $p, ?DateTimeImmutable $ahora = null): bool
    {
        $vence = $aviso->getVenceEn();
        if ($vence === null) {
            return false;
        }
        $ahora ??= new DateTimeImmutable();
        return $vence > $ahora->modify('+' . $p->getAnticipacionDias() . ' days');
    }

    /** La anticipación más larga entre todos: con ella se abren los «vence pronto». Quien nunca guardó, 7 días. */
    public function anticipacionMaxima(): int
    {
        $max = (int) $this->doctrine->getConnection('spui')->fetchOne('SELECT MAX(anticipacion_dias) FROM preferencia_notificacion');
        return max(PreferenciaNotificacion::ANTICIPACION_DEFECTO, min(PreferenciaNotificacion::ANTICIPACION_MAXIMA, $max));
    }

    public function guardar(PreferenciaNotificacion $p): void
    {
        $em = $this->doctrine->getManager('SPUI');
        $em->persist($p);
        $em->flush();
    }
}
