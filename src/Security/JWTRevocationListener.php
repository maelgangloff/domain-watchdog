<?php

namespace App\Security;

use App\Entity\User;
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTAuthenticatedEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Events;
use Lexik\Bundle\JWTAuthenticationBundle\Exception\InvalidTokenException;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Rejects the tokens issued before the ownership of the email address was proven:
 * they may have been obtained by someone else than the owner of the address.
 */
#[AsEventListener(event: Events::JWT_AUTHENTICATED)]
final readonly class JWTRevocationListener
{
    public function __invoke(JWTAuthenticatedEvent $event): void
    {
        $user = $event->getToken()->getUser();

        if ($user instanceof User
            && null !== $user->getVerifiedAt()
            && ($event->getPayload()['iat'] ?? 0) < $user->getVerifiedAt()->getTimestamp()) {
            throw new InvalidTokenException('This token has been revoked');
        }
    }
}
