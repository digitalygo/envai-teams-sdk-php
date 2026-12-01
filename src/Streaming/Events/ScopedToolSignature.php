<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Streaming\Events;

/**
 * Chat and turn scoped EdDSA proof nested in
 * `signature.scoped` of a foreground ATP v3
 * `agent.tool.request`.
 *
 * The proof covers the canonical payload
 * `"envai-teams:client-tool:scope:v1\n" + chat_id + "\n" + turn_id
 * + "\n" + call_id + "\n" + tool_name + "\n" + canonical_json(args)`
 * (no trailing newline) per RFC 8785. `version` is the integer
 * `1`; `kid` may differ from the legacy `signature.kid` across key
 * rotation and is resolved on its own against the JWKS document.
 * `sig` is the unpadded base64url Ed25519 signature.
 *
 * Absent on historical events, frozen ATP v2 and detached task
 * wrappers, which keep the legacy `signature` only: a null
 * `ToolSignature::$scoped` there is a transport shape, never a
 * strict-verification proof.
 */
final readonly class ScopedToolSignature
{
    /**
     * @param  array<string, mixed>  $extra  Unknown scoped signature fields preserved for forward compatibility.
     */
    public function __construct(
        public int $version,
        public string $kid,
        public string $sig,
        public array $extra = [],
    ) {}
}
