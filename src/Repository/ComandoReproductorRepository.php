<?php

declare(strict_types=1);

namespace SPUI\Repository;

use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use SPUI\Entity\ComandoReproductor;
use SPUI\Entity\Reproductor;

/** @extends ServiceEntityRepository<ComandoReproductor> */
class ComandoReproductorRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ComandoReproductor::class);
    }

    /** El último pedido a este reproductor, de cualquier tipo y estado. */
    public function ultimo(Reproductor $reproductor): ?ComandoReproductor
    {
        return $this->createQueryBuilder('c')
            ->where('c.reproductor = :r')
            ->setParameter('r', $reproductor)
            ->orderBy('c.pedidoEn', 'DESC')
            ->addOrderBy('c.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * El último de cada reproductor pedido desde $desde, en una sola consulta
     * (para las tarjetas del listado).
     *
     * @param list<int> $ids
     * @return array<int, ComandoReproductor> por id de reproductor
     */
    public function ultimosDesde(array $ids, DateTimeImmutable $desde): array
    {
        if ($ids === []) {
            return [];
        }
        $comandos = $this->createQueryBuilder('c')
            ->where('IDENTITY(c.reproductor) IN (:ids)')
            ->andWhere('c.pedidoEn >= :desde')
            ->setParameter('ids', $ids)
            ->setParameter('desde', $desde)
            ->orderBy('c.pedidoEn', 'ASC')
            ->addOrderBy('c.id', 'ASC')
            ->getQuery()
            ->getResult();

        $ultimos = [];
        foreach ($comandos as $c) {
            $ultimos[(int) $c->getReproductor()->getId()] = $c;   // el más nuevo pisa
        }
        return $ultimos;
    }

    /**
     * Los que todavía esperan algo de la Pi y se pidieron antes de $limite.
     *
     * @return list<ComandoReproductor>
     */
    public function enCursoPedidosAntesDe(DateTimeImmutable $limite): array
    {
        return $this->createQueryBuilder('c')
            ->where('c.estado IN (:estados)')
            ->andWhere('c.pedidoEn < :limite')
            ->setParameter('estados', ComandoReproductor::EN_CURSO)
            ->setParameter('limite', $limite)
            ->getQuery()
            ->getResult();
    }

    /** @return list<ComandoReproductor> los en estado "volvio" de este reproductor */
    public function volvieron(Reproductor $reproductor): array
    {
        return $this->findBy(['reproductor' => $reproductor, 'estado' => ComandoReproductor::VOLVIO]);
    }
}
