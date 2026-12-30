<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Contract;

use Digitalygo\Envai\Http\MultipartBody;

/** @internal Requests are constructed only by named, credential-scoped operations. */
final readonly class ContractRequest
{
    /**
     * @param  array<string, string>  $path
     * @param  array<string, mixed>  $query
     * @param  array<string, string>  $headers
     */
    public function __construct(
        #[\SensitiveParameter] public array $path = [],
        #[\SensitiveParameter] public array $query = [],
        #[\SensitiveParameter] public array $headers = [],
        #[\SensitiveParameter] public JsonBody|RawCallbackBody|MultipartBody|null $body = null,
    ) {}
}
