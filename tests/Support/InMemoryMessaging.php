<?php

declare(strict_types=1);

namespace JardisCore\App\Tests\Support;

use JardisSupport\Contract\Messaging\Exception\PublishException;
use JardisSupport\Contract\Messaging\MessageConsumerInterface;
use JardisSupport\Contract\Messaging\MessageHandlerInterface;
use JardisSupport\Contract\Messaging\MessagePublisherInterface;
use JardisSupport\Contract\Messaging\MessagingServiceInterface;
use LogicException;

/**
 * Test fake for the messaging port: keeps every published message in memory, serialised the way the messaging
 * adapter does it (`json_encode` with `JSON_THROW_ON_ERROR`); `$throw` makes every publish fail with a
 * `PublishException`. Consuming is not part of the delivery layer and refuses.
 */
final class InMemoryMessaging implements MessagingServiceInterface
{
    /** @var list<array{topic: string, message: string|object|array<mixed>, bytes: string}> */
    public array $published = [];

    public function __construct(private readonly bool $throw = false)
    {
    }

    public function publish(string $topic, string|object|array $message, array $options = []): bool
    {
        if ($this->throw) {
            throw new PublishException('queue down');
        }
        $bytes = is_string($message) ? $message : json_encode($message, JSON_THROW_ON_ERROR);
        $this->published[] = ['topic' => $topic, 'message' => $message, 'bytes' => $bytes];

        return true;
    }

    public function consume(string $topic, MessageHandlerInterface $handler, array $options = []): void
    {
        throw new LogicException('not used by the delivery layer');
    }

    public function getPublisher(): MessagePublisherInterface
    {
        throw new LogicException('not used by the delivery layer');
    }

    public function getConsumer(): MessageConsumerInterface
    {
        throw new LogicException('not used by the delivery layer');
    }
}
