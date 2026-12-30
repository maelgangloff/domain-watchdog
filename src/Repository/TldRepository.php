<?php

namespace App\Repository;

use App\Entity\Tld;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Tld>
 */
class TldRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Tld::class);
    }

    public function setAllTldAsDeleted()
    {
        return $this->createQueryBuilder('t')
            ->update()
            ->set('t.deletedAt', 'COALESCE(t.removalDate, CURRENT_TIMESTAMP())')
            ->where('t.tld != :dot')
            ->setParameter('dot', '.')
            ->getQuery()->execute();
    }
}
