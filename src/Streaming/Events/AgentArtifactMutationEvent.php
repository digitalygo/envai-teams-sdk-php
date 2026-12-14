<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Streaming\Events;

/**
 * A committed mutation of an ordinary agent artifact (ATP v3).
 *
 * `artifactId` is the scoped incarnation key: it stays stable across
 * overwrite and delete and differs on recreate. `path` is the canonical
 * workspace path of the mutated file and `operation` is one of `created`,
 * `updated` or `deleted`. The payload is closed by the contract, so an
 * unknown operation or an unexpected extra field is a protocol violation
 * instead of additive data.
 */
final readonly class AgentArtifactMutationEvent extends AtpEvent
{
    public const OPERATIONS = ['created', 'updated', 'deleted'];

    /**
     * @param  array<string, mixed>  $extra
     */
    public function __construct(
        EventEnvelope $envelope,
        public string $artifactId,
        public string $path,
        public string $operation,
        array $extra = [],
    ) {
        parent::__construct($envelope, $extra);
    }

    public static function type(): string
    {
        return 'agent.artifact.mutation';
    }
}
