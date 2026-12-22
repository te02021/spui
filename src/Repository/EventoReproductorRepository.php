<?php

declare(strict_types=1);

namespace SPUI\Repository;

use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use SPUI\Entity\EventoReproductor;
use SPUI\Entity\Reproductor;

/** @extends ServiceEntityRepository<EventoReproductor> */
class EventoReproductorRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, EventoReproductor::class);
    }

    /**
     * De estos uid, los que ya están guardados para el reproductor: un lote
     * que la Pi vuelve a mandar porque no le llegó la respuesta.
     *
     * @param list<string> $uids
     * @return list<string>
     */
    public function uidsExistentes(Reproductor $reproductor, array $uids): array
    {
        if ($uids === []) {
            return [];
        }

        return array_column($this->createQueryBuilder('e')
            ->select('e.uid')
            ->where('e.reproductor = :r')
            ->andWhere('e.uid IN (:uids)')
            ->setParameter('r', $reproductor)
            ->setParameter('uids', $uids)
            ->getQuery()
            ->getScalarResult(), 'uid');
    }

    /**
     * Los eventos del Historial, más nuevos primero, con los filtros de la
     * página. Cada filtro en null no se aplica.
     */
    public function consulta(Reproductor $reproductor, ?DateTimeImmutable $desde, ?string $tipo = null, ?string $nivel = null, string $texto = ''): QueryBuilder
    {
        $qb = $this->createQueryBuilder('e')
            ->where('e.reproductor = :r')
            ->setParameter('r', $reproductor)
            ->orderBy('e.ocurridoEn', 'DESC')
            ->addOrderBy('e.id', 'DESC');
        if ($desde !== null) {
            $qb->andWhere('e.ocurridoEn >= :desde')->setParameter('desde', $desde);
        }
        if ($tipo !== null) {
            $qb->andWhere('e.tipo = :tipo')->setParameter('tipo', $tipo);
        }
        if ($nivel !== null) {
            $qb->andWhere('e.nivel = :nivel')->setParameter('nivel', $nivel);
        }
        if ($texto !== '') {
            $qb->andWhere('e.mensaje LIKE :q')->setParameter('q', '%' . addcslashes($texto, '%_\\') . '%');
        }

        return $qb;
    }

    /**
     * Cuántos hay de cada valor de un campo (tipo o nivel), con los demás
     * filtros aplicados: los números de los chips.
     *
     * @return array<string, int>
     */
    public function cuentas(QueryBuilder $consulta, string $campo): array
    {
        $qb = (clone $consulta)
            ->select("e.$campo AS valor, COUNT(e.id) AS n")
            ->resetDQLPart('orderBy')
            ->groupBy("e.$campo");

        $cuentas = [];
        foreach ($qb->getQuery()->getArrayResult() as $fila) {
            $cuentas[$fila['valor']] = (int) $fila['n'];
        }

        return $cuentas;
    }

    /**
     * Los de unos tipos entre dos momentos, del más viejo al más nuevo: para
     * el resumen de arriba del Historial.
     *
     * @param list<string> $tipos
     * @return list<EventoReproductor>
     */
    public function entre(Reproductor $reproductor, array $tipos, DateTimeImmutable $desde, DateTimeImmutable $hasta): array
    {
        return $this->createQueryBuilder('e')
            ->where('e.reproductor = :r')
            ->andWhere('e.tipo IN (:tipos)')
            ->andWhere('e.ocurridoEn >= :desde')
            ->andWhere('e.ocurridoEn <= :hasta')
            ->setParameter('r', $reproductor)
            ->setParameter('tipos', $tipos)
            ->setParameter('desde', $desde)
            ->setParameter('hasta', $hasta)
            ->orderBy('e.ocurridoEn', 'ASC')
            ->addOrderBy('e.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /** El último de un tipo antes de un momento (cómo estaba la conexión al empezar el período). */
    public function ultimoAntesDe(Reproductor $reproductor, string $tipo, DateTimeImmutable $momento): ?EventoReproductor
    {
        return $this->createQueryBuilder('e')
            ->where('e.reproductor = :r')
            ->andWhere('e.tipo = :tipo')
            ->andWhere('e.ocurridoEn < :momento')
            ->setParameter('r', $reproductor)
            ->setParameter('tipo', $tipo)
            ->setParameter('momento', $momento)
            ->orderBy('e.ocurridoEn', 'DESC')
            ->addOrderBy('e.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Cuándo llegó el último arranque de cada reproductor, por la hora del CMS
     * (recibidoEn: la de la Pi puede estar sin confirmar al arrancar). Para no
     * cerrar sus avisos mientras su diagnóstico todavía no está completo.
     *
     * @return array<int, DateTimeImmutable> por id de reproductor
     */
    public function ultimoArranquePorReproductor(): array
    {
        $filas = $this->createQueryBuilder('e')
            ->select('IDENTITY(e.reproductor) AS reproductor, MAX(e.recibidoEn) AS llegada')
            ->where("e.tipo = 'arranque'")
            ->groupBy('e.reproductor')
            ->getQuery()
            ->getArrayResult();
        $porId = [];
        foreach ($filas as $f) {
            $porId[(int) $f['reproductor']] = new DateTimeImmutable((string) $f['llegada']);
        }
        return $porId;
    }

    /**
     * Los arranques de todos los reproductores desde esa fecha (por la hora de
     * la Pi), con su reproductor, del más viejo al más nuevo. Para el aviso de
     * reinicios inesperados (diciembre 2026).
     *
     * @return list<EventoReproductor>
     */
    public function arranquesDesde(DateTimeImmutable $desde): array
    {
        return $this->createQueryBuilder('e')
            ->addSelect('r')
            ->join('e.reproductor', 'r')
            ->where("e.tipo = 'arranque'")
            ->andWhere('e.ocurridoEn >= :desde')
            ->setParameter('desde', $desde)
            ->orderBy('e.ocurridoEn', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /** Borra los anteriores a esa fecha (mantenimiento). Devuelve cuántos. */
    public function purgarAnterioresA(DateTimeImmutable $corte): int
    {
        return (int) $this->createQueryBuilder('e')
            ->delete()
            ->where('e.ocurridoEn < :corte')
            ->setParameter('corte', $corte)
            ->getQuery()
            ->execute();
    }
}
