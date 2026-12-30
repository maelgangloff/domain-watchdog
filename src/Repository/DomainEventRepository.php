<?php

namespace App\Repository;

use App\Config\EventAction;
use App\Entity\Domain;
use App\Entity\DomainEvent;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<DomainEvent>
 */
class DomainEventRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DomainEvent::class);
    }

    public function findNewDomainEvents(Domain $domain, \DateTimeImmutable $updatedAt)
    {
        return $this->createQueryBuilder('de')
            ->select()
            ->where('de.domain = :domain')
            ->andWhere('de.date > :updatedAt')
            ->andWhere('de.date < :now')
            ->setParameter('domain', $domain)
            ->setParameter('updatedAt', $updatedAt)
            ->setParameter('now', new \DateTimeImmutable())
            ->getQuery()->getResult();
    }

    public function findLastDomainEventByEventAction(Domain $domain, EventAction $eventAction, bool $deleted): ?DomainEvent
    {
        return $this->createQueryBuilder('de')
            ->select()
            ->where('de.domain = :domain')
            ->andWhere('de.action = :action')
            ->andWhere('de.deleted = :deleted')
            ->orderBy('de.date', 'DESC')
            ->setParameter('deleted', $deleted)
            ->setParameter('domain', $domain)
            ->setParameter('action', $eventAction)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
