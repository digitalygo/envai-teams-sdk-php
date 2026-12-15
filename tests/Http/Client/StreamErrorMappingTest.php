<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Tests\Http\Client;

use Digitalygo\Envai\Client\EnvaiClient;
use Digitalygo\Envai\Configuration\EnvaiConfig;
use Digitalygo\Envai\Configuration\SensitiveString;
use Digitalygo\Envai\Exceptions\ApiException;
use Digitalygo\Envai\Exceptions\ContractCompatibilityException;
use Digitalygo\Envai\Exceptions\NotFoundException;
use Digitalygo\Envai\Exceptions\TransportException;
use Digitalygo\Envai\Exceptions\UnsupportedCapabilityException;
use Digitalygo\Envai\Http\Client\ContractTransport;
use Digitalygo\Envai\Http\Client\UriResolver;
use Digitalygo\Envai\Http\HttpResponse;
use Digitalygo\Envai\Http\StreamRequest;
use Digitalygo\Envai\Tests\Wiki\ContractTestTransport;
use PHPUnit\Framework\TestCase;

/**
 * A negotiated stream handshake that answers 400, 404 or 426 is classified
 * locally: only the pinned identities of the server may change the surfaced
 * exception, and every surfaced exception carries a static message.
 *
 * The returned envelope is used for that classification only. Neither the
 * raw error body nor a returned header value reaches the caller, and the
 * caught transport failure is never kept as a previous chain.
 */
final class StreamErrorMappingTest extends TestCase
{
    private const URI = 'https://envai.example/api/v1/atp/v3/chats/cht_01j5abcdefghjkmnpqrstvwxyz/events';

    /** @param array<string, mixed> $context */
    private function open(array $context, ?TransportException &$thrown = null): \Throwable
    {
        $transport = new ContractTestTransport;
        $failure = new TransportException('transport failure text', $context);
        $thrown = $failure;
        $transport->connections = [$failure];
        $guard = new ContractTransport($transport, new UriResolver('https://envai.example'));

        try {
            $guard->open(new StreamRequest(self::URI));
        } catch (\Throwable $exception) {
            return $exception;
        }

        self::fail('The rejected stream handshake was accepted.');
    }

    /** Everything a caller can read from a surfaced exception. */
    private static function surface(\Throwable $exception): string
    {
        $parts = [$exception->getMessage(), json_encode($exception instanceof ApiException ? $exception->headers : [])];
        if (method_exists($exception, 'context')) {
            $parts[] = json_encode($exception->context());
        }
        $apiError = $exception instanceof ApiException ? $exception->apiError : null;
        if ($apiError !== null) {
            $parts[] = json_encode([$apiError->type, $apiError->code, $apiError->message, $apiError->details, $apiError->extra]);
        }
        for ($previous = $exception->getPrevious(); $previous !== null; $previous = $previous->getPrevious()) {
            $parts[] = $previous::class.' '.$previous->getMessage();
        }

        return implode(' ', array_map(static fn (mixed $part): string => is_string($part) ? $part : '', $parts));
    }

    public function test_pinned_not_found_identities_surface_a_sanitized_not_found(): void
    {
        foreach (['not_found', 'task_unknown'] as $code) {
            $exception = $this->open(['http_status' => 404, 'error_code' => $code, 'error_type' => 'not_found']);

            self::assertInstanceOf(NotFoundException::class, $exception);
            self::assertSame('Chat not found.', $exception->getMessage());
            self::assertSame(404, $exception->httpStatus);
            self::assertSame([], $exception->headers);
            self::assertNull($exception->getPrevious());
            self::assertSame(['api_error'], array_keys($exception->context()));
            self::assertSame('not_found', $exception->apiError?->type);
            self::assertSame($code, $exception->apiError?->code);
            self::assertSame('Chat not found.', $exception->apiError?->message);
            self::assertNull($exception->apiError?->details);
            self::assertNull($exception->apiError?->extra);
        }
    }

    public function test_pinned_attachments_unavailable_surfaces_a_sanitized_api_error(): void
    {
        $exception = $this->open(['http_status' => 426, 'error_code' => 'chat_attachments_unavailable', 'error_type' => 'chat_attachments_unavailable']);

        self::assertInstanceOf(ApiException::class, $exception);
        self::assertSame('Chat attachments are unavailable.', $exception->getMessage());
        self::assertSame(426, $exception->httpStatus);
        self::assertSame([], $exception->headers);
        self::assertNull($exception->getPrevious());
        self::assertSame('chat_attachments_unavailable', $exception->apiError?->type);
        self::assertSame('chat_attachments_unavailable', $exception->apiError?->code);
        self::assertSame('Chat attachments are unavailable.', $exception->apiError?->message);
    }

