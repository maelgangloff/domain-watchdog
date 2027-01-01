<?php

namespace App\Tests\MessageHandler;

use App\Config\ConnectorProvider;
use App\Entity\Connector;
use App\Entity\User;
use App\Message\ValidateConnectorCredentials;
use App\MessageHandler\ValidateConnectorCredentialsHandler;
use App\Repository\ConnectorRepository;
use App\Service\Provider\GandiProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Symfony\Component\Messenger\TraceableMessageBus;

final class ValidateConnectorCredentialsHandlerTest extends TestCase
{
    public function testEachConnectorIsValidatedSeparately(): void
    {
        $user = (new User())->setEmail('user@example.com');
        $connectors = [];
        foreach (['valid', 'refused'] as $token) {
            $connector = (new Connector())->setUser($user)->setProvider(ConnectorProvider::GANDI)->setAuthData(['token' => $token]);
            $connectors[$connector->getId()] = $connector;
        }

        $repository = $this->createStub(ConnectorRepository::class);
        $repository->method('findAll')->willReturn(array_values($connectors));
        $repository->method('find')->willReturnCallback(fn (string $id) => $connectors[$id] ?? null);
        $provider = $this->createStub(GandiProvider::class);
        $provider->method('authenticate')->willReturnCallback(
            fn (array $authData) => 'valid' === $authData['token'] ? $authData : throw new \RuntimeException('Refused')
        );
        $container = new Container();
        $container->set(GandiProvider::class, $provider);
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects($this->once())->method('send');
        $bus = new TraceableMessageBus(new MessageBus());

        $handler = new ValidateConnectorCredentialsHandler($repository, $container, $mailer, $bus, 'sender@example.com', 'Domain Watchdog');
        $handler(new ValidateConnectorCredentials());

        $dispatched = $bus->getDispatchedMessages();
        $this->assertSame(array_keys($connectors), array_column(array_column($dispatched, 'message'), 'connectorId'));

        foreach ($dispatched as $message) {
            $this->assertEquals([new TransportNamesStamp('rdap_low')], $message['stamps']);
            $handler($message['message']);
        }
        $handler(new ValidateConnectorCredentials('removed since'));
    }
}
