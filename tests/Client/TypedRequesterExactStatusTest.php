<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Tests\Client;

use Digitalygo\Envai\Client\Internal\TypedRequester;
use Digitalygo\Envai\Exceptions\AccessDeniedException;
use Digitalygo\Envai\Exceptions\ApiException;
use Digitalygo\Envai\Exceptions\AuthenticationException;
use Digitalygo\Envai\Exceptions\ConflictException;
use Digitalygo\Envai\Exceptions\NotFoundException;
use Digitalygo\Envai\Exceptions\PaymentRequiredException;
use Digitalygo\Envai\Exceptions\RateLimitException;
use Digitalygo\Envai\Exceptions\ServerException;
use Digitalygo\Envai\Exceptions\ValidationException;
use Digitalygo\Envai\Http\AuthenticationMode;
use Digitalygo\Envai\Http\Client\EnvelopeMode;
use Digitalygo\Envai\Http\Client\RequestExecutor;
use Digitalygo\Envai\Http\Client\UriResolver;
use Digitalygo\Envai\Http\HttpResponse;
use Digitalygo\Envai\Http\RetrySafety;
use Digitalygo\Envai\Tests\Http\Client\FakeTransport;
use Digitalygo\Envai\Tests\Http\Client\TestAck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Exact-status calls (opt-in protected sends with expected 202 and
 * dictionary recovery with expected 200) must be status-first: a
 * non-matching HTTP status is mapped from the status alone, before
 * the legacy ErrorMapper can embed the untrusted body or headers.
 * Calls without an expected status keep the legacy diagnostics.
 */
final class TypedRequesterExactStatusTest extends TestCase
{
    private const SENTINEL = 'FIXTURE_SENTINEL_7C9E';

    private function requester(FakeTransport $transport): TypedRequester
    {
        $uris = new UriResolver('https://api.envai.dev');

        return new TypedRequester(new RequestExecutor($transport, $uris), $uris);
    }

    /** @return array<string, list<string>> */
    private function sentinelHeaders(): array
    {
        return [
            'content-type' => ['application/json'],
            'x-request-id' => [self::SENTINEL],
            'x-fixture-secret' => [self::SENTINEL],
            'retry-after' => [self::SENTINEL],
        ];
    }

    private function structuredBody(string $type = 'not_found'): string
    {
        return (string) json_encode([
            'error' => [
                'type' => $type,
                'code' => self::SENTINEL,
                'message' => self::SENTINEL,
                'details' => self::SENTINEL,
                'trace' => self::SENTINEL,
            ],
        ]);
    }

    private function assertSentinelRedacted(ApiException $exception): void
    {
        self::assertStringNotContainsString(self::SENTINEL, $exception->getMessage());
        self::assertStringNotContainsString(self::SENTINEL, (string) json_encode($exception->context()));
        self::assertStringNotContainsString(self::SENTINEL, (string) json_encode($exception->apiError));
        self::assertSame([], $exception->headers);
        self::assertNull($exception->getPrevious());
        self::assertNull($exception->requestId());
        self::assertNotNull($exception->apiError);
        self::assertNull($exception->apiError->code);
        self::assertNull($exception->apiError->details);
        self::assertNull($exception->apiError->extra);
        self::assertStringNotContainsString(self::SENTINEL, $exception->apiError->message);
    }

    /**
     * @return iterable<string, array{int, class-string, string}>
     */
    public static function exactStatusMappingProvider(): iterable
    {
        yield '400' => [400, ApiException::class, 'invalid_request'];
        yield '401' => [401, AuthenticationException::class, 'unauthenticated'];
        yield '402' => [402, PaymentRequiredException::class, 'invalid_request'];
        yield '403' => [403, AccessDeniedException::class, 'access_denied'];
        yield '404' => [404, NotFoundException::class, 'not_found'];
        yield '409' => [409, ConflictException::class, 'conflict'];
        yield '410' => [410, ApiException::class, 'invalid_request'];
        yield '422' => [422, ValidationException::class, 'validation_error'];
        yield '429' => [429, RateLimitException::class, 'too_many_requests'];
        yield '500' => [500, ServerException::class, 'server_error'];
        yield '503' => [503, ServerException::class, 'server_error'];
    }

