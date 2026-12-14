<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Tests\Client;

use Digitalygo\Envai\Client\EnvaiClient;
use Digitalygo\Envai\Configuration\EnvaiConfig;
use Digitalygo\Envai\Configuration\SensitiveString;
use Digitalygo\Envai\Exceptions\AccessDeniedException;
use Digitalygo\Envai\Exceptions\ApiException;
use Digitalygo\Envai\Exceptions\ContractCompatibilityException;
use Digitalygo\Envai\Exceptions\TransportException;
use Digitalygo\Envai\Exceptions\UnsupportedCapabilityException;
use Digitalygo\Envai\Http\HttpResponse;
use Digitalygo\Envai\Models\Chat\ChatMessageRequest;
use Digitalygo\Envai\Tests\Wiki\ContractTestTransport;
use PHPUnit\Framework\TestCase;

/**
 * The capability negotiation of a protected send is not a safe channel for
 * server text.
 *
 * A failed negotiation is classified from the HTTP status alone and carries a
 * stable local diagnostic: no returned code, message, details or header
 * value reaches the caller and the untrusted failure is never kept as a
 * previous chain. The protected POST itself keeps its existing sanitization.
 */
final class ProtectedSendNegotiationTest extends TestCase
{
    private const CHAT = 'cht_01j5abcdefghjkmnpqrstvwxyz';

    private const SECRET = 'SECRET-RETURNED-VALUE';

    private function client(ContractTestTransport $transport): EnvaiClient
    {
        return new EnvaiClient(new EnvaiConfig(
            baseUrl: 'https://envai.example',
            apiKey: new SensitiveString('synthetic'),
            contractVersion: 3,
        ), $transport);
    }

    private function send(ContractTestTransport $transport): void
    {
        $this->client($transport)->chats()->sendMessage(
            self::CHAT,
            new ChatMessageRequest('read this', anonymize: true),
            'idem-protected',
        );
    }

    /** @param array<string, mixed> $error */
    private function failure(int $status, array $error): HttpResponse
    {
        return new HttpResponse($status, [
            'X-Envai-Contract-Version' => '3',
            'X-Request-Id' => self::SECRET.'-request-id',
            'Set-Cookie' => self::SECRET.'-cookie',
        ], (string) json_encode(['error' => $error]));
    }

    private function assertSanitized(\Throwable $exception): void
    {
        self::assertNull($exception->getPrevious(), 'A sanitized failure must not chain the untrusted failure.');
        self::assertStringNotContainsString(self::SECRET, $exception->getMessage());
        self::assertStringNotContainsString(self::SECRET, (string) json_encode($exception->context()));
        if ($exception instanceof ApiException) {
            self::assertSame([], $exception->headers, 'No returned header may reach the caller.');
            self::assertNull($exception->requestId());
            self::assertNull($exception->apiError?->code);
            self::assertNull($exception->apiError?->details);
            self::assertStringNotContainsString(self::SECRET, (string) $exception->apiError?->message);
        }
    }

    public function test_a_failed_negotiation_is_classified_from_the_status_alone(): void
    {
        $transport = new ContractTestTransport;
        $transport->responses = [$this->failure(403, [
            'type' => 'access_denied',
            'code' => self::SECRET.'-code',
            'message' => self::SECRET.'-message',
            'details' => ['leak' => self::SECRET.'-details'],
        ])];

        try {
            $this->send($transport);
            self::fail('A failed capability negotiation surfaced an unsanitized error.');
        } catch (AccessDeniedException $exception) {
            $this->assertSanitized($exception);
            self::assertSame(403, $exception->httpStatus);
            self::assertSame('access_denied', $exception->apiError?->type);
        }

        // Only the advertisement: no protected message reached the wire.
        self::assertCount(1, $transport->requests);
        self::assertSame('GET', $transport->requests[0]->method);
    }

    public function test_a_server_error_negotiation_keeps_the_status_taxonomy(): void
    {
        $transport = new ContractTestTransport;
        $transport->responses = [$this->failure(500, [
            'type' => 'server_error',
            'code' => self::SECRET.'-code',
            'message' => self::SECRET.'-message',
        ])];

        try {
            $this->send($transport);
            self::fail('A failed capability negotiation surfaced an unsanitized error.');
        } catch (ApiException $exception) {
            $this->assertSanitized($exception);
            self::assertSame(500, $exception->httpStatus);
            self::assertSame('server_error', $exception->apiError?->type);
        }

        self::assertCount(1, $transport->requests);
    }

    public function test_a_transport_failure_of_the_negotiation_carries_no_context(): void
    {
        $transport = new ContractTestTransport;
        $transport->responses = [new TransportException(
            'cURL transport error 7 while requesting https://envai.example',
            ['curl_errno' => 7, 'leak' => self::SECRET],
        )];

        try {
            $this->send($transport);
            self::fail('A failed capability negotiation surfaced an unsanitized error.');
        } catch (TransportException $exception) {
            $this->assertSanitized($exception);
            self::assertSame([], $exception->context());
        }

        self::assertCount(1, $transport->requests);
    }

    public function test_a_contract_failure_of_the_negotiation_is_a_fixed_diagnostic(): void
    {
        $transport = new ContractTestTransport;
        $transport->responses = [new HttpResponse(200, ['X-Envai-Contract-Version' => '3'], (string) json_encode([
            'protocol_version' => 2,
            'contract_version' => 2,
            'supported_contract_versions' => [2],
            'legacy_v2_mode' => 'historical_reads_replay_only',
            'families' => [],
            'event_types' => [],
            'tool_kinds' => [],
            'features' => ['pii_anonymization'],
            'leak' => self::SECRET,
        ]))];

        try {
            $this->send($transport);
            self::fail('A contract failure of the negotiation surfaced the untrusted answer.');
        } catch (ContractCompatibilityException $exception) {
            $this->assertSanitized($exception);
            self::assertStringContainsString('capability negotiation', $exception->getMessage());
        }

        self::assertCount(1, $transport->requests);
    }

    public function test_a_missing_capability_keeps_its_static_diagnostic(): void
    {
        $transport = new ContractTestTransport;
        $transport->responses = [new HttpResponse(200, ['X-Envai-Contract-Version' => '3'], (string) json_encode([
            'protocol_version' => 3,
            'contract_version' => 3,
            'supported_contract_versions' => [2, 3],
            'legacy_v2_mode' => 'historical_reads_replay_only',
            'families' => [],
            'event_types' => [],
            'tool_kinds' => [],
            'features' => [],
        ]))];

        try {
            $this->send($transport);
            self::fail('A protected send was accepted without the advertised capability.');
        } catch (UnsupportedCapabilityException $exception) {
            self::assertSame('Server does not advertise pii_anonymization.', $exception->getMessage());
            self::assertNull($exception->getPrevious());
        }

        self::assertCount(1, $transport->requests);
    }
}
