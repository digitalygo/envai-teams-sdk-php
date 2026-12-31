<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Models\Tool;

use Digitalygo\Envai\Models\Common\ArrayHydratable;
use Digitalygo\Envai\Models\Internal\Wire;

/**
 * A project-scoped client tool (legacy class name) with id `twl_<ulid>`. `kind` is always `client`
 * and is kept as a plain string for forward compatibility. `parameters` is
 * the JSON Schema shown to the LLM and is preserved as-is, unknown nested
 * keys included. Timestamps stay ISO 8601 strings (wire-faithful).
 */
final readonly class UserTool implements ArrayHydratable
{
    /**
     * @param  array<array-key, mixed>  $parameters  JSON Schema describing the tool arguments.
     * @param  array<string, mixed>  $extra  Unknown payload keys preserved for forward compatibility.
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $kind,
        public ?string $description,
        public array $parameters,
        public int $timeoutSeconds,
        public string $createdAt,
        public string $updatedAt,
        public array $extra = [],
        public ?ToolPiiPolicy $pii = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): static
    {
        $context = 'UserTool';
        $parameters = $data['parameters'] ?? null;
        if (! is_array($parameters)) {
            throw new \InvalidArgumentException('UserTool payload field "parameters" must be an object.');
        }

        return new self(
            id: Wire::string($data, 'id', $context),
            name: Wire::string($data, 'name', $context),
            kind: Wire::string($data, 'kind', $context),
            description: Wire::nullableString($data, 'description', $context),
            parameters: $parameters,
            timeoutSeconds: Wire::int($data, 'timeout_seconds', $context),
            createdAt: Wire::string($data, 'created_at', $context),
            updatedAt: Wire::string($data, 'updated_at', $context),
            extra: Wire::extra($data, ['id', 'name', 'kind', 'description', 'parameters', 'timeout_seconds', 'created_at', 'updated_at', 'pii']),
            pii: array_key_exists('pii', $data) ? ToolPiiPolicy::fromArray(is_array($data['pii']) ? $data['pii'] : throw new \InvalidArgumentException('Invalid tool PII policy.')) : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $payload = [
            'id' => $this->id,
            'name' => $this->name,
            'kind' => $this->kind,
            'parameters' => $this->parameters,
            'timeout_seconds' => $this->timeoutSeconds,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];

        if ($this->description !== null) {
            $payload['description'] = $this->description;
        }

        if ($this->pii !== null) {
            $payload['pii'] = $this->pii->toArray();
        }

        return array_merge($payload, $this->extra);
    }
}
