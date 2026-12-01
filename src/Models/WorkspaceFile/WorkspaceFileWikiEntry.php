<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Models\WorkspaceFile;

use Digitalygo\Envai\Models\Common\ArrayHydratable;
use Digitalygo\Envai\Models\Internal\Wire;

/** Identity and lifecycle of a managed entry in the Workspace Files projection. */
final readonly class WorkspaceFileWikiEntry implements ArrayHydratable
{
    public function __construct(
        public string $kind,
        public string $id,
        public int $revision,
        public string $status,
        public ?string $createdAt = null,
        public ?string $updatedAt = null,
    ) {
        if (! in_array($kind, ['source', 'artifact'], true) || ! in_array($status, ['raw', 'live'], true) || $revision < 1) {
            throw new \InvalidArgumentException('Invalid workspace Wiki entry kind, status or revision.');
        }
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): static
    {
        return new self(
            kind: Wire::string($data, 'kind', self::class),
            id: Wire::string($data, 'id', self::class),
            revision: Wire::int($data, 'revision', self::class),
            status: Wire::string($data, 'status', self::class),
            createdAt: Wire::nullableString($data, 'created_at', self::class),
            updatedAt: Wire::nullableString($data, 'updated_at', self::class),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $data = ['kind' => $this->kind, 'id' => $this->id, 'revision' => $this->revision, 'status' => $this->status];
        if ($this->createdAt !== null) {
            $data['created_at'] = $this->createdAt;
        }
        if ($this->updatedAt !== null) {
            $data['updated_at'] = $this->updatedAt;
        }

        return $data;
    }
}
