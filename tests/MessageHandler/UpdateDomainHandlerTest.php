<?php

namespace App\Tests\MessageHandler;

use App\Entity\Domain;
use App\Entity\RdapServer;
use App\Entity\Tld;
use App\Entity\Watchlist;
use App\Exception\DomainNotFoundException;
use App\Message\UpdateDomain;
use App\MessageHandler\UpdateDomainHandler;
use App\Repository\DomainRepository;
use App\Repository\WatchlistRepository;
use App\Service\RDAPService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\MessageBus;

final class UpdateDomainHandlerTest extends TestCase
{
    public static function answerProvider(): array
    {
        $timeout = fn () => new TimeoutException();

        return [
            'paused after 3 timeouts' => [[$timeout(), $timeout(), $timeout()], 5, 3],
            'the count starts again after an answer' => [[$timeout(), $timeout(), null, $timeout(), $timeout()], 5, 5],
            'a deleted domain name is an answer' => [[$timeout(), $timeout(), new DomainNotFoundException(), $timeout(), $timeout()], 5, 5],
        ];
    }

    /**
     * @param array<?\Throwable> $answers
     */
    #[DataProvider('answerProvider')]
    public function testRegistryThatDoesNotAnswerIsPaused(array $answers, int $messages, int $requests): void
    {
        $domain = (new Domain())->setLdhName('example.com')->setTld((new Tld())->setTld('com')->addRdapServer(new RdapServer()));
        $domainRepository = $this->createStub(DomainRepository::class);
        $domainRepository->method('findOneBy')->willReturn($domain);
        $watchlistRepository = $this->createStub(WatchlistRepository::class);
        $watchlistRepository->method('findOneBy')->willReturn(new Watchlist());

        $rdapService = $this->createMock(RDAPService::class);
        $rdapService->method('isToBeUpdated')->willReturn(true);
        $rdapService->expects($this->exactly($requests))->method('registerDomain')
            ->willReturnCallback(function () use (&$answers, $domain): Domain {
                $answer = array_shift($answers);

                return null === $answer ? $domain : throw $answer;
            });

        $handler = new UpdateDomainHandler(
            $rdapService,
            new MessageBus(),
            $watchlistRepository,
            $domainRepository,
            new NullLogger(),
            new LockFactory(new InMemoryStore()),
            new ArrayAdapter(),
        );

        for ($i = 0; $i < $messages; ++$i) {
            try {
                $handler(new UpdateDomain('example.com', 'token', false));
            } catch (TimeoutException) {
            }
        }
    }
}
