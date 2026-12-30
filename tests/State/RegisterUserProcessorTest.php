<?php

namespace App\Tests\State;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\Factory\UserFactory;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\Email;
use Zenstruck\Foundry\Test\Factories;

final class RegisterUserProcessorTest extends ApiTestCase
{
    use Factories;

    protected static ContainerInterface $container;
    protected static EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        RegisterUserProcessorTest::$container = RegisterUserProcessorTest::getContainer();
        RegisterUserProcessorTest::$entityManager = RegisterUserProcessorTest::$container->get(EntityManagerInterface::class);
    }

    public function testRegister(): void
    {
        $testUser = UserFactory::createOne();
        RegisterUserProcessorTest::$entityManager->remove($testUser);
        RegisterUserProcessorTest::$entityManager->flush();

        $client = $this->createClient();
        $client->request('POST', '/api/register', [
            'json' => [
                'email' => $testUser->getEmail(),
                'password' => $testUser->getPlainPassword(),
            ],
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
    }

    public function testVerificationLinkVerifiesUser(): void
    {
        self::ensureKernelShutdown();
        $_ENV['REGISTRATION_VERIFY_EMAIL'] = $_SERVER['REGISTRATION_VERIFY_EMAIL'] = 'true';

        try {
            $client = self::createClient();
            $address = uniqid('verify').'@example.com';
            $client->request('POST', '/api/register', ['json' => ['email' => $address, 'password' => 'MySuperPassword123']]);
            $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);

            /** @var Email $email */
            $email = self::getMailerMessage();
            $users = self::getContainer()->get(UserRepository::class);
            $this->assertNull($users->findOneBy(['email' => $address])->getVerifiedAt());

            $this->assertSame(1, preg_match('#https?://[^"\s]+/verify/email[^"\s]+#', $email->getHtmlBody(), $matches));
            $client->request('GET', html_entity_decode($matches[0]));
            $this->assertResponseRedirects();
            $this->assertNotNull(self::getContainer()->get(UserRepository::class)->findOneBy(['email' => $address])->getVerifiedAt());
        } finally {
            unset($_ENV['REGISTRATION_VERIFY_EMAIL'], $_SERVER['REGISTRATION_VERIFY_EMAIL']);
        }
    }

    public function testRegisterEmptyEmail(): void
    {
        $client = $this->createClient();
        $client->request('POST', '/api/register', [
            'json' => [
                'email' => '',
                'password' => 'MySuperPassword123',
            ],
        ]);
        $this->assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function testRegisterEmptyPassword(): void
    {
        $client = $this->createClient();
        $client->request('POST', '/api/register', [
            'json' => [
                'email' => 'test@domainwatchdog.eu',
                'password' => '',
            ],
        ]);
        $this->assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function testRegisterWeakPassword(): void
    {
        $client = $this->createClient();
        $client->request('POST', '/api/register', [
            'json' => [
                'email' => 'test@domainwatchdog.eu',
                'password' => '123',
            ],
        ]);
        $this->assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
