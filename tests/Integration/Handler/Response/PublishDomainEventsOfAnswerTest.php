<?php

declare(strict_types=1);

namespace JardisCore\App\Tests\Integration\Handler\Response;

use DateTimeImmutable;
use JardisCore\App\App;
use JardisCore\App\Config\AppConfig;
use JardisCore\App\Middleware\RequireSession;
use JardisCore\App\Routes;
use JardisCore\App\Tests\Support\FakeAuthenticator;
use JardisCore\App\Tests\Support\FakeDomainEvent;
use JardisCore\App\Tests\Support\InMemoryMessaging;
use JardisCore\App\Tests\Support\LoggerSpy;
use JardisCore\Kernel\DomainKernel;
use JardisSupport\Contract\Kernel\DomainResponseInterface;
use JardisSupport\Contract\Kernel\EventScope;
use JardisSupport\Contract\Kernel\ResponseStatus;
use JardisSupport\Contract\Messaging\MessagingServiceInterface;
use JardisSupport\Response\Data\Response\DomainResponse;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;

/**
 * Tests for PublishDomainEventsOfAnswer through the whole app: a door call via `App::handle()` hands the domain events
 * of a successful answer to `kernel->messaging()` under `AppConfig::$domainEventTopic`, with the tenant of the
 * session, and leaves the HTTP answer as it was.
 */
final class PublishDomainEventsOfAnswerTest extends TestCase
{
    private const TOPIC = 'domain-events';
    private const TOKEN = 'token-a';

    private Psr17Factory $factory;

    protected function setUp(): void
    {
        $this->factory = new Psr17Factory();
    }

    public function testSuccessfulDoorAnswerHandsExactlyItsDomainEventToTheQueueWithTheTenantOfTheSession(): void
    {
        $messaging = new InMemoryMessaging();
        $app = $this->app($messaging, self::TOPIC, $this->answer(ResponseStatus::Created));

        $response = $app->handle($this->signedInRequest());

        $this->assertSame(201, $response->getStatusCode());
        $this->assertCount(1, $messaging->published);
        $this->assertSame(self::TOPIC, $messaging->published[0]['topic']);
        $this->assertSame(
            '{"event":"orderPlaced","eventId":"evt-1","occurredAt":"2026-01-15T10:30:00+00:00",'
            . '"tenant":"tenant-a","data":{"orderNumber":"ORD-1"}}',
            $messaging->published[0]['bytes'],
        );
    }

