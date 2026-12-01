<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Tests\Background;

use Digitalygo\Envai\Client\EnvaiClient;
use Digitalygo\Envai\Configuration\EnvaiConfig;
use Digitalygo\Envai\Configuration\SensitiveString;
use Digitalygo\Envai\Exceptions\ContractCompatibilityException;
use Digitalygo\Envai\Exceptions\NotFoundException;
use Digitalygo\Envai\Exceptions\ServerException;
use Digitalygo\Envai\Exceptions\UnsupportedCapabilityException;
use Digitalygo\Envai\Http\Client\ContractTransport;
use Digitalygo\Envai\Http\Client\UriResolver;
use Digitalygo\Envai\Http\HttpRequest;
use Digitalygo\Envai\Http\HttpResponse;
use Digitalygo\Envai\Models\Chat\ChatMessageRequest;
use Digitalygo\Envai\Models\Chat\ChoiceClassificationRequest;
use Digitalygo\Envai\Models\Chat\ChoiceClassificationResult;
use Digitalygo\Envai\Models\Chat\DelegationRequest;
use Digitalygo\Envai\Models\Chat\DeliveryOutcome;
use Digitalygo\Envai\Models\Chat\DeliveryRequest;
use Digitalygo\Envai\Models\Chat\IndependentJobReceipt;
use Digitalygo\Envai\Models\Chat\IndependentJobRequest;
use Digitalygo\Envai\Models\Chat\PhaseClassificationRequest;
use Digitalygo\Envai\Models\Chat\TaskStatus;
use Digitalygo\Envai\Tests\Streaming\Atp\FakeEventStreamConnection;
use Digitalygo\Envai\Tests\Streaming\Fixtures;
use Digitalygo\Envai\Tests\Tools\Support\FlexibleTool;
use Digitalygo\Envai\Tests\Tools\Support\RunnerHarness;
use Digitalygo\Envai\Tests\Wiki\ContractNegotiationTest;
use Digitalygo\Envai\Tests\Wiki\ContractTestTransport;
use PHPUnit\Framework\TestCase;

final class BackgroundHttpTest extends TestCase
{
    private static function response(array $data, int $version = 3, int $status = 200): HttpResponse
    {
        return new HttpResponse($status, ['X-Envai-Contract-Version' => (string) $version, 'X-Envai-Extensions' => 'native-tasks-v1'], json_encode($data));
    }

    private static function connection(array $frames): FakeEventStreamConnection
    {
        return new FakeEventStreamConnection(
            array_map(static fn (array $frame): string => 'data: '.json_encode($frame, JSON_THROW_ON_ERROR)."\n\n", $frames),
            responseHeaders: ['content-type' => ['text/event-stream'], 'x-envai-contract-version' => ['3'], 'x-envai-extensions' => ['native-tasks-v1']],
        );
    }

    private function setupClient(array $features): array
    {
        $transport = new ContractTestTransport;
        $transport->responses[] = self::response(ContractNegotiationTest::capabilities() + []);
        $transport->responses[0] = self::response(array_replace(ContractNegotiationTest::capabilities(), ['families' => ['task'], 'features' => $features]));
        $client = new EnvaiClient(new EnvaiConfig('https://envai.example', new SensitiveString('test'), nativeTasks: true), $transport);

        return [$client, $transport];
    }

