<?php

namespace App\Repository;

use App\Entity\Connector;
use App\Entity\Domain;
use App\Entity\DomainPurchaseSuccess;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<DomainPurchaseSuccess>
 */
class DomainPurchaseSuccessRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DomainPurchaseSuccess::class);
    }

    public function hasPurchaseSince(Domain $domain, Connector $connector, \DateTimeImmutable $since): bool
    {
        return $this->createQueryBuilder('p')
            ->select('COUNT(p.id)')
            ->where('p.domain = :domain')
            ->andWhere('p.connector = :connector')
            ->andWhere('p.domainOrderedAt >= :since')
            ->setParameter('domain', $domain)
            ->setParameter('connector', $connector)
            ->setParameter('since', $since)
            ->getQuery()->getSingleScalarResult() > 0;
    }
}
