<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Tests\Tools\Execution;

use Digitalygo\Envai\Exceptions\ProtocolViolationException;
use Digitalygo\Envai\Models\Json\JsonObject;
use Digitalygo\Envai\Streaming\Events\ScopedToolSignature;
use Digitalygo\Envai\Streaming\Events\ToolSignature;
use Digitalygo\Envai\Tests\Tools\Support\FlexibleTool;
use Digitalygo\Envai\Tests\Tools\Support\RunnerHarness;
use Digitalygo\Envai\Tests\Tools\Support\TestKeys;
use Digitalygo\Envai\Tests\Tools\Support\ToolRequestFactory;
use Digitalygo\Envai\Tools\Execution\ToolRunOutcome;
use PHPUnit\Framework\TestCase;

final class ClientToolRunnerScopedTest extends TestCase
{
    private const CHAT_ID = 'cht_01ARZ3NDEKTSV4RRFFQ69G5FAV';

    private const TURN_ID = 'cmpl_01ARZ3NDEKTSV4RRFFQ69G5FAV';

    private const CALL_ID = 'tc_01ARZ3NDEKTSV4RRFFQ69G5FAV';

    public function test_handle_scoped_executes_and_submits(): void
    {
        $tool = new FlexibleTool;
        $harness = new RunnerHarness(
            registry: ['echo' => FlexibleTool::class],
            instances: [FlexibleTool::class => $tool],
        );
        $event = $harness->scopedEvent(self::CALL_ID, 'echo', ['message' => 'synthetic']);

        $result = $harness->runner->handleScoped($event, self::CHAT_ID, self::TURN_ID);

        $this->assertSame(ToolRunOutcome::Executed, $result->outcome);
        $this->assertSame(1, $tool->invocations);
        $this->assertSame(1, $harness->sender->attempts);
        $this->assertCount(1, $harness->store->records());
        $this->assertSame(self::CHAT_ID, $harness->submission(self::CALL_ID)['chatId']);
    }

    public function test_handle_scoped_replay_through_same_strict_api_does_not_rerun_handler(): void
    {
        $tool = new FlexibleTool;
        $harness = new RunnerHarness(
            registry: ['echo' => FlexibleTool::class],
            instances: [FlexibleTool::class => $tool],
        );
        $event = $harness->scopedEvent(self::CALL_ID, 'echo');

        $first = $harness->runner->handleScoped($event, self::CHAT_ID, self::TURN_ID);
        $second = $harness->runner->handleScoped($event, self::CHAT_ID, self::TURN_ID);

        $this->assertSame(ToolRunOutcome::Executed, $first->outcome);
        $this->assertSame(ToolRunOutcome::SkippedByStore, $second->outcome);
        $this->assertSame(1, $tool->invocations);
        $this->assertSame(1, $harness->sender->attempts);
        $this->assertCount(1, $harness->store->records());
    }

    public function test_handle_scoped_rejects_valid_legacy_without_scoped_before_any_effect(): void
    {
        $tool = new FlexibleTool;
        $harness = new RunnerHarness(
            registry: ['echo' => FlexibleTool::class],
            instances: [FlexibleTool::class => $tool],
        );
        // Harness legacy events are ATP v2 with a valid legacy
        // signature and no scoped proof: strict handling must reject
        // without any handler, store or sender effect.
        $event = $harness->event('call_legacy_only', 'echo');

        try {
            $harness->runner->handleScoped($event, self::CHAT_ID, self::TURN_ID);
            $this->fail('Legacy-only request was accepted by the strict API.');
        } catch (ProtocolViolationException) {
        }

        $this->assertSame(0, $tool->invocations);
        $this->assertSame(0, $harness->sender->attempts);
        $this->assertSame([], $harness->store->records());
    }

    public function test_handle_scoped_rejects_mismatched_chat_or_turn_before_any_effect(): void
    {
        foreach (['cht_01ARZ3NDEKTSV4RRFFQ69G5FBV', 'cmpl_01ARZ3NDEKTSV4RRFFQ69G5FBV'] as $index => $other) {
            $tool = new FlexibleTool;
            $harness = new RunnerHarness(
                registry: ['echo' => FlexibleTool::class],
                instances: [FlexibleTool::class => $tool],
            );
            $event = $harness->scopedEvent(self::CALL_ID, 'echo');

            try {
                $harness->runner->handleScoped($event, $index === 0 ? $other : self::CHAT_ID, $index === 0 ? self::TURN_ID : $other);
                $this->fail('Mismatched scoped context was accepted.');
            } catch (ProtocolViolationException) {
            }

            $this->assertSame(0, $tool->invocations);
            $this->assertSame(0, $harness->sender->attempts);
            $this->assertSame([], $harness->store->records());
        }
    }

    public function test_handle_scoped_rejects_tampered_proof_before_any_effect(): void
    {
        $tool = new FlexibleTool;
        $harness = new RunnerHarness(
            registry: ['echo' => FlexibleTool::class],
            instances: [FlexibleTool::class => $tool],
        );
        $args = ['message' => 'synthetic'];
        $event = ToolRequestFactory::create(
            self::CALL_ID,
            'echo',
            new JsonObject(['message' => 'tampered-secret']),
            new ToolSignature(
                'EdDSA',
                $harness->kid,
                TestKeys::sign(self::CALL_ID, 'echo', $args, $harness->keys['secret']),
                scoped: new ScopedToolSignature(1, $harness->kid, TestKeys::signScoped(self::CHAT_ID, self::TURN_ID, self::CALL_ID, 'echo', $args, $harness->keys['secret'])),
            ),
            chatId: self::CHAT_ID,
            turnId: self::TURN_ID,
            version: 3,
        );

        try {
            $harness->runner->handleScoped($event, self::CHAT_ID, self::TURN_ID);
            $this->fail('Tampered scoped request was accepted.');
        } catch (ProtocolViolationException $exception) {
            $this->assertStringNotContainsString('tampered-secret', $exception->getMessage());
        }

        $this->assertSame(0, $tool->invocations);
        $this->assertSame(0, $harness->sender->attempts);
        $this->assertSame([], $harness->store->records());
    }

    public function test_legacy_handle_still_executes_scoped_event_via_legacy_proof(): void
    {
        $tool = new FlexibleTool;
        $harness = new RunnerHarness(
            registry: ['echo' => FlexibleTool::class],
            instances: [FlexibleTool::class => $tool],
        );
        $event = $harness->scopedEvent(self::CALL_ID, 'echo');

        $result = $harness->runner->handle($event, self::CHAT_ID);

        $this->assertSame(ToolRunOutcome::Executed, $result->outcome);
        $this->assertSame(1, $tool->invocations);
        $this->assertSame(1, $harness->sender->attempts);
    }
}
