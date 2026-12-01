<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Streaming\Events;

/**
 * Outcome of the initial privacy preflight of an admitted
 * `anonymize: true` turn, emitted once after `turn.started` and the
 * initial `turn.dictionary.delta`. Metadata-only: it carries no input,
 * no dictionary and no error detail, and its envelope is bound to the
 * same chat and turn with a null agent.
 */
final readonly class TurnAnonymizationFinishedEvent extends AtpEvent
{
    /**
     * @param  array<string, mixed>  $extra
     */
    public function __construct(
        EventEnvelope $envelope,
        public string $turnId,
        public AnonymizationStatus $status,
        array $extra = [],
    ) {
        parent::__construct($envelope, $extra);
    }

    public static function type(): string
    {
        return 'turn.anonymization.finished';
    }
}
