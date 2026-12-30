<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Contract;

use Digitalygo\Envai\Configuration\SensitiveString;

/** A successful response validated against the named operation's pinned schema. */
final readonly class ContractResponse
{
    private SensitiveString $content;

    /** @internal */
    public function __construct(public ContractOperation $operation, public int $status, public ?string $mediaType, #[\SensitiveParameter] string $bytes)
    {
        $this->content = new SensitiveString($bytes);
    }

    /** Explicit access to validated JSON; preserves object/array distinction and unknown fields. */
    public function json(): mixed
    {
        if ($this->mediaType !== 'application/json') {
            throw new \LogicException('This operation did not return JSON.');
        }

        return json_decode($this->content->reveal(), false, 512, JSON_THROW_ON_ERROR);
    }

    /** Explicit access to exact response bytes, including authorized binary downloads. */
    public function bytes(): string
    {
        return $this->content->reveal();
    }
}
