<?php

declare(strict_types=1);

namespace SPUI\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use SPUI\Entity\Aviso;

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
        $fila = $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT COALESCE(MAX(id), 0) AS ultimo, COALESCE(SUM(cerrado_en IS NOT NULL), 0) AS cerrados FROM aviso'
        );
        return (int) ($fila['ultimo'] ?? 0) + (int) ($fila['cerrados'] ?? 0);
    }
}
