<?php

declare(strict_types=1);

namespace JardisCore\App\Handler\Routing;

use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Turns a Route's raw `Closure|RequestHandlerInterface` handler (E4) into a
 * PSR-15 `RequestHandlerInterface` ready for the middleware pipeline (F3),
 * folding in the auto-mapping Closure (`ResolveResponse`, E6) for the
 * Closure case: a route Closure may return either a `DomainResponseInterface`
 * (a BC's `process()`/read-facade result) or an already-built PSR-7
 * `ResponseInterface` - `ResolveResponse` turns either into the
 * `ResponseInterface` a `RequestHandlerInterface` must return.
 *
 * Between the Closure's result and the mapping runs the optional
 * `$publishDomainEvents` step (`PublishDomainEventsOfAnswer`): it gets the
 * result and the request the handler saw, hands the domain events of a
 * successful answer to the queue and leaves the result unchanged. Without it
 * (`null`) the result goes straight to the mapping.
 *
 * A `RequestHandlerInterface` handler is returned unchanged: PSR-15 already
 * guarantees its `handle()` returns a `ResponseInterface`, so no mapping
 * applies there - and it cannot be invoked as a plain callable in the first
 * place (unlike a Closure).
 */
final class ResolveRouteHandler
{
    private readonly Closure $wrapCallableHandler;

    /**
     * @param Closure(mixed): ResponseInterface $resolveResponse
     * @param (Closure(mixed, ServerRequestInterface): void)|null $publishDomainEvents
     */
    public function __construct(
        private readonly Closure $resolveResponse,
        private readonly ?Closure $publishDomainEvents = null,
    ) {
        $this->wrapCallableHandler = (new WrapCallableHandler())->__invoke(...);
    }

    public function __invoke(Closure|RequestHandlerInterface $handler): RequestHandlerInterface
    {
        if ($handler instanceof RequestHandlerInterface) {
            return $handler;
        }

        $resolveResponse = $this->resolveResponse;
        $publishDomainEvents = $this->publishDomainEvents;

        return ($this->wrapCallableHandler)(
            static function (ServerRequestInterface $request) use (
                $handler,
                $resolveResponse,
                $publishDomainEvents,
            ): ResponseInterface {
                $result = $handler($request);
                if ($publishDomainEvents !== null) {
                    $publishDomainEvents($result, $request);
                }

                return $resolveResponse($result);
            },
        );
    }
}
