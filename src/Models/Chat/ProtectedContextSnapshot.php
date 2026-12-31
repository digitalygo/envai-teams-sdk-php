<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Models\Chat;

use Digitalygo\Envai\Models\Common\ArrayHydratable;
use Digitalygo\Envai\Models\Internal\DictionaryValidator;
use Digitalygo\Envai\Models\Internal\Wire;

final readonly class ProtectedContextSnapshot implements ArrayHydratable
{
    /** @param array<string, string> $dictionary */
    public function __construct(public ProtectedContext $context, #[\SensitiveParameter] public array $dictionary)
    {
        DictionaryValidator::validate($dictionary, self::class);
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(#[\SensitiveParameter] array $data): static
    {
        if (array_diff(array_keys($data), ['turn_id', 'messages', 'dictionary_revision', 'receipt', 'dictionary', 'source_seq']) !== []) {
            throw new \InvalidArgumentException('Malformed protected context snapshot.');
        }

        return new self(ProtectedContext::fromArray($data), Wire::dictionary($data, 'dictionary', self::class));
    }

    /** @return array<string, mixed> */
    public function toPayload(): array
    {
        return $this->context->toArray() + ['dictionary' => (object) $this->dictionary];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->context->toArray() + ['dictionary' => $this->dictionary];
    }
}