    /**
     * @param  class-string  $expectedClass
     */
    #[DataProvider('exactStatusMappingProvider')]
    public function test_exact_status_request_redacts_structured_error_by_status_only(int $status, string $expectedClass, string $expectedType): void
    {
        $transport = new FakeTransport;
        // Deliberately mismatched envelope type: status must win.
        $transport->queueResponse(new HttpResponse($status, $this->sentinelHeaders(), $this->structuredBody('not_found')));

        try {
            $this->requester($transport)->request(
                'POST',
                '/atp/v3/chats/cht_1/messages',
                [],
                ['message' => 'hi'],
                TestAck::class,
                EnvelopeMode::TopLevel,
                AuthenticationMode::Bearer,
                RetrySafety::NeverRetry,
                expectedStatus: 202,
            );
            self::fail('Non-202 protected send was accepted: '.$status);
        } catch (ApiException $e) {
            self::assertInstanceOf($expectedClass, $e, (string) $status);
            self::assertSame($status, $e->httpStatus, (string) $status);
            self::assertSame('Envai API responded with HTTP '.$status.'.', $e->getMessage(), (string) $status);
            self::assertSame($expectedType, $e->apiError->type, (string) $status);
            $this->assertSentinelRedacted($e);
            if ($e instanceof RateLimitException) {
                self::assertNull($e->retryAfterSeconds);
            }
        }
        self::assertCount(1, $transport->requests);
    }

    /**
     * @param  class-string  $expectedClass
     */
    #[DataProvider('exactStatusMappingProvider')]
    public function test_exact_status_payload_redacts_structured_error_by_status_only(int $status, string $expectedClass, string $expectedType): void
    {
        $transport = new FakeTransport;
        $transport->queueResponse(new HttpResponse($status, $this->sentinelHeaders(), $this->structuredBody('not_found')));

        try {
            $this->requester($transport)->payload('GET', '/atp/v3/chats/cht_1/dictionary', [], null, expectedStatus: 200);
            self::fail('Non-200 dictionary recovery was accepted: '.$status);
        } catch (ApiException $e) {
            self::assertInstanceOf($expectedClass, $e, (string) $status);
            self::assertSame($status, $e->httpStatus, (string) $status);
            self::assertSame('Envai API responded with HTTP '.$status.'.', $e->getMessage(), (string) $status);
            self::assertSame($expectedType, $e->apiError->type, (string) $status);
            $this->assertSentinelRedacted($e);
            if ($e instanceof RateLimitException) {
                self::assertNull($e->retryAfterSeconds);
            }
        }
        self::assertCount(1, $transport->requests);
    }

    public function test_exact_status_request_and_payload_redact_unstructured_errors(): void
    {
        foreach ([404, 410, 429, 500] as $status) {
            $transport = new FakeTransport;
            $transport->queueResponse(new HttpResponse($status, $this->sentinelHeaders(), 'plain '.self::SENTINEL.' body'));
            try {
                $this->requester($transport)->request(
                    'POST',
                    '/atp/v3/chats/cht_1/messages',
                    [],
                    ['message' => 'hi'],
                    TestAck::class,
                    EnvelopeMode::TopLevel,
                    AuthenticationMode::Bearer,
                    RetrySafety::NeverRetry,
                    expectedStatus: 202,
                );
                self::fail('Unstructured protected send error was accepted: '.$status);
            } catch (ApiException $e) {
                self::assertSame($status, $e->httpStatus, (string) $status);
                $this->assertSentinelRedacted($e);
            }

            $transport = new FakeTransport;
            $transport->queueResponse(new HttpResponse($status, $this->sentinelHeaders(), 'plain '.self::SENTINEL.' body'));
            try {
                $this->requester($transport)->payload('GET', '/atp/v3/chats/cht_1/dictionary', [], null, expectedStatus: 200);
                self::fail('Unstructured dictionary error was accepted: '.$status);
            } catch (ApiException $e) {
                self::assertSame($status, $e->httpStatus, (string) $status);
                $this->assertSentinelRedacted($e);
            }
        }
    }

