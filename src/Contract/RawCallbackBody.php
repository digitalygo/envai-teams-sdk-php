<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Contract;

use Digitalygo\Envai\Configuration\SensitiveString;

/** Exact provider-owned bytes: never reconstruct signed webhook JSON. */
final readonly class RawCallbackBody
{
    private SensitiveString $raw;

    public function __construct(#[\SensitiveParameter] string $bytes)
    {
        $this->raw = new SensitiveString($bytes);
    }

    public function bytes(): string
    {
        return $this->raw->reveal();
    }
}
