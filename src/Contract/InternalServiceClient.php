<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Contract;

use Digitalygo\Envai\Contract\Generated\InternalServiceOperations;
use Digitalygo\Envai\Contracts\HttpTransport;

/** Only the two canonical internal-service bearer operations. */
final class InternalServiceClient extends ScopedHttpClient
{
    use InternalServiceOperations;

    public function __construct(#[\SensitiveParameter] string $origin, private readonly InternalServiceCredential $credential, bool $trustedPrivateHttp = false, ?HttpTransport $transport = null)
    {
        parent::__construct(new ScopedOrigin($origin, $trustedPrivateHttp), ContractScope::InternalService, $transport);
    }

    protected function credentialHeaders(OperationDefinition $definition, #[\SensitiveParameter] PreparedContractRequest $request): array
    {
        return ['authorization' => $this->credential->bearer()];
    }
}
