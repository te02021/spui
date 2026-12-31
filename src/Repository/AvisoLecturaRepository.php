<?php

declare(strict_types=1);

namespace SPUI\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use SPUI\Entity\AvisoLectura;

/** @extends ServiceEntityRepository<AvisoLectura> */
class AvisoLecturaRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AvisoLectura::class);
    }

    /**
     * De estos avisos, cuáles leyó el usuario.
     *
     * @param list<int> $avisoIds
     * @return array<int, true> por id de aviso
     */
    public function leidosPor(int $usuarioId, array $avisoIds): array
    {
        if ($avisoIds === []) {
            return [];
        }
        $ids = $this->createQueryBuilder('l')
            ->select('IDENTITY(l.aviso) AS aviso')
            ->where('l.usuarioId = :u')
            ->andWhere('l.aviso IN (:ids)')
            ->setParameter('u', $usuarioId)
            ->setParameter('ids', $avisoIds)
            ->getQuery()
            ->getSingleColumnResult();
        return array_fill_keys(array_map('intval', $ids), true);
    }

    /**
     * Marca como leídos los que falten, sin repetir (la tabla tiene la clave
     * única aviso + usuario): INSERT IGNORE aguanta dos pestañas a la vez.
     *
     * @param list<int> $avisoIds
     */
    public function marcar(int $usuarioId, array $avisoIds): int
    {
        if ($avisoIds === []) {
            return 0;
        }
        $con = $this->getEntityManager()->getConnection();
        $ahora = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $n = 0;
        foreach ($avisoIds as $id) {
            $n += $con->executeStatement(
                'INSERT IGNORE INTO aviso_lectura (aviso_id, usuario_id, leido_en) VALUES (?, ?, ?)',
                [(int) $id, $usuarioId, $ahora],
            );
        }
        return $n;
    }
}