    public function test_arbitrary_returned_values_never_reach_the_caller(): void
    {
        $secret = 'SECRET-RETURNED-VALUE';

        // A pinned identity next to arbitrary returned values: the pinned
        // identity classifies, the arbitrary values are dropped.
        $exception = $this->open([
            'http_status' => 404,
            'body' => '{"error":{"type":"not_found","code":"not_found","message":"'.$secret.'","details":{"leak":"'.$secret.'"}},"leak":"'.$secret.'"}',
            'headers' => ['x-request-id' => [$secret], 'set-cookie' => [$secret]],
        ]);
        self::assertInstanceOf(NotFoundException::class, $exception);
        self::assertStringNotContainsString($secret, self::surface($exception));

        // An arbitrary identity next to a pinned type: the pinned type
        // classifies and no returned code is retained.
        $exception = $this->open(['http_status' => 404, 'error_code' => $secret, 'error_type' => 'not_found']);
        self::assertInstanceOf(NotFoundException::class, $exception);
        self::assertNull($exception->apiError?->code);
        self::assertStringNotContainsString($secret, self::surface($exception));

        // An arbitrary envelope keeps the static contract rejection.
        $exception = $this->open(['http_status' => 404, 'body' => '{"error":{"type":"'.$secret.'","code":"'.$secret.'","message":"'.$secret.'"}}']);
        self::assertInstanceOf(ContractCompatibilityException::class, $exception);
        self::assertSame('The server rejected the negotiated stream contract.', $exception->getMessage());
        self::assertNull($exception->getPrevious());
        self::assertStringNotContainsString($secret, self::surface($exception));
    }

    public function test_contract_identities_and_unknown_answers_keep_the_contract_rejection(): void
    {
        $answers = [
            ['http_status' => 400, 'error_code' => 'unsupported_contract_version'],
            ['http_status' => 404, 'error_code' => 'contract_upgrade_required'],
            ['http_status' => 426, 'error_type' => 'contract_upgrade_required'],
            ['http_status' => 404, 'error_code' => 'not_found', 'error_type' => 'contract_upgrade_required'],
            ['http_status' => 404],
            ['http_status' => 400, 'error_code' => 'unknown_identity'],
            ['http_status' => 426, 'error_type' => 'unknown_identity'],
        ];

        foreach ($answers as $context) {
            $exception = $this->open($context);

            self::assertInstanceOf(ContractCompatibilityException::class, $exception);
            self::assertSame('The server rejected the negotiated stream contract.', $exception->getMessage());
            self::assertNull($exception->getPrevious());
            self::assertSame([], $exception->context());
        }
    }

    public function test_a_transport_failure_outside_the_classified_statuses_is_unchanged(): void
    {
        $thrown = null;
        $exception = $this->open(['http_status' => 500, 'body' => '{"error":{"message":"unmapped"}}'], $thrown);

        self::assertSame($thrown, $exception);
        self::assertSame('transport failure text', $exception->getMessage());
    }

    public function test_the_native_task_stream_still_requires_its_own_capability(): void
    {
        $transport = new ContractTestTransport;
        $transport->responses = [new HttpResponse(200, [
            'X-Envai-Contract-Version' => '3',
            'X-Envai-Extensions' => 'native-tasks-v1',
        ], (string) json_encode([
            'protocol_version' => 3,
            'contract_version' => 3,
            'supported_contract_versions' => [2, 3],
            'legacy_v2_mode' => 'historical_reads_replay_only',
            'families' => [],
            'event_types' => [],
            'tool_kinds' => [],
            'features' => [],
        ]))];
        $client = new EnvaiClient(new EnvaiConfig(
            baseUrl: 'https://envai.example',
            apiKey: new SensitiveString('synthetic'),
            contractVersion: 3,
            nativeTasks: true,
        ), $transport);

        $this->expectException(UnsupportedCapabilityException::class);
        $client->chats()->openEventStream('cht_01j5abcdefghjkmnpqrstvwxyz');
    }
}
