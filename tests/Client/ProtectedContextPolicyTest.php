<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Tests\Client;

use Digitalygo\Envai\Client\EnvaiClient;
use Digitalygo\Envai\Configuration\EnvaiConfig;
use Digitalygo\Envai\Configuration\SensitiveString;
use Digitalygo\Envai\Exceptions\ApiException;
use Digitalygo\Envai\Exceptions\ContractCompatibilityException;
use Digitalygo\Envai\Http\HttpResponse;
use Digitalygo\Envai\Models\Chat\ChatMessageRequest;
use Digitalygo\Envai\Models\Chat\ProtectedContextSnapshot;
use Digitalygo\Envai\Models\Chat\ToolOutputRequest;
use Digitalygo\Envai\Models\Common\OptionalField;
use Digitalygo\Envai\Models\Tool\ToolPiiPolicy;
use Digitalygo\Envai\Models\Tool\UserToolCreateRequest;
use Digitalygo\Envai\Models\Tool\UserToolUpdateRequest;
use PHPUnit\Framework\TestCase;

final class ProtectedContextPolicyTest extends TestCase
{
    private const TURN = 'cmpl_01ARZ3NDEKTSV4RRFFQ69G5FAV';

    private const CHAT = 'cht_01ARZ3NDEKTSV4RRFFQ69G5FAV';

    private function fixture(): array
    {
        return [
            'turn_id' => self::TURN,
            'messages' => [
                ['role' => 'user', 'content' => 'Old [EMAIL_1]'],
                ['role' => 'assistant', 'content' => '', 'tool_calls' => [['id' => 'call_1', 'name' => 'test_tool', 'arguments' => '{"limit":5}']]],
                ['role' => 'tool', 'content' => '{"name":"[EMAIL_1]","count":1}', 'tool_call_id' => 'call_1'],
                ['role' => 'assistant', 'content' => 'Done'],
            ],
            'dictionary_revision' => 3,
            'source_seq' => 91,
            'receipt' => 'synthetic-receipt',
            'dictionary' => ['[EMAIL_1]' => 'fixture@example.test'],
        ];
    }

    private function capabilities(): HttpResponse
    {
        return new HttpResponse(200, ['X-Envai-Contract-Version' => '3'], json_encode([
            'protocol_version' => 3, 'contract_version' => 3, 'supported_contract_versions' => [2, 3], 'legacy_v2_mode' => 'historical_reads_replay_only',
            'features' => ['pii_anonymization' => true, 'protected_client_context_v1' => true, 'tool_pii_policy_v1' => true], 'families' => [], 'event_types' => [], 'tool_kinds' => [],
        ], JSON_THROW_ON_ERROR));
    }

