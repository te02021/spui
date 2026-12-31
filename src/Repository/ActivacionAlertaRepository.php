<?php

declare(strict_types=1);

namespace SPUI\Repository;

use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use SPUI\Entity\ActivacionAlerta;
use SPUI\Entity\AlertaEmergencia;

/** @extends ServiceEntityRepository<ActivacionAlerta> */
class ActivacionAlertaRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ActivacionAlerta::class);
    }

    /** La activación de esa alerta que todavía no terminó, si hay. */
    public function abiertaDe(AlertaEmergencia $alerta): ?ActivacionAlerta
    {
        return $this->findOneBy(['alerta' => $alerta, 'terminadaEn' => null], ['id' => 'DESC']);
    }

    /**
     * Las que estuvieron activas en algún momento del período, de la más vieja
     * a la más nueva: empezaron antes de que termine y no terminaron antes de
     * que empiece.
     *
     * @return list<ActivacionAlerta>
     */
    public function enElPeriodo(DateTimeImmutable $desde, DateTimeImmutable $hasta): array
    {
        return $this->createQueryBuilder('a')
            ->addSelect('al')
            ->join('a.alerta', 'al')
            ->where('a.activadaEn <= :hasta')
            ->andWhere('a.terminadaEn IS NULL OR a.terminadaEn >= :desde')
            ->setParameter('desde', $desde)
            ->setParameter('hasta', $hasta)
            ->orderBy('a.activadaEn', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
