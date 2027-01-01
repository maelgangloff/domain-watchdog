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

    /**
     * A registry may publish an event after the update that follows its date, so the events added since $lastEventId are also new.
     *
     * @return DomainEvent[]
     */
    public function findNewDomainEvents(Domain $domain, \DateTimeImmutable $updatedAt, ?int $lastEventId): array
    {
        $qb = $this->createQueryBuilder('de')
            ->select()
            ->where('de.domain = :domain')
            ->andWhere('de.deleted = false')
            ->andWhere(null === $lastEventId ? 'de.date > :updatedAt' : 'de.date > :updatedAt OR de.id > :lastEventId')
            ->andWhere('de.date < :now')
            ->setParameter('domain', $domain)
            ->setParameter('updatedAt', $updatedAt)
            ->setParameter('now', new \DateTimeImmutable());

        if (null !== $lastEventId) {
            $qb->setParameter('lastEventId', $lastEventId);
        }

        return $qb->getQuery()->getResult();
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
