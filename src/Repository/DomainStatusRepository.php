<?php

namespace App\Repository;

use App\Entity\Domain;
use App\Entity\DomainStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<DomainStatus>
 */
class DomainStatusRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DomainStatus::class);
    }

    public function findNewDomainStatus(Domain $domain, \DateTimeImmutable $updatedAt): ?DomainStatus
    {
        return $this->createQueryBuilder('ds')
            ->select()
            ->where('ds.domain = :domain')
            ->andWhere('ds.date = :date')
            ->orderBy('ds.createdAt', 'DESC')
            ->setParameter('domain', $domain)
            ->setParameter('date', $updatedAt)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