    public function test_snapshot_round_trip_and_new_material_wire_shape(): void
    {
        $snapshot = ProtectedContextSnapshot::fromArray($this->fixture());
        self::assertSame($this->fixture(), $snapshot->toArray());
        $request = new ChatMessageRequest('New only', anonymize: true, protectedContext: $snapshot, resumeAfterSeq: 99, toolPiiFields: ['test_tool' => ['output' => ['/name']]]);
        $wire = json_decode(json_encode($request->toArray(), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($this->fixture(), $wire['protected_context']);
        self::assertSame('New only', $wire['message']);
        self::assertSame(99, $wire['resume_after_seq']);
        self::assertArrayNotHasKey('dictionary', $wire);
        self::assertSame(['test_tool' => ['output' => ['/name']]], $wire['tool_pii_fields']);
    }

    public function test_get_and_resubmit_actual_sdk_http_entry_point(): void
    {
        $transport = new FakeTransport;
        $transport->queueResponse($this->capabilities());
        $transport->queueResponse(new HttpResponse(200, ['X-Envai-Contract-Version' => '3', 'Cache-Control' => 'no-store'], json_encode($this->fixture(), JSON_THROW_ON_ERROR)));
        $client = new EnvaiClient(new EnvaiConfig('https://envai.example', new SensitiveString('synthetic'), strictValidation: true), $transport);
        $snapshot = $client->chats()->getProtectedContext(self::CHAT, self::TURN);
        self::assertSame($this->fixture(), $snapshot->toArray());
        self::assertStringContainsString('/protected-context?turn_id='.self::TURN, $transport->requests[1]->uri);
        $transport->queueResponse($this->capabilities());
        $transport->queueResponse(new HttpResponse(202, ['X-Envai-Contract-Version' => '3'], json_encode(['status' => 'accepted', 'turn_id' => self::TURN, 'anonymize' => true], JSON_THROW_ON_ERROR)));
        $client->chats()->sendMessage(self::CHAT, new ChatMessageRequest('Delta', anonymize: true, protectedContext: $snapshot), 'synthetic-key');
        $wire = json_decode((string) $transport->requests[3]->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($this->fixture(), $wire['protected_context']);
        self::assertSame('Delta', $wire['message']);
    }

    public function test_protected_context_errors_preserve_only_exact_route_and_status_codes(): void
    {
        $cases = [
            ['GET', 409, 'protected_context_unavailable', 'protected_context_unavailable'],
            ['GET', 503, 'protected_context_unavailable', 'protected_context_unavailable'],
            ['POST', 422, 'invalid_protected_context', 'invalid_protected_context'],
            ['POST', 409, 'protected_context_conflict', 'protected_context_conflict'],
            ['GET', 409, 'protected_context_conflict', null],
            ['POST', 422, 'protected_context_unavailable', null],
            ['POST', 409, 'private-fixture-code', null],
            ['GET', 422, 'protected_context_unavailable', null],
        ];
        foreach ($cases as [$method, $status, $wireCode, $expected]) {
            $transport = new FakeTransport;
            $transport->queueResponse($this->capabilities());
            $transport->queueResponse(new HttpResponse($status, ['X-Envai-Contract-Version' => '3', 'X-Request-ID' => 'private-fixture-header'], json_encode([
                'error' => ['type' => 'private-fixture-type', 'code' => $wireCode, 'message' => 'private-fixture-message', 'details' => ['private-fixture-detail']],
            ], JSON_THROW_ON_ERROR)));
            $client = new EnvaiClient(new EnvaiConfig('https://envai.example', new SensitiveString('synthetic'), strictValidation: true), $transport);
            try {
                if ($method === 'GET') {
                    $client->chats()->getProtectedContext(self::CHAT, self::TURN);
                } else {
                    $client->chats()->sendMessage(self::CHAT, new ChatMessageRequest('Delta', anonymize: true, protectedContext: ProtectedContextSnapshot::fromArray($this->fixture())), 'synthetic-key');
                }
                self::fail('Expected protected context API error.');
            } catch (ApiException $error) {
                self::assertSame($status, $error->httpStatus);
                self::assertSame($expected, $error->apiError?->code);
                self::assertSame([], $error->headers);
                self::assertNull($error->getPrevious());
                self::assertNull($error->apiError?->details);
                self::assertStringNotContainsString('private-fixture', $error->getMessage());
            }
        }
    }

    public function test_policy_empty_maps_and_call_override_are_wire_faithful(): void
    {
        $policy = new ToolPiiPolicy(output: ['/records/*/name' => 'required', '/id' => 'none', '/note' => 'optional']);
        $create = new UserToolCreateRequest('test_tool', ['type' => 'object'], pii: $policy);
        $wire = json_encode($create->toArray(), JSON_THROW_ON_ERROR);
        self::assertStringContainsString('"pii":{"input":{},"output":{', $wire);
        self::assertStringContainsString('"/records/*/name":"required"', str_replace('\\/', '/', $wire));
        $clear = new UserToolUpdateRequest(OptionalField::absent(), OptionalField::absent(), OptionalField::absent(), OptionalField::of(new ToolPiiPolicy));
        self::assertSame('{"pii":{}}', json_encode($clear->toArray(), JSON_THROW_ON_ERROR));
        self::assertSame(['/note'], (new ToolOutputRequest('call_1', '{"note":"x"}', piiFields: ['/note']))->toArray()['pii_fields']);
        self::assertArrayNotHasKey('pii_fields', (new ToolOutputRequest('call_2', '{"note":"x"}'))->toArray());
    }

    public function test_snapshot_rejects_private_prepared_flags(): void
    {
        $fixture = $this->fixture();
        $fixture['messages'][0]['pii_prepared_tool_result'] = true;
        $this->expectException(\InvalidArgumentException::class);
        ProtectedContextSnapshot::fromArray($fixture);
    }

    public function test_overrides_cannot_be_sent_without_anonymize_opt_in(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ChatMessageRequest('No opt in', toolPiiFields: ['test_tool' => ['output' => ['/note']]]);
    }

    public function test_invalid_policy_rejected_locally(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ToolPiiPolicy(input: ['/name' => 'disabled']);
    }

    public function test_create_policy_acknowledgement_is_required(): void
    {
        $transport = new FakeTransport;
        $client = new EnvaiClient(new EnvaiConfig('https://envai.example', new SensitiveString('synthetic')), $transport);
        $tool = [
            'id' => 'twl_01ARZ3NDEKTSV4RRFFQ69G5FAV',
            'name' => 'test_tool',
            'kind' => 'client',
            'description' => null,
            'parameters' => ['type' => 'object'],
            'timeout_seconds' => 120,
            'created_at' => '2026-01-01T00:00:00Z',
            'updated_at' => '2026-01-01T00:00:00Z',
        ];
        $transport->queueResponse(new HttpResponse(201, [], json_encode(['data' => $tool + ['pii' => ['input' => (object) [], 'output' => (object) ['/name' => 'required']]]], JSON_THROW_ON_ERROR)));
        $request = new UserToolCreateRequest('test_tool', ['type' => 'object'], pii: new ToolPiiPolicy(output: ['/name' => 'required']));
        self::assertSame(['/name' => 'required'], $client->tools()->create($request)->pii?->output);
        $transport->queueResponse(new HttpResponse(201, [], json_encode(['data' => $tool], JSON_THROW_ON_ERROR)));
        $this->expectException(ContractCompatibilityException::class);
        $client->tools()->create($request);
    }

    public function test_new_context_fields_require_idempotency_before_network(): void
    {
        $transport = new FakeTransport;
        $client = new EnvaiClient(new EnvaiConfig('https://envai.example', new SensitiveString('synthetic')), $transport);
        foreach ([
            new ChatMessageRequest('Delta', anonymize: true, resumeAfterSeq: 90),
            new ChatMessageRequest('Delta', anonymize: true, toolPiiFields: ['test_tool' => ['output' => ['/note']]]),
        ] as $request) {
            try {
                $client->chats()->sendMessage(self::CHAT, $request);
                self::fail('Expected missing idempotency key rejection.');
            } catch (\InvalidArgumentException $error) {
                self::assertStringContainsString('idempotency key', $error->getMessage());
            }
        }
        self::assertSame([], $transport->requests);
    }

    public function test_context_cannot_resume_before_certified_source_sequence(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ChatMessageRequest('Delta', anonymize: true, protectedContext: ProtectedContextSnapshot::fromArray($this->fixture()), resumeAfterSeq: 90);
    }

    public function test_empty_path_segments_are_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ToolPiiPolicy(output: ['/records//name' => 'required']);
    }

    public function test_certified_mapping_cannot_be_rebound_by_overlay(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ChatMessageRequest(
            'Delta',
            anonymize: true,
            dictionary: ['[EMAIL_1]' => 'different@example.test'],
            protectedContext: ProtectedContextSnapshot::fromArray($this->fixture()),
        );
    }
}
