<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Contract;

use Digitalygo\Envai\Contracts\HttpTransport;
use Digitalygo\Envai\Exceptions\TransportException;
use Digitalygo\Envai\Http\AuthenticationMode;
use Digitalygo\Envai\Http\Curl\CurlTransport;
use Digitalygo\Envai\Http\HttpRequest;
use Digitalygo\Envai\Http\HttpResponse;
use Digitalygo\Envai\Http\RetrySafety;

/** @internal Only final credential-specific facades expose named operations. */
abstract class ScopedHttpClient
{
    private ContractSchema $schema;

    private HttpTransport $transport;

    protected function __construct(protected readonly ScopedOrigin $origin, private readonly ContractScope $scope, ?HttpTransport $transport)
    {
        $this->schema = new ContractSchema;
        $this->transport = $transport ?? new CurlTransport(allowProxy: false);
    }

    final protected function invoke(ContractOperation $operation, #[\SensitiveParameter] ContractRequest $request): ContractResponse
    {
        $definition = $this->schema->definition($operation, $this->scope);
        $prepared = $this->schema->prepare($definition, $request, $this->origin);
        $auth = $this->credentialHeaders($definition, $prepared);
        $wire = new HttpRequest($prepared->method, $prepared->uri, $prepared->headers + $auth, $prepared->body, auth: AuthenticationMode::None, retrySafety: RetrySafety::NeverRetry);
        try {
            $response = $this->transport->send($wire);
        } catch (\Throwable) {
            // A transport may include request bodies or raw URLs in its error;
            // never retain that exception or retry/fallback with credentials.
            throw new TransportException('Scoped operation transport failed.');
        }
        $this->onResponseStatus($definition, $response->status);
        $validated = $this->schema->validateResponse($definition, $response);
        $this->onValidatedResponse($definition, $prepared, $response, $validated);

        return $validated;
    }

    /** @return array<string, string> */
    protected function credentialHeaders(OperationDefinition $definition, #[\SensitiveParameter] PreparedContractRequest $request): array
    {
        return [];
    }

    protected function onResponseStatus(OperationDefinition $definition, int $status): void {}

    protected function onValidatedResponse(OperationDefinition $definition, #[\SensitiveParameter] PreparedContractRequest $request, #[\SensitiveParameter] HttpResponse $response, ContractResponse $validated): void {}
}
