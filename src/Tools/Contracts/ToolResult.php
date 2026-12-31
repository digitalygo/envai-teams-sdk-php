<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Tools\Contracts;

use Digitalygo\Envai\Models\Tool\ToolPiiPolicy;

/**
 * Result of a client tool execution. The output is always a string; when
 * the handler returns structured data it should be serialized once at
 * construction time via json(), so the same encoded representation is
 * sent back to the platform.
 */
final readonly class ToolResult
{
    /** @param list<string>|null $piiFields */
    public function __construct(
        public string $output,
        public bool $isError = false,
        public ?array $piiFields = null,
    ) {
        if ($piiFields !== null) {
            ToolPiiPolicy::validateSelection($piiFields);
        }
    }

    /**
     * Builds a result from a JSON-serializable payload, encoding it once.
     *
     * @param  mixed  $payload  JSON-compatible data to send back to the platform.
     * @param  list<string>|null  $piiFields
     */
    public static function json(mixed $payload, ?array $piiFields = null): self
    {
        return new self(json_encode($payload, JSON_THROW_ON_ERROR), piiFields: $piiFields);
    }
}
