<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Tests\Client;

use Digitalygo\Envai\Client\OperationInventory;
use Digitalygo\Envai\Configuration\SensitiveString;
use Digitalygo\Envai\Contract\BillingServiceClient;
use Digitalygo\Envai\Contract\BillingSigningSecret;
use Digitalygo\Envai\Contract\ContractOperation;
use Digitalygo\Envai\Contract\ContractResponse;
use Digitalygo\Envai\Contract\ContractSchema;
use Digitalygo\Envai\Contract\ContractScope;
use Digitalygo\Envai\Contract\HumanSessionClient;
use Digitalygo\Envai\Contract\InternalServiceClient;
use Digitalygo\Envai\Contract\InternalServiceCredential;
use Digitalygo\Envai\Contract\JsonBody;
use Digitalygo\Envai\Contract\PublicCallbackClient;
use Digitalygo\Envai\Contract\RawCallbackBody;
use Digitalygo\Envai\Contract\ScopedOrigin;
use Digitalygo\Envai\Contract\SessionCookieJar;
use Digitalygo\Envai\Exceptions\TransportException;
use Digitalygo\Envai\Http\AuthenticationMode;
use Digitalygo\Envai\Http\HttpResponse;
use Digitalygo\Envai\Http\MultipartBody;
use Digitalygo\Envai\Http\MultipartField;
use Digitalygo\Envai\Http\MultipartFile;
use Digitalygo\Envai\Http\RetrySafety;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ScopedContractClientsTest extends TestCase
{
    private const ORIGIN = 'https://example.test';

    private const BILLING_SECRET = 'fixture-billing-signing-material-32-bytes-or-more';

    private const INTERNAL = 'fixture-internal-token';

    public function test_full_pinned_inventory_and_actual_callable_union(): void
    {
        $fixture = json_decode(file_get_contents(__DIR__.'/../fixtures/current-server/operations.json'), true, 512, JSON_THROW_ON_ERROR);
        $ids = array_column($fixture, 'id');
        $cases = array_map(static fn (ContractOperation $operation): string => $operation->value, ContractOperation::cases());
        sort($ids);
        sort($cases);
        self::assertSame($ids, $cases);
        self::assertCount(151, $cases);
        $schema = new ContractSchema;
        $scopes = [ContractScope::HumanSession->value => [HumanSessionClient::class, 100], ContractScope::PublicCallback->value => [PublicCallbackClient::class, 9], ContractScope::InternalService->value => [InternalServiceClient::class, 2], ContractScope::BillingService->value => [BillingServiceClient::class, 4]];
        $union = array_diff(array_keys(OperationInventory::OPERATIONS), ['createApiKey', 'listApiKeys', 'deleteApiKey']);
        foreach ($scopes as $scope => [$class, $count]) {
            $operations = $schema->operations(ContractScope::from($scope));
            self::assertCount($count, $operations);
            foreach ($operations as $operation) {
                self::assertTrue(method_exists($class, $operation->value));
                if (! in_array($operation->value, ['createImageGeneration', 'uploadImage'], true) || $scope !== ContractScope::HumanSession->value) {
                    $union[] = $operation->value;
                }
            }
        }
        $union = array_values(array_unique($union));
        sort($union);
        self::assertSame($ids, $union);
    }

    #[DataProvider('operationCases')]
    public function test_every_named_scoped_operation_uses_exact_wire_and_validates_response(\stdClass $case): void
    {
        $transport = new FakeTransport;
        $client = match ($case->scope) {
            'human' => new HumanSessionClient(self::ORIGIN, $transport),
            'public' => new PublicCallbackClient(self::ORIGIN, $transport),
            'internal' => new InternalServiceClient(self::ORIGIN, new InternalServiceCredential(new SensitiveString(self::INTERNAL)), transport: $transport),
            'billing' => new BillingServiceClient(self::ORIGIN, new BillingSigningSecret(new SensitiveString(self::BILLING_SECRET)), transport: $transport),
        };
        $method = new \ReflectionMethod($client, $case->id);
        if ($case->paidStub) {
            try {
                $method->invokeArgs($client, self::arguments($case, $method));
                self::fail('Paid human operation dispatched.');
            } catch (\LogicException) {
                self::assertSame([], $transport->requests);
            }

            return;
        }
        $offset = 0;
        if ($client instanceof HumanSessionClient && $case->id !== 'getAuthCsrf') {
            $transport->queueResponse(self::csrfResponse());
            $client->getAuthCsrf();
            $offset = 1;
            if (! in_array($case->id, ['registerUser', 'registerFromInvitation', 'login', 'forgotPassword', 'resetPassword', 'resolveInvitation', 'verifyEmail'], true)) {
                foreach (self::operationCases() as $id => [$login]) {
                    if ($id === 'login') {
                        $transport->queueResponse(new HttpResponse($login->status, ['content-type' => $login->media, 'set-cookie' => 'fixture_session=authenticated-cookie; Path=/; Secure; HttpOnly'], json_encode($login->response, JSON_THROW_ON_ERROR)));
                        $client->login(JsonBody::object((array) $login->body));
                        break;
                    }
                }
                $transport->queueResponse(self::csrfResponse('authenticated-cookie', 'synthetic-csrf-token2'));
                $client->getAuthCsrf();
                $offset = 3;
            }
        }
        $responseBody = $case->media ?? null;
        if ($responseBody === 'application/json') {
            $body = json_encode($case->response, JSON_THROW_ON_ERROR);
        } elseif ($responseBody !== null) {
            $body = 'synthetic-binary';
        } else {
            $body = '';
        }
        $headers = $responseBody !== null ? ['content-type' => $responseBody] : [];
        if ($case->id === 'login') {
            $headers['set-cookie'] = 'fixture_session=authenticated-cookie; Path=/; Secure; HttpOnly';
        } elseif ($case->id === 'getAuthCsrf') {
            $headers['set-cookie'] = 'fixture_session=synthetic-cookie; Path=/; Secure; HttpOnly';
        }
        $transport->queueResponse(new HttpResponse($case->status, $headers, $body));
        $result = $method->invokeArgs($client, self::arguments($case, $method));
        self::assertInstanceOf(ContractResponse::class, $result);
        self::assertSame($case->status, $result->status);
        self::assertSame($body, $result->bytes());
        self::assertCount($offset + 1, $transport->requests);
        $request = $transport->requests[$offset];
        $path = $case->template;
        foreach (get_object_vars($case->path) as $name => $value) {
            $path = str_replace('{'.$name.'}', rawurlencode((string) $value), $path);
        }
        if (! str_starts_with($path, '/.well-known/') && ! str_starts_with($path, '/internal/v1/billing/')) {
            $path = '/api/v1'.$path;
        }
        $query = http_build_query((array) $case->query, '', '&', PHP_QUERY_RFC3986);
        self::assertSame(self::ORIGIN.$path.($query === '' ? '' : '?'.$query), $request->uri);
        self::assertSame($case->method, $request->method);
        self::assertSame(AuthenticationMode::None, $request->auth);
        self::assertSame(RetrySafety::NeverRetry, $request->retrySafety);
        foreach ((array) $case->headers as $name => $value) {
            self::assertSame([(string) $value], $request->headers[strtolower($name)] ?? null);
        }
        if ($case->scope === 'human') {
            self::assertArrayNotHasKey('authorization', $request->headers);
            if ($offset > 0) {
                self::assertSame(['fixture_session='.($offset === 3 ? 'authenticated-cookie' : 'synthetic-cookie')], $request->headers['cookie'] ?? null);
            }
            if ($case->method !== 'GET') {
                self::assertSame([$offset === 3 ? 'synthetic-csrf-token2' : 'synthetic-csrf-token'], $request->headers['x-csrf-token'] ?? null);
            }
        } elseif ($case->scope === 'internal') {
            self::assertSame(['Bearer '.self::INTERNAL], $request->headers['authorization'] ?? null);
            self::assertArrayNotHasKey('cookie', $request->headers);
        } elseif ($case->scope === 'billing') {
            self::assertArrayNotHasKey('authorization', $request->headers);
            self::assertArrayNotHasKey('cookie', $request->headers);
            self::assertSame(['envai-billing'], $request->headers['x-envai-billing-audience']);
            $canonical = implode("\n", ['envai-billing', $request->headers['x-envai-billing-timestamp'][0], $request->headers['x-envai-billing-nonce'][0], 'POST', $path, hash('sha256', $request->body)]);
            self::assertSame([hash_hmac('sha256', $canonical, self::BILLING_SECRET)], $request->headers['x-envai-billing-signature']);
        } else {
            self::assertArrayNotHasKey('authorization', $request->headers);
            self::assertArrayNotHasKey('cookie', $request->headers);
            self::assertArrayNotHasKey('x-csrf-token', $request->headers);
        }
        if (isset($case->body) && ($case->requestMedia ?? null) === 'application/json') {
            self::assertSame(json_encode($case->body, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), $request->body);
        }
    }

    public static function nullableCases(): iterable
    {
        $fields = [
            'createProject' => ['description'], 'updateProject' => ['description'],
            'createCompanyBillingTopup' => ['consent_version'], 'updateCompanyAutoRecharge' => ['amount', 'threshold', 'consent_version'],
            'reserveBilling' => ['chat_id', 'claim_token', 'claim_fence'],
            'settleBilling' => ['chat_id', 'claim_token', 'claim_fence', 'observation_id'],
            'releaseBilling' => ['chat_id', 'claim_token', 'claim_fence'],
        ];
        foreach (self::operationCases() as $id => [$case]) {
            if (isset($fields[$id])) {
                foreach ([false, true] as $explicit) {
                    $copy = clone $case;
                    $copy->body = clone $case->body;
                    foreach ($fields[$id] as $field) {
                        if ($explicit) {
                            $copy->body->{$field} = null;
                        } else {
                            unset($copy->body->{$field});
                        }
                    }
                    yield $id.($explicit ? '-null' : '-omitted') => [$copy];
                }
            }
        }
    }

    #[DataProvider('nullableCases')]
    public function test_nullable_fields_preserve_explicit_null_and_omission_on_wire(\stdClass $case): void
    {
        $this->test_every_named_scoped_operation_uses_exact_wire_and_validates_response($case);
    }

    public function test_guest_session_never_sends_authenticated_operations_or_mutations_without_csrf(): void
    {
        $transport = new FakeTransport;
        $client = new HumanSessionClient(self::ORIGIN, $transport);
        try {
            $client->login(JsonBody::object(['email' => 'qa@example.test', 'password' => 'fixture-only-password']));
            self::fail('Unauthenticated mutation sent.');
        } catch (\LogicException) {
            self::assertSame([], $transport->requests);
        }
        $transport->queueResponse(self::csrfResponse());
        $client->getAuthCsrf();
        try {
            $client->getAuthenticatedUser();
            self::fail('A guest cookie became an authenticated session.');
        } catch (\LogicException) {
            self::assertCount(1, $transport->requests);
        }
        $transport->queueException(new \RuntimeException('SECRET-FIXTURE-NEVER-EXPOSE'));
        try {
            $client->login(JsonBody::object(['email' => 'qa@example.test', 'password' => 'fixture-only-password']));
            self::fail('Unexpected success.');
        } catch (TransportException $error) {
            self::assertSame('Scoped operation transport failed.', $error->getMessage());
            self::assertNull($error->getPrevious());
        }
        try {
            $client->login(JsonBody::object(['email' => 'qa@example.test', 'password' => 'fixture-only-password']));
            self::fail('Uncertain login reused stale CSRF.');
        } catch (\LogicException) {
            self::assertCount(2, $transport->requests);
        }
    }

    public function test_scope_origin_and_credentials_are_not_interchangeable(): void
    {
        foreach (['http://example.test', 'https://user@example.test', 'https://example.test/path', 'https://example.test?x=1', 'https://example.test/#x'] as $origin) {
            try {
                new PublicCallbackClient($origin);
                self::fail('Unsafe origin accepted.');
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
        try {
            new InternalServiceCredential(new SensitiveString('envai_sk_fixture'));
            self::fail('Project key accepted on internal surface.');
        } catch (\InvalidArgumentException) {
            self::assertTrue(true);
        }
        try {
            new InternalServiceClient('http://control-plane', new InternalServiceCredential(new SensitiveString(self::INTERNAL)));
            self::fail('Private HTTP enabled implicitly.');
        } catch (\InvalidArgumentException) {
            self::assertTrue(true);
        }
    }

    public function test_cookie_scope_path_expiry_and_secure_boundaries(): void
    {
        $jar = new SessionCookieJar(new ScopedOrigin(self::ORIGIN));
        $jar->absorb(['a=one; Domain=example.test; Path=/api; Secure', 'b=two; Domain=other.test; Path=/', 'c=three; Domain=test; Path=/', 'd=four; Path=/api/private', 'e=five; Path=/api; Max-Age=0', 'f=six; Path=/api; Expires=Thu, 01 Jan 1970 00:00:00 GMT'], '/api/v1/auth/csrf');
        self::assertSame('d=four; a=one', $jar->header('/api/private/a'));
        self::assertSame('a=one', $jar->header('/api/v1'));
        self::assertSame('', $jar->header('/api-other'));
        $jar->absorb(['a=gone; Path=/api; Max-Age=0'], '/api/v1');
        self::assertSame('', $jar->header('/api/v1'));
        $loopback = new SessionCookieJar(new ScopedOrigin('http://127.0.0.1'));
        $loopback->absorb(['a=one; Path=/; Secure', 'b=two; Path=/'], '/api/v1');
        self::assertSame('b=two', $loopback->header('/api/v1'));
    }

    public static function operationCases(): iterable
    {
        $fixtures = json_decode(file_get_contents(__DIR__.'/../fixtures/scoped-contract-requests.json'), false, 512, JSON_THROW_ON_ERROR);
        foreach ($fixtures as $case) {
            yield $case->id => [$case];
        }
    }

    /** @return list<mixed> */
    private static function arguments(\stdClass $case, \ReflectionMethod $method): array
    {
        $path = [];
        foreach (get_object_vars($case->path) as $name => $value) {
            $path[lcfirst(str_replace(' ', '', ucwords(str_replace('_', ' ', $name))))] = $value;
        }
        $arguments = [];
        foreach ($method->getParameters() as $parameter) {
            $name = $parameter->getName();
            if (array_key_exists($name, $path)) {
                $arguments[] = (string) $path[$name];
            } elseif ($name === 'headers' || $name === 'query') {
                $arguments[] = (array) $case->{$name};
            } elseif ($name === 'body') {
                $arguments[] = match ($case->requestMedia) {
                    'multipart/form-data' => self::multipart($case->body),
                    'application/octet-stream' => new RawCallbackBody("fixture\x00\xff"),
                    default => in_array($case->id, ['handleProviderWebhook', 'receiveStripeBillingWebhook'], true) ? new RawCallbackBody(json_encode($case->body, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)) : JsonBody::raw(json_encode($case->body, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)),
                };
            } else {
                self::fail('Unrecognized generated operation parameter.');
            }
        }

        return $arguments;
    }

    private static function multipart(\stdClass $body): MultipartBody
    {
        $parts = [];
        foreach (get_object_vars($body) as $name => $value) {
            foreach (is_array($value) ? $value : [$value] as $i => $entry) {
                $field = is_array($value) ? $name.'['.$i.']' : $name;
                $parts[] = $entry === '__BINARY__' ? MultipartFile::fromContents($field, 'synthetic', 'image.png', 'image/png') : new MultipartField($field, is_bool($entry) ? ($entry ? 'true' : 'false') : (string) $entry);
            }
        }

        return new MultipartBody($parts);
    }

    private static function csrfResponse(string $cookie = 'synthetic-cookie', string $token = 'synthetic-csrf-token'): HttpResponse
    {
        return new HttpResponse(200, ['content-type' => 'application/json', 'set-cookie' => 'fixture_session='.$cookie.'; Path=/; Secure; HttpOnly'], json_encode(['data' => ['csrf_token' => $token]], JSON_THROW_ON_ERROR));
    }
}
