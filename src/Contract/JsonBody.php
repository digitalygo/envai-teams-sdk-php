<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Contract;

use Digitalygo\Envai\Configuration\SensitiveString;

/** JSON bytes never appear in debug or exception output; the selected operation validates their actual schema. */
final readonly class JsonBody
{
    private function __construct(private SensitiveString $encoded) {}

    /** @param array<string, mixed> $fields */
    public static function object(#[\SensitiveParameter] array $fields): self
    {
        return self::raw(json_encode((object) $fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    public static function raw(#[\SensitiveParameter] string $json): self
    {
        try {
            json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \InvalidArgumentException('Malformed JSON request body.');
        }

        return new self(new SensitiveString($json));
    }

    public function bytes(): string
    {
        return $this->encoded->reveal();
    }
}