    public function test_independent_job_choice_and_originless_delivery(): void
    {
        [$client, $transport] = $this->setupClient(['detached_background', 'independent_jobs', 'finite_choice_classification', 'native_deliveries', 'originless_deliveries', 'strict_model']);
        $transport->responses[] = self::response(['task_id' => 'job', 'turn_id' => 'initial'], status: 202);
        $transport->responses[] = self::response(['choice' => 'yes', 'model' => 'fixture', 'request_id' => 'r', 'invocation_id' => 'i']);
        $transport->responses[] = self::response(['task_id' => 'job', 'origin_turn_id' => '', 'status' => 'completed', 'output' => 'full', 'result_turn_id' => 'final']);
        $transport->responses[] = self::response(['event_id' => 'e', 'status' => 'queued', 'duplicate' => false], status: 202);
        $job = $client->chats()->startJob('c/a', new IndependentJobRequest('w', 'j', 'work', true));
        self::assertSame('initial', $job->turnId);
        $choice = $client->chats()->classifyChoice('c/a', new ChoiceClassificationRequest('r', ['input'], 'ready?', [['label' => 'yes', 'description' => 'ready'], ['label' => 'no', 'description' => 'wait']]));
        self::assertSame('yes', $choice->choice);
        $task = $client->chats()->getTask('c/a', 'job');
        self::assertSame('', $task->originTurnId);
        self::assertSame('full', $task->output);
        self::assertSame('final', $task->resultTurnId);
        $client->chats()->deliver('c/a', new DeliveryRequest('w', 'e', '', 'job', DeliveryOutcome::Completed, 'full', true));
        self::assertCount(5, $transport->requests);
        self::assertStringEndsWith('/chats/c%2Fa/jobs', $transport->requests[1]->uri);
        $body = json_decode($transport->requests[4]->body, true);
        self::assertArrayNotHasKey('origin_turn_id', $body);
        self::assertTrue($body['strict_model']);
    }

