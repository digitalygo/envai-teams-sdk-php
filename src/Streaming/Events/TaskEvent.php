<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Streaming\Events;

use Digitalygo\Envai\Models\Json\JsonObject;

/**
 * Chat-level detached activity. The inner tool keeps the actual signed args.
 *
 * `innerEvent` exposes the typed inner event when the inner `event_type` is
 * a typed ATP event that can be decoded inside a `task.event` envelope (an
 * artifact mutation today); it stays null for an unknown inner type, whose
 * payload is preserved verbatim in `eventPayload`. The outer `taskId` and
 * `originTurnId` always describe the owning task and are never replaced by
 * the inner event.
 */
final readonly class TaskEvent extends AtpEvent
{
    /** @param array<string, mixed> $extra */
    public function __construct(
        EventEnvelope $envelope,
        public string $taskId,
        public string $originTurnId,
        public string $eventType,
        public JsonObject $eventPayload,
        public ?AgentToolRequestEvent $toolRequest = null,
        array $extra = [],
        public ?AtpEvent $innerEvent = null,
    ) {
        parent::__construct($envelope, $extra);
    }

    public static function type(): string
    {
        return 'task.event';
    }
}
