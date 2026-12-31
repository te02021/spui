<?php

declare(strict_types=1);

namespace SPUI\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use SPUI\Entity\Aviso;
use SPUI\Entity\PreferenciaNotificacion;

/** @extends ServiceEntityRepository<Aviso> */
class AvisoRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Aviso::class);
    }

    /**
     * Los abiertos, de todos los tipos o de algunos, por clave.
     *
     * @param list<string>|null $tipos
     * @return array<string, Aviso>
     */
    public function abiertosPorClave(?array $tipos = null): array
    {
        $qb = $this->createQueryBuilder('a')->where('a.cerradoEn IS NULL');
        if ($tipos !== null) {
            $qb->andWhere('a.tipo IN (:tipos)')->setParameter('tipos', $tipos);
        }
        $porClave = [];
        foreach ($qb->getQuery()->getResult() as $a) {
            $porClave[$a->getClave()] = $a;
        }
        return $porClave;
    }

    /**
     * Los que se cerraron desde esa fecha, del más nuevo al más viejo: «lo que
     * pasó» del reporte diario (etapa 8).
     *
     * @return list<Aviso>
     */
    public function abiertosDesde(\DateTimeImmutable $desde): array
    {
        return $this->createQueryBuilder('a')
            ->where('a.abiertoEn >= :desde')
            ->setParameter('desde', $desde)
            ->orderBy('a.abiertoEn', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /** @return list<Aviso> */
    public function cerradosDesde(\DateTimeImmutable $desde): array
    {
        return $this->createQueryBuilder('a')
            ->where('a.cerradoEn >= :desde')
            ->setParameter('desde', $desde)
            ->orderBy('a.cerradoEn', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Los abiertos y sin silenciar: lo que muestra la campana, urgentes primero
     * y después los más nuevos.
     *
     * @return list<Aviso>
     */
    public function visibles(): array
    {
        return $this->createQueryBuilder('a')
            ->where('a.cerradoEn IS NULL')
            ->andWhere('a.silenciadoEn IS NULL')
            ->addSelect("CASE WHEN a.nivel = 'urgente' THEN 0 WHEN a.nivel = 'atencion' THEN 1 ELSE 2 END AS HIDDEN orden")
            ->orderBy('orden', 'ASC')
            ->addOrderBy('a.abiertoEn', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Un número que sube cada vez que se abre o se cierra un aviso: el id más
     * alto más la cantidad de cerrados. Viaja en la señal MQTT y en el
     * contador, y la campana ignora una señal con el mismo número que ya vio.
     */
    public function version(): int
    {
        // Más los silencios puestos y quitados (etapa 6a): también cambian lo
        // que muestra la campana, y la cuenta sólo puede subir.
        $fila = $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT COALESCE(MAX(id), 0) AS ultimo, COALESCE(SUM(cerrado_en IS NOT NULL), 0) AS cerrados,
                    (SELECT COUNT(*) FROM aviso_silencio) AS silencios FROM aviso'
        );
        return (int) ($fila['ultimo'] ?? 0) + (int) ($fila['cerrados'] ?? 0) + (int) ($fila['silencios'] ?? 0);
    }

    /**
     * La historia de la página Avisos (etapa 6a): la consulta para
     * Paginador::paginarConsulta() con lo que eligió el usuario.
     *
     * El criterio usa las claves de los filtros de la página (no campos de la
     * entidad): estado (abiertos | cerrados | silenciados | todos), nivel,
     * categoria, edificio (un id, o «sin») y mio (las preferencias del que
     * mira: sus categorías y edificios, y lo que no es de ningún edificio, igual
     * que PreferenciasService::visiblePara()).
     *
     * @param array<string, mixed> $criterio
     */
    public function historia(array $criterio, string $q = '', ?PreferenciaNotificacion $mio = null): QueryBuilder
    {
        $qb = $this->createQueryBuilder('a');
        switch ($criterio['estado'] ?? 'abiertos') {
            case 'abiertos':
                $qb->andWhere('a.cerradoEn IS NULL AND a.silenciadoEn IS NULL');
                break;
            case 'silenciados':
                $qb->andWhere('a.cerradoEn IS NULL AND a.silenciadoEn IS NOT NULL');
                break;
            case 'cerrados':
                $qb->andWhere('a.cerradoEn IS NOT NULL');
                break;
        }
        if (isset($criterio['nivel'])) {
            $qb->andWhere('a.nivel = :nivel')->setParameter('nivel', $criterio['nivel']);
        }
        if (isset($criterio['categoria'])) {
            $qb->andWhere('a.categoria = :categoria')->setParameter('categoria', $criterio['categoria']);
        }
        if (isset($criterio['edificio'])) {
            $criterio['edificio'] === 'sin'
                ? $qb->andWhere('a.edificioId IS NULL')
                : $qb->andWhere('a.edificioId = :edificio')->setParameter('edificio', (int) $criterio['edificio']);
        }
        if (!empty($criterio['mio']) && $mio !== null) {
            $apagadas = array_values(array_filter(array_keys(Aviso::CATEGORIAS), static fn(string $c) => !$mio->verEnCampana($c)));
            if ($apagadas !== []) {
                $qb->andWhere('a.categoria NOT IN (:apagadas)')->setParameter('apagadas', $apagadas);
            }
            if (!$mio->todosLosEdificios()) {
                $qb->andWhere('(a.edificioId IS NULL OR a.edificioId IN (:mios))')->setParameter('mios', $mio->getAmbitoEdificios());
            }
            // Un «vence pronto» más lejos que su anticipación todavía no le toca (6b-2).
            $qb->andWhere('(a.venceEn IS NULL OR a.venceEn <= :limiteVence)')
                ->setParameter('limiteVence', new \DateTimeImmutable('+' . $mio->getAnticipacionDias() . ' days'));
        }
        if ($q !== '') {
            $qb->andWhere('(a.titulo LIKE :q OR a.detalle LIKE :q)')->setParameter('q', '%' . addcslashes($q, '%_\\') . '%');
        }
        // Lo abierto arriba (con «Todos»), y dentro, lo más nuevo primero.
        return $qb->addSelect('CASE WHEN a.cerradoEn IS NULL THEN 0 ELSE 1 END AS HIDDEN cerrado')
            ->orderBy('cerrado', 'ASC')
            ->addOrderBy('a.abiertoEn', 'DESC')
            ->addOrderBy('a.id', 'DESC');
    }

    /**
     * Para FiltroListado: cuántos hay con un criterio de historia().
     *
     * @return callable(array<string, mixed>): int
     */
    public function contadorHistoria(string $q, ?PreferenciaNotificacion $mio): callable
    {
        return fn(array $criterio): int => (int) $this->historia($criterio, $q, $mio)
            ->select('COUNT(a.id)')->resetDQLPart('orderBy')->getQuery()->getSingleScalarResult();
    }
}
