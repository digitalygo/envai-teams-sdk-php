<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Contract;

use Digitalygo\Envai\Http\MultipartBody;

/** @internal */
final readonly class PreparedContractRequest
{
    /** @param array<string, string> $headers */
    public function __construct(public string $method, #[\SensitiveParameter] public string $uri, #[\SensitiveParameter] public string $wirePath, #[\SensitiveParameter] public array $headers, #[\SensitiveParameter] public string|MultipartBody|null $body) {}
}