    public function test_choice_request_constraints_and_model_roundtrip(): void
    {
        foreach ([null, []] as $context) {
            try {
                new ChoiceClassificationRequest('r', $context, 'question', [['label' => 'same', 'description' => 'a'], ['label' => 'same', 'description' => 'b']]);
                self::fail('Invalid request accepted.');
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
        $receipt = ['task_id' => 'job', 'turn_id' => 'initial', 'future' => 'value'];
        self::assertSame($receipt, IndependentJobReceipt::fromArray($receipt)->toArray());
        $result = ['choice' => 'yes', 'model' => 'fixture', 'request_id' => 'r', 'invocation_id' => 'i', 'future' => 'value'];
        self::assertSame($result, ChoiceClassificationResult::fromArray($result)->toArray());
        [$client, $transport] = $this->setupClient(['detached_background', 'native_deliveries']);
        try {
            $client->chats()->deliver('c', new DeliveryRequest('w', 'e', '', 'job', DeliveryOutcome::Completed, 'full'));
            self::fail('Originless delivery accepted without capability.');
        } catch (UnsupportedCapabilityException) {
            self::assertCount(1, $transport->requests);
        }
    }

    public function test_independent_receipts_require_nonempty_identity(): void
    {
        foreach ([['task_id' => '', 'turn_id' => 'initial'], ['task_id' => 'job', 'turn_id' => '']] as $receipt) {
            [$client, $transport] = $this->setupClient(['detached_background', 'independent_jobs']);
            $transport->responses[] = self::response($receipt, status: 202);
            try {
                $client->chats()->startJob('c', new IndependentJobRequest('w', 'j', 'work'));
                self::fail('Empty identity accepted.');
            } catch (ContractCompatibilityException) {
                self::assertCount(2, $transport->requests);
            }
        }
        foreach (['model', 'invocation_id'] as $field) {
            [$client, $transport] = $this->setupClient(['detached_background', 'finite_choice_classification']);
            $transport->responses[] = self::response(array_replace(['choice' => 'yes', 'model' => 'fixture', 'request_id' => 'r', 'invocation_id' => 'i'], [$field => '']));
            try {
                $client->chats()->classifyChoice('c', new ChoiceClassificationRequest('r', [], 'ready?', [['label' => 'yes', 'description' => 'ready'], ['label' => 'no', 'description' => 'wait']]));
                self::fail('Empty classifier metadata accepted.');
            } catch (ContractCompatibilityException) {
                self::assertCount(2, $transport->requests);
            }
        }
    }

    public function test_choice_rejects_unknown_label_and_wrong_identity(): void
    {
        foreach ([['other', 'r'], ['yes', 'other']] as [$label, $id]) {
            [$client, $transport] = $this->setupClient(['detached_background', 'finite_choice_classification']);
            $transport->responses[] = self::response(['choice' => $label, 'model' => 'fixture', 'request_id' => $id, 'invocation_id' => 'i']);
            try {
                $client->chats()->classifyChoice('c', new ChoiceClassificationRequest('r', [], 'ready?', [['label' => 'yes', 'description' => 'ready'], ['label' => 'no', 'description' => 'wait']]));
                self::fail('Invalid classifier response accepted.');
            } catch (ContractCompatibilityException) {
                self::assertCount(2, $transport->requests);
            }
        }
    }

    public function test_independent_operations_require_capabilities_before_post(): void
    {
        [$client, $transport] = $this->setupClient(['detached_background']);
        try {
            $client->chats()->startJob('c', new IndependentJobRequest('w', 'j', 'work'));
            self::fail('Missing capability accepted.');
        } catch (UnsupportedCapabilityException) {
            self::assertCount(1, $transport->requests);
        }
        $transport->responses[] = self::response(['task_id' => 'job', 'origin_turn_id' => '', 'status' => 'completed']);
        $this->expectException(UnsupportedCapabilityException::class);
        $client->chats()->getTask('c', 'job');
    }

    public function test_choice_and_job_failures_are_not_retried(): void
    {
        foreach (['job', 'choice'] as $operation) {
            [$client, $transport] = $this->setupClient(['detached_background', 'independent_jobs', 'finite_choice_classification']);
            $transport->responses[] = self::response(['error' => ['code' => 'unavailable', 'message' => 'fixture']], status: 503);
            try {
                if ($operation === 'job') {
                    $client->chats()->startJob('c', new IndependentJobRequest('w', 'j', 'work'));
                } else {
                    $client->chats()->classifyChoice('c', new ChoiceClassificationRequest('r', [], 'ready?', [['label' => 'yes', 'description' => 'ready'], ['label' => 'no', 'description' => 'wait']]));
                }
                self::fail('Expected server error.');
            } catch (ServerException) {
                self::assertCount(2, $transport->requests);
            }
        }
    }

    public function test_native_reconnect_preserves_extension_auth_and_cursor(): void
    {
        [$client, $transport] = $this->setupClient(['detached_background']);
        $transport->connections[] = self::connection([]);
        $ping = Fixtures::ping();
        $ping['chat_id'] = 'c';
        $transport->connections[] = self::connection([$ping]);
        $stream = $client->chat('w', 'c')->events(after: 5, maxReconnectAttempts: 1);
        foreach ($stream as $event) {
            self::assertSame('ping', $event->envelope->type);
            $stream->close();
        }
        self::assertCount(2, $transport->streamRequests);
        foreach ($transport->streamRequests as $request) {
            self::assertSame(['native-tasks-v1'], $request->headers['x-envai-extensions']);
            self::assertSame(['Bearer test'], $request->headers['authorization']);
            self::assertStringEndsWith('?after=5', $request->uri);
        }
    }

    public function test_native_routes_and_fields_and_one_preflight(): void
    {
        [$client, $transport] = $this->setupClient(['native_deliveries', 'cross_team_delegation', 'detached_background', 'phase_classification', 'strict_model', 'delegation_notify_origin']);
        $transport->responses[] = self::response(['event_id' => 'e', 'status' => 'queued', 'duplicate' => false], status: 202);
        $transport->responses[] = self::response(['task_id' => 't', 'target_chat_id' => 'target', 'turn_id' => 'ack'], status: 202);
        $transport->responses[] = self::response(['task_id' => 't', 'origin_turn_id' => 'o', 'status' => 'running']);
        $transport->responses[] = self::response(['task_id' => 't', 'status' => 'cancelled', 'subtree' => true], status: 202);
        $transport->responses[] = self::response(['decision' => 'NOT BLOCKED', 'model' => 'configured', 'request_id' => 'r', 'invocation_id' => 'i']);
        $client->chats()->deliver('c/a', new DeliveryRequest('w', 'e', 'o', 't', DeliveryOutcome::Completed, 'output'));
        $client->chats()->delegate('c/a', new DelegationRequest('w', 'e2', 'o', 'target', 'prompt', notifyOrigin: false, strictModel: true));
        self::assertSame(TaskStatus::Running, $client->chats()->getTask('c/a', 't/x')->status);
        self::assertTrue($client->chats()->cancelTask('c/a', 't/x', subtree: true)->subtree);
        $client->chats()->classifyPhase('c/a', new PhaseClassificationRequest('r', ['context'], 'phase', 1, 'final'));
        self::assertCount(6, $transport->requests);
        self::assertStringEndsWith('/chats/c%2Fa/tasks/t%2Fx/cancel', $transport->requests[4]->uri);
        self::assertFalse(json_decode($transport->requests[2]->body, true)['notify_origin']);
        self::assertTrue(json_decode($transport->requests[2]->body, true)['strict_model']);
        foreach ($transport->requests as $request) {
            self::assertSame(['3'], $request->headers['x-envai-contract-version']);
            self::assertSame(['native-tasks-v1'], $request->headers['x-envai-extensions']);
        }
    }

    public function test_delegated_helper_keeps_target_stream_through_final_job(): void
    {
        [$client, $transport] = $this->setupClient(['cross_team_delegation', 'detached_background', 'delegated_job_lifecycle']);
        $transport->responses[] = self::response(['task_id' => 'job', 'target_chat_id' => 'target', 'turn_id' => 'ack'], status: 202);
        $running = ['task_id' => 'job', 'origin_turn_id' => 'origin', 'target_chat_id' => 'target', 'status' => 'running'];
        $transport->responses[] = self::response($running);
        $transport->responses[] = self::response($running);
        $transport->responses[] = self::response(array_replace($running, ['status' => 'completed', 'output' => 'FINAL', 'result_turn_id' => 'synthesis']));
        $ping = Fixtures::ping();
        $ping['chat_id'] = 'target';
        $ack = Fixtures::envelope(1, 'evt_ack', '2026-10-31T00:00:00Z', 'turn.completed', array_replace(Fixtures::sample('turn.completed')['data'], ['turn_id' => 'ack']), null, 'ack');
        $ack['chat_id'] = 'target';
        $connection = self::connection([$ping, $ack, $ping]);
        $transport->connections[] = $connection;
        $result = $client->chat('w', 'origin-chat')->delegateAndWait(new DelegationRequest('w', 'event', 'origin', 'target', 'prompt'));
        self::assertSame('FINAL', $result->output);
        self::assertSame('synthesis', $result->resultTurnId);
        self::assertTrue($connection->isClosed());
        self::assertSame(['native-tasks-v1'], $transport->streamRequests[0]->headers['x-envai-extensions']);
        self::assertStringEndsWith('/chats/origin-chat/tasks/job', $transport->requests[4]->uri);
    }

    public function test_delegation_retry_replays_pending_tools_after_terminal_barriers(): void
    {
        foreach ([[false, false], [true, false], [false, true]] as [$alreadyResolved, $jobTerminal]) {
            [$client, $transport] = $this->setupClient(['cross_team_delegation', 'detached_background', 'delegated_job_lifecycle']);
            $transport->responses[] = self::response(['task_id' => 'job', 'target_chat_id' => 'cht_test_1', 'turn_id' => 'ack'], status: 202);
            $transport->responses[] = self::response(['task_id' => 'job', 'origin_turn_id' => 'origin', 'status' => $jobTerminal ? 'completed' : 'running', 'output' => $jobTerminal ? 'FINAL' : null, 'result_turn_id' => $jobTerminal ? 'synthesis' : null]);
            $transport->responses[] = self::response(['task_id' => 'job', 'origin_turn_id' => 'origin', 'status' => 'completed', 'output' => 'FINAL', 'result_turn_id' => 'synthesis']);
            $tool = new FlexibleTool(return: 'done');
            $harness = new RunnerHarness(['echo' => $tool::class], [$tool::class => $tool]);
            $signed = $harness->event('retained-call', 'echo', ['x' => 1]);
            $data = ['task_id' => 'child', 'origin_turn_id' => 'ack', 'event_type' => 'agent.tool.request', 'event_payload' => ['call_id' => $signed->callId, 'tool_name' => 'echo', 'kind' => 'client', 'args' => $signed->args, 'signature' => ['alg' => 'EdDSA', 'kid' => $signed->signature->kid, 'sig' => $signed->signature->sig]]];
            $request = Fixtures::envelope(1, 'request', '2026-10-31T00:00:00Z', 'task.event', $data, null, null);
            $request['chat_id'] = 'cht_test_1';
            $frames = [$request];
            if ($alreadyResolved) {
                $result = Fixtures::envelope(2, 'result', '2026-10-31T00:00:00Z', 'task.event', ['task_id' => 'child', 'origin_turn_id' => 'ack', 'event_type' => 'agent.tool.result', 'event_payload' => ['call_id' => 'retained-call', 'output' => 'previous', 'is_error' => false]], null, null);
                $result['chat_id'] = 'cht_test_1';
                $frames[] = $result;
            }
            $ping = Fixtures::ping();
            $ping['chat_id'] = 'cht_test_1';
            $frames[] = $ping;
            $frames[] = $ping;
            $transport->connections[] = self::connection($frames);
            $client->chat('w', 'origin-chat')->delegateAndWait(new DelegationRequest('w', 'stable-event', 'origin', 'cht_test_1', 'prompt'), $harness->runner);
            self::assertSame($alreadyResolved || $jobTerminal ? 0 : 1, $tool->invocations);
        }
    }

    public function test_missing_native_ack_after_post_is_uncertain_and_not_retried(): void
    {
        [$client, $transport] = $this->setupClient(['detached_background']);
        $transport->responses[] = ContractNegotiationTest::response(['status' => 'accepted', 'turn_id' => 't'], status: 202);
        try {
            $client->chats()->sendMessage('c', new ChatMessageRequest('native'));
            self::fail('Missing native acknowledgment accepted.');
        } catch (ContractCompatibilityException $error) {
            self::assertStringContainsString('may have executed', $error->getMessage());
            self::assertCount(2, $transport->requests);
        }
    }

    public function test_unacknowledged_native_stream_is_closed(): void
    {
        [$client, $transport] = $this->setupClient(['detached_background']);
        $connection = new FakeEventStreamConnection([]);
        $transport->connections[] = $connection;
        try {
            $client->chats()->openEventStream('c');
            self::fail('Missing native SSE acknowledgment accepted.');
        } catch (ContractCompatibilityException) {
            self::assertTrue($connection->isClosed());
        }
    }

    public function test_native_ack_tokens_are_case_sensitive_and_allow_commas(): void
    {
        foreach (['future, native-tasks-v1 ' => true, 'NATIVE-TASKS-V1' => false] as $header => $accepted) {
            [$client, $transport] = $this->setupClient(['detached_background']);
            $transport->responses[] = new HttpResponse(202, ['X-Envai-Contract-Version' => '3', 'X-Envai-Extensions' => $header], '{"status":"accepted","turn_id":"t"}');
            try {
                $client->chats()->sendMessage('c', new ChatMessageRequest('native'));
                self::assertTrue($accepted);
            } catch (ContractCompatibilityException) {
                self::assertFalse($accepted);
            }
        }
    }

    public function test_native_message_rejects_server_that_ignores_extension(): void
    {
        [$client, $transport] = $this->setupClient([]);
        try {
            $client->chats()->sendMessage('c', new ChatMessageRequest('native'));
            self::fail('Unadvertised native execution accepted.');
        } catch (UnsupportedCapabilityException) {
            self::assertCount(1, $transport->requests);
        }
    }

    public function test_default_client_does_not_enable_native_extension(): void
    {
        $transport = new ContractTestTransport;
        $transport->responses = [self::response(ContractNegotiationTest::capabilities()), self::response(['status' => 'accepted', 'turn_id' => 't'], status: 202)];
        $client = new EnvaiClient(new EnvaiConfig('https://envai.example', new SensitiveString('test')), $transport);
        $client->chats()->sendMessage('c', new ChatMessageRequest('ordinary'));
        foreach ($transport->requests as $request) {
            self::assertArrayNotHasKey('x-envai-extensions', $request->headers);
        }
    }

    public function test_missing_capability_prevents_post(): void
    {
        [$client, $transport] = $this->setupClient([]);
        try {
            $client->chats()->delegate('c', new DelegationRequest('w', 'e', 'o', 't', 'prompt'));
            self::fail('Missing capability accepted.');
        } catch (UnsupportedCapabilityException) {
            self::assertCount(1, $transport->requests);
        }
    }

    public function test_ordinary_strict_message_needs_no_native_extension(): void
    {
        $transport = new ContractTestTransport;
        $transport->responses = [self::response(ContractNegotiationTest::capabilities()), self::response(['status' => 'accepted', 'turn_id' => 't'], status: 202)];
        $client = new EnvaiClient(new EnvaiConfig('https://envai.example', new SensitiveString('test')), $transport);
        $client->chats()->sendMessage('c', new ChatMessageRequest('hi', strictModel: true, model: 'exact/Model'));
        self::assertSame(['message' => 'hi', 'anonymize' => false, 'strict_model' => true, 'model' => 'exact/Model'], json_decode($transport->requests[1]->body, true));
        foreach ($transport->requests as $request) {
            self::assertArrayNotHasKey('x-envai-extensions', $request->headers);
        }
    }

    public function test_ordinary_strict_model_policy_matrix_needs_no_native_extension(): void
    {
        foreach ([[null, null], [true, null], [false, null], [null, 'Vendor/Model'], [true, 'Vendor/Model'], [false, 'Vendor/Model']] as [$strict, $model]) {
            $transport = new ContractTestTransport;
            $transport->responses = [self::response(ContractNegotiationTest::capabilities()), self::response(['status' => 'accepted', 'turn_id' => 't'], status: 202)];
            $client = new EnvaiClient(new EnvaiConfig('https://envai.example', new SensitiveString('test')), $transport);
            $client->chats()->sendMessage('c', new ChatMessageRequest('hi', strictModel: $strict, model: $model));
            $expected = ['message' => 'hi', 'anonymize' => false];
            if ($strict !== null) {
                $expected['strict_model'] = $strict;
            }
            if ($model !== null) {
                $expected['model'] = $model;
            }
            self::assertSame($expected, json_decode($transport->requests[1]->body, true));
            foreach ($transport->requests as $request) {
                self::assertArrayNotHasKey('x-envai-extensions', $request->headers);
            }
        }
    }

    public function test_ordinary_strict_message_is_not_gated_by_native_features(): void
    {
        [$client, $transport] = $this->setupClient(['detached_background']);
        $transport->responses[] = self::response(['status' => 'accepted', 'turn_id' => 't'], status: 202);
        $client->chats()->sendMessage('c', new ChatMessageRequest('hi', strictModel: true, model: 'Vendor/Model'));
        self::assertSame(['message' => 'hi', 'anonymize' => false, 'strict_model' => true, 'model' => 'Vendor/Model'], json_decode($transport->requests[1]->body, true));
    }

    public function test_non_message_native_strict_policy_still_requires_its_feature(): void
    {
        [$client, $transport] = $this->setupClient(['detached_background', 'cross_team_delegation']);
        try {
            $client->chats()->delegate('c', new DelegationRequest('w', 'e', 'o', 'target', 'prompt', strictModel: true));
            self::fail('Missing native strict_model capability accepted.');
        } catch (UnsupportedCapabilityException) {
            self::assertCount(1, $transport->requests);
        }
    }

    public function test_non_message_native_flags_still_require_their_features(): void
    {
        foreach ([
            ['detached_background', 'cross_team_delegation'],
            ['detached_background', 'cross_team_delegation', 'delegation_notify_origin'],
        ] as $features) {
            [$client, $transport] = $this->setupClient($features);
            try {
                $client->chats()->delegate('c', new DelegationRequest('w', 'e', 'o', 'target', 'prompt', notifyOrigin: false, strictModel: true));
                self::fail('Missing native flag capability accepted.');
            } catch (UnsupportedCapabilityException) {
                self::assertCount(1, $transport->requests);
            }
        }
    }

    public function test_ordinary_message_exemption_is_limited_to_the_exact_canonical_post(): void
    {
        foreach ([
            ['POST', '/api/v1/atp/v3/chats/c/messages/'],
            ['POST', '/api/v1/atp/v3/chats/c/messages/extra'],
            ['PUT', '/api/v1/atp/v3/chats/c/messages'],
            ['PATCH', '/api/v1/atp/v3/chats/c/messages'],
        ] as [$method, $path]) {
            $transport = new ContractTestTransport;
            $transport->responses = [self::response(ContractNegotiationTest::capabilities())];
            $guard = new ContractTransport($transport, new UriResolver('https://envai.example'));
            try {
                $guard->send(new HttpRequest($method, 'https://envai.example'.$path, body: '{"message":"hi","strict_model":true}'));
                self::fail('Near-match mutation was exempted: '.$method.' '.$path);
            } catch (UnsupportedCapabilityException) {
                self::assertCount(1, $transport->requests);
            }
        }

        $transport = new ContractTestTransport;
        $transport->responses = [self::response(ContractNegotiationTest::capabilities()), self::response(['status' => 'accepted', 'turn_id' => 't'], status: 202)];
        $guard = new ContractTransport($transport, new UriResolver('https://envai.example'));
        self::assertSame(202, $guard->send(new HttpRequest('POST', 'https://envai.example/api/v1/atp/v3/chats/c/messages?retry=1', body: '{"message":"hi","strict_model":true}'))->status);
    }

    public function test_strict_message_is_negotiated(): void
    {
        [$client, $transport] = $this->setupClient(['strict_model' => true, 'detached_background' => true]);
        $transport->responses[] = self::response(['status' => 'accepted', 'turn_id' => 't'], status: 202);
        $client->chats()->sendMessage('c', new ChatMessageRequest('hi', strictModel: true));
        self::assertTrue(json_decode($transport->requests[1]->body, true)['strict_model']);
    }

    public function test_unknown_task_stays_not_found_not_contract_failure(): void
    {
        [$client, $transport] = $this->setupClient(['detached_background']);
        $transport->responses[] = self::response(['error' => ['type' => 'not_found', 'code' => 'task_unknown', 'message' => 'unknown outcome']], status: 404);
        $this->expectException(NotFoundException::class);
        $client->chats()->getTask('c', 'lost');
    }

    public function test_classifier_uncertain_result_is_never_retried(): void
    {
        [$client, $transport] = $this->setupClient(['phase_classification', 'detached_background']);
        $transport->responses[] = self::response(['error' => ['type' => 'server_error', 'code' => 'classification_outcome_unknown', 'message' => 'uncertain']], status: 503);
        try {
            $client->chats()->classifyPhase('c', new PhaseClassificationRequest('r', true, 'phase', 1, 'output'));
            self::fail('Uncertain classification accepted.');
        } catch (ServerException) {
            self::assertCount(2, $transport->requests);
        }
    }
}
