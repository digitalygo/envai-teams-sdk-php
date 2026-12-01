<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Streaming\Events;

/**
 * EdDSA signature block carried by every `agent.tool.request`.
 *
 * The signature covers the canonical payload
 * `call_id + "\n" + tool_name + "\n" + canonical_json(args)` per RFC 8785;
 * the client verifies it with the public key from `/.well-known/jwks.json`
 * matching `kid` before executing the tool. `alg` is always `EdDSA`.
 *
 * New signing-enabled foreground ATP v3 events additionally carry a
 * typed `scoped` proof binding the envelope chat and turn (null on
 * legacy events, where the legacy signature remains the only proof).
 * The optional `scoped` parameter is appended after `extra` so the
 * legacy construction keeps its exact shape and meaning.
 */
final readonly class ToolSignature
{
    /**
     * @param  array<string, mixed>  $extra  Unknown signature fields preserved for forward compatibility.
     */
    public function __construct(
        public string $alg,
        public string $kid,
        public string $sig,
        public array $extra = [],
        public ?ScopedToolSignature $scoped = null,
    ) {}
}
