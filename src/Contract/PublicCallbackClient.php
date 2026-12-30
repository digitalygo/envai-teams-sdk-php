<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Contract;

use Digitalygo\Envai\Contract\Generated\PublicCallbackOperations;
use Digitalygo\Envai\Contracts\HttpTransport;

/** Public signed callbacks and download requests: no session, bearer or implicit credentials. */
final class PublicCallbackClient extends ScopedHttpClient
{
    use PublicCallbackOperations;

    public function __construct(#[\SensitiveParameter] string $origin, ?HttpTransport $transport = null)
    {
        parent::__construct(new ScopedOrigin($origin), ContractScope::PublicCallback, $transport);
    }
}
