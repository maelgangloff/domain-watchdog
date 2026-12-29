<?php

namespace App\Tests\State;

use ApiPlatform\Metadata\Post;
use ApiPlatform\State\ProcessorInterface;
use App\Entity\User;
use App\Entity\Watchlist;
use App\Service\ChatNotificationService;
use App\State\WatchlistUpdateProcessor;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class WatchlistUpdateProcessorWebhookTest extends TestCase
{
    public function testInternalWebhookIsRejectedWithoutDetails(): void
    {
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn((new User())->setEmail('user@example.com'));
        $persistProcessor = $this->createMock(ProcessorInterface::class);
        $persistProcessor->expects($this->never())->method('process');

        $processor = new WatchlistUpdateProcessor(
            $security,
            new ParameterBag(['limited_features' => false]),
            $persistProcessor,
            new NullLogger(),
            new ChatNotificationService(new MockHttpClient(), new NullLogger()),
            new Container(),
        );

        try {
            $processor->process((new Watchlist())->setWebhookDsn(['ntfy://169.254.169.254:80/topic?secureHttp=off']), new Post());
            $this->fail('The webhook should have been rejected');
        } catch (BadRequestHttpException $exception) {
            $this->assertStringNotContainsString('169.254.169.254', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }
    }
}
