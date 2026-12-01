<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Streaming\Events;

/**
 * Cumulative dictionary delta allocated during a turn, emitted after
 * durable commit and before dependent new content is published.
 *
 * The delta maps canonical placeholders (`[LABEL_N]`) to original
 * values and is therefore sensitive: this SDK never includes it in
 * exception messages or log output. Its envelope is bound to the same
 * chat and turn with a null agent.
 */
final readonly class TurnDictionaryDeltaEvent extends AtpEvent
{
    /**
     * @param  array<string, string>  $dictionaryDelta
     * @param  array<string, mixed>  $extra
     */
    public function __construct(
        EventEnvelope $envelope,
        public string $turnId,
        public array $dictionaryDelta,
        public int $dictionaryRevision,
        array $extra = [],
    ) {
        parent::__construct($envelope, $extra);
    }

    public static function type(): string
    {
        return 'turn.dictionary.delta';
    }
}