    public function test_exact_status_unexpected_success_and_redirect_stay_sanitized(): void
    {
        foreach ([200, 201, 301, 302] as $status) {
            $transport = new FakeTransport;
            $transport->queueResponse(new HttpResponse($status, $this->sentinelHeaders(), $this->structuredBody()));

            try {
                $this->requester($transport)->request(
                    'POST',
                    '/atp/v3/chats/cht_1/messages',
                    [],
                    ['message' => 'hi'],
                    TestAck::class,
                    EnvelopeMode::TopLevel,
                    AuthenticationMode::Bearer,
                    RetrySafety::NeverRetry,
                    expectedStatus: 202,
                );
                self::fail('Unexpected non-202 protected send was accepted: '.$status);
            } catch (ApiException $e) {
                self::assertSame(ApiException::class, $e::class, (string) $status);
                self::assertSame($status, $e->httpStatus, (string) $status);
                self::assertSame('invalid_request', $e->apiError->type, (string) $status);
                $this->assertSentinelRedacted($e);
            }
        }

        foreach ([201, 204, 301, 302] as $status) {
            $transport = new FakeTransport;
            $transport->queueResponse(new HttpResponse($status, $this->sentinelHeaders(), $this->structuredBody()));

            try {
                $this->requester($transport)->payload('GET', '/atp/v3/chats/cht_1/dictionary', [], null, expectedStatus: 200);
                self::fail('Unexpected non-200 dictionary response was accepted: '.$status);
            } catch (ApiException $e) {
                self::assertSame(ApiException::class, $e::class, (string) $status);
                self::assertSame($status, $e->httpStatus, (string) $status);
                self::assertSame('invalid_request', $e->apiError->type, (string) $status);
                $this->assertSentinelRedacted($e);
            }
        }
    }

    public function test_exact_status_successful_ack_and_payload_still_decode(): void
    {
        $transport = new FakeTransport;
        $transport->queueResponse(new HttpResponse(202, [], (string) json_encode(['status' => 'accepted', 'turn_id' => 'cmpl_1'])));

        $ack = $this->requester($transport)->request(
            'POST',
            '/atp/v3/chats/cht_1/messages',
            [],
            ['message' => 'hi'],
            TestAck::class,
            EnvelopeMode::TopLevel,
            AuthenticationMode::Bearer,
            RetrySafety::NeverRetry,
            expectedStatus: 202,
        );

        self::assertInstanceOf(TestAck::class, $ack);
        self::assertSame('accepted', $ack->status);
        self::assertSame('cmpl_1', $ack->turnId);

        $transport = new FakeTransport;
        $transport->queueResponse(new HttpResponse(200, [], (string) json_encode(['chat_id' => 'cht_1', 'dictionary' => [], 'dictionary_revision' => 1])));

        $payload = $this->requester($transport)->payload('GET', '/atp/v3/chats/cht_1/dictionary', [], null, expectedStatus: 200);

        self::assertSame('cht_1', $payload['chat_id']);
    }

    public function test_default_request_preserves_legacy_error_diagnostics(): void
    {
        $transport = new FakeTransport;
        $transport->queueResponse(new HttpResponse(500, $this->sentinelHeaders(), $this->structuredBody('server_error')));

        try {
            $this->requester($transport)->request('POST', '/atp/v3/chats/cht_1/messages', [], ['message' => 'hi'], TestAck::class, EnvelopeMode::TopLevel);
            self::fail('Legacy error was accepted.');
        } catch (ServerException $e) {
            self::assertSame(self::SENTINEL, $e->getMessage());
            self::assertSame(self::SENTINEL, $e->apiError->code);
            self::assertSame(self::SENTINEL, $e->apiError->details);
            self::assertSame(['trace' => self::SENTINEL], $e->apiError->extra);
            self::assertSame([self::SENTINEL], $e->headers['x-fixture-secret']);
            self::assertSame(self::SENTINEL, $e->requestId());
        }

        $transport = new FakeTransport;
        $transport->queueResponse(new HttpResponse(500, [], 'plain '.self::SENTINEL.' body'));

        try {
            $this->requester($transport)->payload('GET', '/tools', [], null);
            self::fail('Legacy unstructured error was accepted.');
        } catch (ServerException $e) {
            self::assertSame('plain '.self::SENTINEL.' body', $e->apiError->details);
        }
    }
}
