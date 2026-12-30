<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Contract;

use Digitalygo\Envai\Contract\Generated\BillingServiceOperations;
use Digitalygo\Envai\Contracts\HttpTransport;

/** Only the four canonical billing HMAC operations with exact body bytes and path. */
final class BillingServiceClient extends ScopedHttpClient
{
    use BillingServiceOperations;

    public function __construct(#[\SensitiveParameter] string $origin, private readonly BillingSigningSecret $secret, bool $trustedPrivateHttp = false, ?HttpTransport $transport = null)
    {
        parent::__construct(new ScopedOrigin($origin, $trustedPrivateHttp), ContractScope::BillingService, $transport);
    }

    protected function credentialHeaders(OperationDefinition $definition, #[\SensitiveParameter] PreparedContractRequest $request): array
    {
        if ($request->method !== 'POST' || ! is_string($request->body) || $request->uri !== $this->origin->origin.$request->wirePath) {
            throw new \LogicException('Invalid scoped billing request.');
        }

        return $this->secret->sign($request->wirePath, $request->body);
    }
}
