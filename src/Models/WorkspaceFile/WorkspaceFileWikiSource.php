<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Models\WorkspaceFile;

use Digitalygo\Envai\Models\Common\ArrayHydratable;
use Digitalygo\Envai\Models\Internal\Wire;
use Digitalygo\Envai\Models\Wiki\ConversionState;
use Digitalygo\Envai\Models\Wiki\IndexingState;

/** Source status in a managed directory, not the standalone Wiki source resource. */
final readonly class WorkspaceFileWikiSource implements ArrayHydratable
{
    private const STATES = ['uploaded', 'inbox', 'raw', 'outbox', 'deleting', 'deleted'];

    public string $kind;

    public function __construct(
        public string $id,
        public string $fileId,
        public string $name,
        public string $originalName,
        public ?string $path,
        public ?string $canonicalRawPath,
        public string $mimeType,
        public int $byteSize,
        public string $lifecycle,
        public string $status,
        public int $sourceRevision,
        public int $revision,
        public ConversionState $conversion,
        public IndexingState $indexing,
        public ?string $errorCode,
        public bool $recoverable,
        public ?string $createdAt,
        public ?string $updatedAt,
    ) {
        if ($byteSize < 0 || $sourceRevision < 0 || $revision < 0 || ! in_array($lifecycle, self::STATES, true) || ! in_array($status, self::STATES, true)) {
            throw new \InvalidArgumentException('Invalid workspace Wiki source size, lifecycle, status or revision.');
        }
        $this->kind = 'source';
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): static
    {
        if (Wire::string($data, 'kind', self::class) !== 'source') {
            throw new \InvalidArgumentException('Invalid workspace Wiki source kind.');
        }
        foreach (['path', 'canonical_raw_path', 'error_code', 'created_at', 'updated_at'] as $requiredNullableField) {
            Wire::presentOrFail($data, $requiredNullableField, self::class);
        }

        return new self(
            id: Wire::string($data, 'id', self::class),
            fileId: Wire::string($data, 'file_id', self::class),
            name: Wire::string($data, 'name', self::class),
            originalName: Wire::string($data, 'original_name', self::class),
            path: Wire::nullableString($data, 'path', self::class),
            canonicalRawPath: Wire::nullableString($data, 'canonical_raw_path', self::class),
            mimeType: Wire::string($data, 'mime_type', self::class),
            byteSize: Wire::int($data, 'byte_size', self::class),
            lifecycle: Wire::string($data, 'lifecycle', self::class),
            status: Wire::string($data, 'status', self::class),
            sourceRevision: Wire::int($data, 'source_revision', self::class),
            revision: Wire::int($data, 'revision', self::class),
            conversion: ConversionState::fromArray(Wire::objectArray($data, 'conversion', self::class)),
            indexing: IndexingState::fromArray(Wire::objectArray($data, 'indexing', self::class)),
            errorCode: Wire::nullableString($data, 'error_code', self::class),
            recoverable: Wire::bool($data, 'recoverable', self::class),
            createdAt: Wire::nullableString($data, 'created_at', self::class),
            updatedAt: Wire::nullableString($data, 'updated_at', self::class),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'file_id' => $this->fileId,
            'kind' => $this->kind,
            'name' => $this->name,
            'original_name' => $this->originalName,
            'path' => $this->path,
            'canonical_raw_path' => $this->canonicalRawPath,
            'mime_type' => $this->mimeType,
            'byte_size' => $this->byteSize,
            'lifecycle' => $this->lifecycle,
            'status' => $this->status,
            'source_revision' => $this->sourceRevision,
            'revision' => $this->revision,
            'conversion' => $this->conversion->toArray(),
            'indexing' => $this->indexing->toArray(),
            'error_code' => $this->errorCode,
            'recoverable' => $this->recoverable,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];
    }
}
