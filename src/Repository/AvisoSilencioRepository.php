<?php

declare(strict_types=1);

namespace SPUI\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use SPUI\Entity\Aviso;
use SPUI\Entity\AvisoSilencio;

/** @extends ServiceEntityRepository<AvisoSilencio> */
class AvisoSilencioRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AvisoSilencio::class);
    }

    /**
     * Los silencios de varios avisos, de a uno por aviso y del más viejo al más
     * nuevo: para las tarjetas de la página Avisos, en una sola consulta.
     *
     * @param list<Aviso> $avisos
     * @return array<int, list<AvisoSilencio>> id del aviso => sus silencios
     */
    public function dePorAviso(array $avisos): array
    {
        if ($avisos === []) {
            return [];
        }
        $porAviso = [];
        foreach ($this->createQueryBuilder('s')
            ->where('s.aviso IN (:avisos)')->setParameter('avisos', $avisos)
            ->orderBy('s.en', 'ASC')->addOrderBy('s.id', 'ASC')
            ->getQuery()->getResult() as $s) {
            $porAviso[$s->getAviso()->getId()][] = $s;
        }
        return $porAviso;
    }
}
