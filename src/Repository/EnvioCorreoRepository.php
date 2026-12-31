<?php

declare(strict_types=1);

namespace SPUI\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use SPUI\Entity\EnvioCorreo;

/** @extends ServiceEntityRepository<EnvioCorreo> */
class EnvioCorreoRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, EnvioCorreo::class);
    }

    public function de(int $usuarioId, string $tipo, string $clave): ?EnvioCorreo
    {
        return $this->findOneBy(['usuarioId' => $usuarioId, 'tipo' => $tipo, 'clave' => $clave]);
    }

    /** @return list<EnvioCorreo> los últimos, del más nuevo al más viejo (para el aviso de fallos) */
    public function ultimos(int $cuantos): array
    {
        return $this->createQueryBuilder('e')
            ->orderBy('e.actualizadoEn', 'DESC')
            ->addOrderBy('e.id', 'DESC')
            ->setMaxResults($cuantos)
            ->getQuery()
            ->getResult();
    }
}
