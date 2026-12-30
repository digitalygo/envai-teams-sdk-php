<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Contract;

use Digitalygo\Envai\Configuration\SensitiveString;
use Digitalygo\Envai\Contract\Generated\HumanSessionOperations;
use Digitalygo\Envai\Contracts\HttpTransport;
use Digitalygo\Envai\Exceptions\ProtocolViolationException;
use Digitalygo\Envai\Http\HttpResponse;

/** Explicit human cookie/CSRF client. No API key, automatic login, refresh or mutation replay. */
final class HumanSessionClient extends ScopedHttpClient
{
    use HumanSessionOperations;

    private SessionCookieJar $cookies;

    private ?SensitiveString $csrf = null;

    private bool $authenticated = false;

    private ?string $priorLoginCookieDigest = null;

    public function __construct(#[\SensitiveParameter] string $origin, ?HttpTransport $transport = null)
    {
        parent::__construct(new ScopedOrigin($origin), ContractScope::HumanSession, $transport);
        $this->cookies = new SessionCookieJar($this->origin);
    }

    protected function credentialHeaders(OperationDefinition $definition, #[\SensitiveParameter] PreparedContractRequest $request): array
    {
        $cookie = $this->cookies->header($request->wirePath);
        $headers = ['origin' => $this->origin->origin];
        if ($cookie !== '') {
            $headers['cookie'] = $cookie;
        }
        if (! $definition->guest && (! $this->authenticated || $cookie === '')) {
            throw new \LogicException('Acquire a human session before calling this operation.');
        }
        if ($definition->operation === ContractOperation::GetAuthCsrf) {
            $this->csrf = null;
        }
        if (! in_array($request->method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            if ($this->csrf === null || $cookie === '') {
                throw new \LogicException('Acquire CSRF with getAuthCsrf before a human mutation.');
            }
            $headers['x-csrf-token'] = $this->csrf->reveal();
            if ($definition->operation === ContractOperation::Login) {
                $this->priorLoginCookieDigest = hash('sha256', $cookie);
            }
            if (in_array($definition->operation, [ContractOperation::Login, ContractOperation::Logout, ContractOperation::RegisterUser, ContractOperation::RegisterFromInvitation, ContractOperation::ResetPassword], true)) {
                $this->csrf = null;
                $this->authenticated = false;
            }
            if ($definition->operation === ContractOperation::Logout) {
                $this->cookies->clear();
            }
        }

        return $headers;
    }

    protected function onResponseStatus(OperationDefinition $definition, int $status): void
    {
        if (in_array($status, [401, 419], true)) {
            $this->csrf = null;
            if ($status === 401) {
                $this->cookies->clear();
                $this->authenticated = false;
            }
        }
    }

    protected function onValidatedResponse(OperationDefinition $definition, #[\SensitiveParameter] PreparedContractRequest $request, #[\SensitiveParameter] HttpResponse $response, ContractResponse $validated): void
    {
        if ($definition->operation === ContractOperation::Logout) {
            $this->cookies->clear();
            $this->csrf = null;
            $this->authenticated = false;

            return;
        }
        $this->cookies->absorb($response->headerValues('set-cookie'), $request->wirePath);
        if ($definition->operation === ContractOperation::Login) {
            $cookie = $this->cookies->header($request->wirePath);
            $this->authenticated = $cookie !== '' && ! hash_equals($this->priorLoginCookieDigest ?? '', hash('sha256', $cookie));
            $this->priorLoginCookieDigest = null;
            if (! $this->authenticated) {
                $this->cookies->clear();
                throw new ProtocolViolationException('Scoped login did not establish a rotated session.');
            }
        }
        if ($definition->operation === ContractOperation::GetAuthCsrf) {
            $this->csrf = null;
            $value = $validated->json();
            $data = $value instanceof \stdClass ? ($value->data ?? null) : null;
            $token = $data instanceof \stdClass ? ($data->csrf_token ?? null) : null;
            if (! is_string($token) || $token === '' || strlen($token) > 1024 || preg_match('/[\x00-\x20\x7f]/', $token) === 1 || $this->cookies->header($request->wirePath) === '') {
                throw new ProtocolViolationException('Scoped CSRF bootstrap did not establish a session.');
            }
            $this->csrf = new SensitiveString($token);
        }
    }
}
