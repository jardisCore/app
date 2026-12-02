<?php

declare(strict_types=1);

namespace JardisCore\App\Handler\Response;

use Closure;
use JardisCore\App\Handler\Request\ReadRequestAttribute;
use JardisSupport\Contract\Auth\RequestAttribute;
use JardisSupport\Contract\Kernel\DomainResponseInterface;
use JardisSupport\Contract\Messaging\MessagingServiceInterface;
use JardisSupport\Response\Handler\Event\PublishDomainEvents;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;

/**
 * Hands the domain events of a door's answer to the queue, right after the route handler returned and before the
 * answer is mapped to PSR-7 ({@see ResolveResponse}). The work is `PublishDomainEvents` of `jardissupport/response`;
 * this step only wires it to the app: the messaging service of the kernel, the topic of {@see
 * \JardisCore\App\Config\AppConfig::$domainEventTopic}, the tenant of the request.
 *
 * - Topic `null` (the default) -> nothing is handed over.
 * - A result that is no `DomainResponseInterface` (an already built PSR-7 response) -> nothing is handed over.
 * - Everything else is `PublishDomainEvents`: only a successful answer, only `EventScope::Domain`, no messaging
 *   service -> nothing and no error, a transport miss is logged and never turns the answer into a failure.
 * - An event of the domain scope without `DomainEventInterface` is a programming error: the `LogicException` of
 *   `PublishDomainEvents` propagates to `HandleThrowable` (generic 500); nothing has been handed over then.
 * - Tenant: the request attribute {@see RequestAttribute::TENANT} set by the session door; absent or empty -> `null`.
 *
 * The answer itself is never touched: the HTTP body stays without events.
 *
 * Atomic closure - one entry point.
 */
final class PublishDomainEventsOfAnswer
{
    private readonly Closure $publish;
    private readonly Closure $readAttribute;

    public function __construct(
        private readonly ?MessagingServiceInterface $messaging,
        private readonly ?string $topic,
        ?LoggerInterface $logger = null,
    ) {
        $this->publish = (new PublishDomainEvents($logger))->__invoke(...);
        $this->readAttribute = (new ReadRequestAttribute())->__invoke(...);
    }

    public function __invoke(mixed $result, ServerRequestInterface $request): void
    {
        if ($this->topic === null || !$result instanceof DomainResponseInterface) {
            return;
        }

        $tenant = ($this->readAttribute)($request, RequestAttribute::TENANT);

        ($this->publish)($result, $this->messaging, $this->topic, $tenant === '' ? null : $tenant);
    }
}
