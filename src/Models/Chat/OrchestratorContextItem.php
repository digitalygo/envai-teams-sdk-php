<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Models\Chat;

use Digitalygo\Envai\Models\Common\ArrayHydratable;
use Digitalygo\Envai\Models\Internal\Wire;

/**
 * One element of the `orchestrator_context` supplied on restore. The first
 * element must have kind `compacted`; subsequent elements are `assistant`
 * orchestrator messages emitted after the compact point.
 *
 * Timestamps stay ISO 8601 strings (wire-faithful). Unknown keys are
 * preserved into $extra so a future context item field survives hydration.
 */
final readonly class OrchestratorContextItem implements ArrayHydratable
{
    /**
     * @param  list<OrchestratorContextToolCall>|null  $toolCalls
     * @param  array<string, mixed>  $extra  Unknown payload keys preserved for forward compatibility.
     */
    public function __construct(
        public OrchestratorContextKind $kind,
        public string $content,
        public ?string $turnId = null,
        public array $extra = [],
        public ?array $toolCalls = null,
    ) {
        if ($kind === OrchestratorContextKind::Compacted && ($toolCalls !== null || array_key_exists('tool_calls', $extra))) {
            throw new \InvalidArgumentException('Compacted orchestrator context cannot contain tool_calls.');
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): static
    {
        $context = 'OrchestratorContextItem';

        $toolCalls = null;
        if (array_key_exists('tool_calls', $data)) {
            if (! is_array($data['tool_calls']) || ! array_is_list($data['tool_calls'])) {
                throw new \InvalidArgumentException('Orchestrator context tool_calls must be a list.');
            }
            $toolCalls = [];
            foreach ($data['tool_calls'] as $toolCall) {
                if (! is_array($toolCall)) {
                    throw new \InvalidArgumentException('Orchestrator context tool call must be an object.');
                }
                $toolCalls[] = OrchestratorContextToolCall::fromArray(Wire::stringKeyed($toolCall, 'tool_calls', $context));
            }
        }

        return new self(
            kind: Wire::enum($data, 'kind', OrchestratorContextKind::class, $context),
            content: Wire::string($data, 'content', $context),
            turnId: Wire::nullableString($data, 'turn_id', $context),
            extra: Wire::extra($data, ['kind', 'content', 'turn_id', 'tool_calls']),
            toolCalls: $toolCalls,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $payload = [
            'kind' => $this->kind->value,
            'content' => $this->content,
        ];

        if ($this->turnId !== null) {
            $payload['turn_id'] = $this->turnId;
        }

        if ($this->toolCalls !== null) {
            $payload['tool_calls'] = array_map(static fn (OrchestratorContextToolCall $call): array => $call->toArray(), $this->toolCalls);
        }

        return array_merge($payload, $this->toolCalls === null ? $this->extra : Wire::extra($this->extra, ['tool_calls']));
    }
}
