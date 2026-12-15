<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Models\Chat;

use Digitalygo\Envai\Models\Common\ArrayHydratable;
use Digitalygo\Envai\Models\Internal\Wire;

/** Previously recorded provider tool call, not a local execution request. */
final readonly class OrchestratorContextToolCall implements ArrayHydratable
{
    public function __construct(
        public string $id,
        public string $name,
        public string $arguments,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): static
    {
        return new self(
            id: Wire::string($data, 'id', self::class),
            name: Wire::string($data, 'name', self::class),
            arguments: Wire::string($data, 'arguments', self::class),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'arguments' => $this->arguments];
    }
}
