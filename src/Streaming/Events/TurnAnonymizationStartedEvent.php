<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Streaming\Events;

/**
 * An admitted `anonymize: true` turn entered initial anonymization,
 * before `turn.started`. Metadata-only: it carries no input, no
 * dictionary and no success signal, and its envelope is bound to the
 * same chat and turn with a null agent.
 */
final readonly class TurnAnonymizationStartedEvent extends AtpEvent
{
    /**
     * @param  array<string, mixed>  $extra
     */
    public function __construct(
        EventEnvelope $envelope,
        public string $turnId,
        array $extra = [],
    ) {
        parent::__construct($envelope, $extra);
    }

    public static function type(): string
    {
        return 'turn.anonymization.started';
    }
}