    public function testAnswerBodyIsTheSameWithAndWithoutTheTopic(): void
    {
        $answer = $this->answer(ResponseStatus::Created);
        $withTopic = $this->app(new InMemoryMessaging(), self::TOPIC, $answer)->handle($this->signedInRequest());
        $withoutTopic = $this->app(new InMemoryMessaging(), null, $answer)->handle($this->signedInRequest());

        $body = (string) $withTopic->getBody();
        $this->assertSame((string) $withoutTopic->getBody(), $body);
        $this->assertArrayNotHasKey('events', json_decode($body, true, flags: JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('orderPlaced', $body);
    }

    public function testRejectedAnswerHandsNothingOver(): void
    {
        $messaging = new InMemoryMessaging();
        $app = $this->app($messaging, self::TOPIC, $this->answer(ResponseStatus::RuleViolation));

        $response = $app->handle($this->signedInRequest());

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame([], $messaging->published);
    }

    public function testTopicNullHandsNothingOver(): void
    {
        $messaging = new InMemoryMessaging();
        $app = $this->app($messaging, null, $this->answer(ResponseStatus::Created));

        $response = $app->handle($this->signedInRequest());

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame([], $messaging->published);
    }

    public function testKernelWithoutMessagingAnswersUnchangedAndThrowsNothing(): void
    {
        $logger = new LoggerSpy();
        $app = $this->app(null, self::TOPIC, $this->answer(ResponseStatus::Created), $logger);

        $response = $app->handle($this->signedInRequest());

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame([], $logger->records);
    }

    public function testDoorWithoutSessionHandsTheEventOverWithoutTenant(): void
    {
        $messaging = new InMemoryMessaging();
        $routes = new Routes($this->factory);
        $answer = $this->answer(ResponseStatus::Success);
        $routes->anonymous()->post('/orders', static fn (): DomainResponseInterface => $answer);
        $app = new App($routes, $this->kernel($messaging), new AppConfig(domainEventTopic: self::TOPIC));

        $app->handle($this->factory->createServerRequest('POST', '/orders'));

        $this->assertCount(1, $messaging->published);
        $this->assertIsArray($messaging->published[0]['message']);
        $this->assertNull($messaging->published[0]['message']['tenant']);
    }

    public function testFailingQueueKeepsTheAnswerAndLogsTheMissThroughTheKernelLogger(): void
    {
        $logger = new LoggerSpy();
        $app = $this->app(new InMemoryMessaging(throw: true), self::TOPIC, $this->answer(ResponseStatus::Created), $logger);

        $response = $app->handle($this->signedInRequest());

        $this->assertSame(201, $response->getStatusCode());
        $this->assertCount(1, $logger->records);
        $this->assertSame('error', $logger->records[0]['level']);
        $this->assertSame('evt-1', $logger->records[0]['context']['eventId']);
    }

    public function testHandlerReturningABuiltResponseHandsNothingOver(): void
    {
        $messaging = new InMemoryMessaging();
        $routes = new Routes($this->factory);
        $routes->anonymous()->get('/ping', fn (): ResponseInterface => $this->factory->createResponse(204));
        $app = new App($routes, $this->kernel($messaging), new AppConfig(domainEventTopic: self::TOPIC));

        $response = $app->handle($this->factory->createServerRequest('GET', '/ping'));

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame([], $messaging->published);
    }

    public function testDomainEventWithoutTheContractIsAProgrammingErrorAnsweredWithTheGeneric500(): void
    {
        $messaging = new InMemoryMessaging();
        $answer = new DomainResponse(
            ResponseStatus::Created,
            [],
            [],
            [],
            [],
            [EventScope::Domain->value => ['Order' => [new \stdClass()]]],
        );
        $app = $this->app($messaging, self::TOPIC, $answer);

        $response = $app->handle($this->signedInRequest());

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame([], $messaging->published);
    }

    /**
     * An answer with one domain event and one internal event of the same context.
     */
    private function answer(ResponseStatus $status): DomainResponse
    {
        $at = new DateTimeImmutable('2026-01-15T10:30:00+00:00');

        return new DomainResponse(
            $status,
            ['@type' => 'order', 'orderNumber' => 'ORD-1'],
            [],
            $status === ResponseStatus::RuleViolation ? ['Order' => ['rejected']] : [],
            [],
            [
                EventScope::Domain->value => [
                    'Order' => [new FakeDomainEvent('orderPlaced', 'evt-1', $at, ['orderNumber' => 'ORD-1'])],
                ],
                EventScope::Internal->value => [
                    'Order' => [new FakeDomainEvent('orderStored', 'evt-2', $at)],
                ],
            ],
        );
    }

    private function app(
        ?MessagingServiceInterface $messaging,
        ?string $topic,
        DomainResponseInterface $answer,
        ?LoggerInterface $logger = null,
    ): App {
        $routes = new Routes($this->factory);
        $routes->middleware(new RequireSession(
            new FakeAuthenticator([self::TOKEN => ['user:1', 'tenant-a']]),
            FakeAuthenticator::credentialFor(...),
            $this->factory,
            $this->factory,
        ));
        $routes->post('/orders', static fn (): DomainResponseInterface => $answer);

        return new App($routes, $this->kernel($messaging, $logger), new AppConfig(domainEventTopic: $topic));
    }

    private function kernel(?MessagingServiceInterface $messaging, ?LoggerInterface $logger = null): DomainKernel
    {
        return new DomainKernel(projectRoot: '/tmp/jardiscore-app-test', logger: $logger, messaging: $messaging);
    }

    private function signedInRequest(): ServerRequestInterface
    {
        return $this->factory->createServerRequest('POST', '/orders')
            ->withHeader('Authorization', 'Bearer ' . self::TOKEN);
    }
}
