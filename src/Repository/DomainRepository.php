<?php

namespace App\Repository;

use App\Entity\Domain;
use App\Entity\Tld;
use App\Entity\User;
use App\Entity\Watchlist;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Domain>
 */
class DomainRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Domain::class);
    }

    public function getActiveDomainCountByTld(): array
    {
        return $this->createQueryBuilder('d')
            ->select('t.tld tld')
            ->join('d.tld', 't')
            ->addSelect('COUNT(d.ldhName) AS domain')
            ->addGroupBy('t.tld')
            ->where('d.deleted = FALSE')
            ->orderBy('domain', 'DESC')
            ->setMaxResults(5)
            ->getQuery()->getArrayResult();
    }

    public function setDomainDeletedIfTldIsDeleted()
    {
        return $this->createQueryBuilder('d')
            ->update()
            ->set('d.deleted', ':deleted')
            ->where('d.tld IN (SELECT t FROM '.Tld::class.' t WHERE t.deletedAt IS NOT NULL)')
            ->setParameter('deleted', true)
            ->getQuery()->execute();
    }

    /**
     * @return Domain[]
     */
    public function getMyTrackedDomains(User $user): array
    {
        return $this->findTrackedDomains('w.user = :value', $user, ['events', 'domainStatuses', 'domainPurchases']);
    }

    /**
     * @return Domain[] with everything needed to decide whether they must be updated
     */
    public function getWatchlistDomains(Watchlist $watchlist): array
    {
        return $this->findTrackedDomains('w = :value', $watchlist, ['events', 'domainStatuses']);
    }

    private function findTrackedDomains(string $condition, User|Watchlist $value, array $collections): array
    {
        $domains = [];

        // One query per collection: joining all of them at once would multiply the rows
        foreach ($collections as $collection) {
            $domains = $this->createQueryBuilder('d')
                ->addSelect('c')
                ->join('d.watchlists', 'w')
                ->leftJoin('d.'.$collection, 'c')
                ->where($condition)
                ->setParameter('value', $value)
                ->getQuery()
                ->getResult();
        }

        return $domains;
    }
}
