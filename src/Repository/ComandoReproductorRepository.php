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
        // Por id, con el mismo criterio que ultimosDe(): el modal tiene que
        // mostrar el mismo pedido que el chip de la tarjeta.
        return $this->createQueryBuilder('c')
            ->where('c.reproductor = :r')
            ->setParameter('r', $reproductor)
            ->orderBy('c.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * El último pedido de cada reproductor, sin límite de tiempo, en una sola
     * consulta (para el chip de las tarjetas del listado). Sin límite porque
     * un resultado con problemas queda a la vista hasta que alguien toca
     * "Entendido" (20/12/2026); los ids crecen con cada pedido, así que el
     * mayor es el último.
     *
     * @param list<int> $ids
     * @return array<int, ComandoReproductor> por id de reproductor
     */
    public function ultimosDe(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $ultimosIds = $this->createQueryBuilder('c2')
            ->select('MAX(c2.id)')
            ->where('IDENTITY(c2.reproductor) IN (:ids)')
            ->groupBy('c2.reproductor')
            ->getDQL();
        $comandos = $this->createQueryBuilder('c')
            ->where('c.id IN (' . $ultimosIds . ')')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();

        $ultimos = [];
        foreach ($comandos as $c) {
            $ultimos[(int) $c->getReproductor()->getId()] = $c;
        }
        return $ultimos;
    }

    /**
     * Los que están en alguno de estos estados y se pidieron antes de $limite.
     *
     * @param list<string> $estados
     * @return list<ComandoReproductor>
     */
    public function pedidosAntesDe(array $estados, DateTimeImmutable $limite): array
    {
        return $this->createQueryBuilder('c')
            ->where('c.estado IN (:estados)')
            ->andWhere('c.pedidoEn < :limite')
            ->setParameter('estados', $estados)
            ->setParameter('limite', $limite)
            ->getQuery()
            ->getResult();
    }

    /**
     * Cuántos de los últimos pedidos a este reproductor fallaron seguidos
     * (sin confirmar, sin volver o sin poder hacerse), contando desde el último.
     */
    public function fallosSeguidos(Reproductor $reproductor): int
    {
        $ultimos = $this->createQueryBuilder('c')
            ->where('c.reproductor = :r')
            ->setParameter('r', $reproductor)
            ->orderBy('c.pedidoEn', 'DESC')
            ->addOrderBy('c.id', 'DESC')
            ->setMaxResults(10)
            ->getQuery()
            ->getResult();
        $n = 0;
        foreach ($ultimos as $c) {
            if (!$c->esFallo()) {
                break;
            }
            $n++;
        }
        return $n;
    }

    /** @return list<ComandoReproductor> los en estado "volvio" de este reproductor */
    public function volvieron(Reproductor $reproductor): array
    {
        return $this->findBy(['reproductor' => $reproductor, 'estado' => ComandoReproductor::VOLVIO]);
    }
}
