<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Contract;

use Digitalygo\Envai\Configuration\SensitiveString;

/** Distinct internal service bearer: do not accept project API key material. */
final readonly class InternalServiceCredential
{
    public function __construct(private SensitiveString $secret)
    {
        $value = $secret->reveal();
        if ($value === '' || str_starts_with(strtolower($value), 'envai_sk_') || strlen($value) > 4096 || preg_match('/[\x00-\x20\x7f]/', $value) === 1) {
            throw new \InvalidArgumentException('Invalid internal service credential.');
        }
    }

    public function bearer(): string
    {
        return 'Bearer '.$this->secret->reveal();
    }
}
