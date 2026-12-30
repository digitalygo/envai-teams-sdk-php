<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Models\Model;

use Digitalygo\Envai\Models\Common\ArrayHydratable;
use Digitalygo\Envai\Models\Internal\Wire;

/**
 * Platform default model id per role, used at runtime when no model is
 * configured for the agent. Each role is present in the response; null means
 * no platform default is configured for that role.
 */
final readonly class ModelDefaults implements ArrayHydratable
{
    /**
     * @param  array<string, mixed>  $extra  Unknown payload keys preserved for forward compatibility.
     */
    public function __construct(
        public ?string $orchestrator,
        public ?string $subagent,
        public array $extra = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): static
    {
        $context = 'ModelDefaults';

        return new self(
            orchestrator: self::requiredNullableString($data, 'orchestrator', $context),
            subagent: self::requiredNullableString($data, 'subagent', $context),
            extra: Wire::extra($data, ['orchestrator', 'subagent']),
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function requiredNullableString(array $data, string $key, string $context): ?string
    {
        return Wire::presentOrFail($data, $key, $context) === null ? null : Wire::string($data, $key, $context);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_merge([
            'orchestrator' => $this->orchestrator,
            'subagent' => $this->subagent,
        ], $this->extra);
    }
}
