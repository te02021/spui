<?php

declare(strict_types=1);

namespace SPUI\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use SPUI\Entity\PreferenciaNotificacion;

/** @extends ServiceEntityRepository<PreferenciaNotificacion> */
class PreferenciaNotificacionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PreferenciaNotificacion::class);
    }

    public function deUsuario(int $usuarioId): ?PreferenciaNotificacion
    {
        return $this->findOneBy(['usuarioId' => $usuarioId]);
    }
}
