<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Tests\Streaming\Events;

use Digitalygo\Envai\Exceptions\ProtocolViolationException;
use Digitalygo\Envai\Streaming\Atp\AtpEventDecoder;
use Digitalygo\Envai\Streaming\Events\AnonymizationStatus;
use Digitalygo\Envai\Streaming\Events\ProtocolViolationEvent;
use Digitalygo\Envai\Streaming\Events\TurnAnonymizationFinishedEvent;
use Digitalygo\Envai\Streaming\Events\TurnAnonymizationStartedEvent;
use Digitalygo\Envai\Streaming\Events\TurnCancelledEvent;
use Digitalygo\Envai\Streaming\Events\TurnCompletedEvent;
use Digitalygo\Envai\Streaming\Events\TurnDictionaryDeltaEvent;
use Digitalygo\Envai\Streaming\Events\TurnFailedEvent;
use Digitalygo\Envai\Tests\Streaming\Fixtures;
use PHPUnit\Framework\TestCase;

final class AnonymizationEventDecoderTest extends TestCase
{
    private AtpEventDecoder $decoder;

    protected function setUp(): void
    {
        $this->decoder = new AtpEventDecoder;
    }

    private function json(array $envelope): string
    {
        return json_encode($envelope, JSON_THROW_ON_ERROR);
    }

    public function test_anonymization_started_decodes_typed_and_bound(): void
    {
        $event = $this->decoder->decode($this->json(Fixtures::sample('turn.anonymization.started')));

        self::assertInstanceOf(TurnAnonymizationStartedEvent::class, $event);
        self::assertSame('turn.anonymization.started', $event::type());
        self::assertSame(Fixtures::TURN_ID, $event->turnId);
        self::assertSame(Fixtures::TURN_ID, $event->envelope->turnId);
        self::assertNull($event->envelope->agent);
        self::assertSame([], $event->extra);
    }

    public function test_anonymization_finished_decodes_every_status(): void
    {
        foreach (['succeeded', 'failed', 'cancelled'] as $status) {
            $wire = Fixtures::envelope(1, 'evt_01j5abcdefghjkmnpqrstuvwxy1', '2026-08-17T14:00:00Z', 'turn.anonymization.finished', ['turn_id' => Fixtures::TURN_ID, 'status' => $status], null);
            $event = $this->decoder->decode($this->json($wire));

            self::assertInstanceOf(TurnAnonymizationFinishedEvent::class, $event, $status);
            self::assertSame(AnonymizationStatus::from($status), $event->status, $status);
            self::assertSame(Fixtures::TURN_ID, $event->turnId);
        }
    }

    public function test_dictionary_delta_decodes_typed_and_bound(): void
    {
        $event = $this->decoder->decode($this->json(Fixtures::sample('turn.dictionary.delta')));

        self::assertInstanceOf(TurnDictionaryDeltaEvent::class, $event);
        self::assertSame('turn.dictionary.delta', $event::type());
        self::assertSame(Fixtures::TURN_ID, $event->turnId);
        self::assertSame(['[EMAIL_1]' => 'alice@example.test'], $event->dictionaryDelta);
        self::assertSame(2, $event->dictionaryRevision);
    }

    public function test_dictionary_delta_accepts_empty_delta_and_zero_revision(): void
    {
        $wire = Fixtures::envelope(1, 'evt_01j5abcdefghjkmnpqrstuvwxy1', '2026-08-17T14:00:00Z', 'turn.dictionary.delta', ['turn_id' => Fixtures::TURN_ID, 'dictionary_delta' => new \stdClass, 'dictionary_revision' => 0], null);
        // json_encode of stdClass gives {}; decode via decoder JSON string path
        $event = $this->decoder->decode($this->json($wire));

        self::assertInstanceOf(TurnDictionaryDeltaEvent::class, $event);
        self::assertSame([], $event->dictionaryDelta);
        self::assertSame(0, $event->dictionaryRevision);
    }

    public function test_started_rejects_extra_agent_mismatch_and_missing_turn(): void
    {
        $cases = [];

        $extra = Fixtures::sample('turn.anonymization.started');
        $extra['data']['input'] = 'alice@example.test';
        $cases['extra field'] = $extra;

        $agent = Fixtures::sample('turn.anonymization.started');
        $agent['agent'] = Fixtures::orchestrator();
        $cases['agent present'] = $agent;

        $mismatch = Fixtures::sample('turn.anonymization.started');
        $mismatch['data']['turn_id'] = 'cmpl_01j5abcdefghjkmnpqrstuvwxyA';
        $cases['envelope mismatch'] = $mismatch;

        $nullEnvelope = Fixtures::sample('turn.anonymization.started');
        $nullEnvelope['turn_id'] = null;
        $cases['null envelope turn'] = $nullEnvelope;

        $missing = Fixtures::sample('turn.anonymization.started');
        unset($missing['data']['turn_id']);
        $cases['missing turn_id'] = $missing;

        $nullValue = Fixtures::sample('turn.anonymization.started');
        $nullValue['data']['turn_id'] = null;
        $cases['null turn_id'] = $nullValue;

        $wrongType = Fixtures::sample('turn.anonymization.started');
        $wrongType['data']['turn_id'] = 42;
        $cases['wrong turn_id type'] = $wrongType;

        $dictionaryField = Fixtures::sample('turn.anonymization.started');
        $dictionaryField['data']['dictionary_delta'] = ['[EMAIL_1]' => 'alice@example.test'];
        $cases['dictionary field'] = $dictionaryField;

        foreach ($cases as $name => $wire) {
            $event = $this->decoder->decode($this->json($wire));
            self::assertInstanceOf(ProtocolViolationEvent::class, $event, $name);
            self::assertNotEmpty($event->violations, $name);
        }
    }

    public function test_finished_rejects_unknown_status_extra_and_binding_errors(): void
    {
        $cases = [];

        $unknown = Fixtures::sample('turn.anonymization.finished');
        $unknown['data']['status'] = 'unknown';
        $cases['unknown status'] = $unknown;

        $nullStatus = Fixtures::sample('turn.anonymization.finished');
        $nullStatus['data']['status'] = null;
        $cases['null status'] = $nullStatus;

        $wrongType = Fixtures::sample('turn.anonymization.finished');
        $wrongType['data']['status'] = 42;
        $cases['wrong status type'] = $wrongType;

        $missingStatus = Fixtures::sample('turn.anonymization.finished');
        unset($missingStatus['data']['status']);
        $cases['missing status'] = $missingStatus;

        $extra = Fixtures::sample('turn.anonymization.finished');
        $extra['data']['error'] = 'boom';
        $cases['extra field'] = $extra;

        $mismatch = Fixtures::sample('turn.anonymization.finished');
        $mismatch['data']['turn_id'] = 'cmpl_01j5abcdefghjkmnpqrstuvwxyA';
        $cases['envelope mismatch'] = $mismatch;

        $agent = Fixtures::sample('turn.anonymization.finished');
        $agent['agent'] = Fixtures::orchestrator();
        $cases['agent present'] = $agent;

        foreach ($cases as $name => $wire) {
            $event = $this->decoder->decode($this->json($wire));
            self::assertInstanceOf(ProtocolViolationEvent::class, $event, $name);
        }
    }

    public function test_delta_rejects_invalid_revision_dictionary_and_binding_errors(): void
    {
        $cases = [];

        $negative = Fixtures::sample('turn.dictionary.delta');
        $negative['data']['dictionary_revision'] = -1;
        $cases['negative revision'] = $negative;

        $missingRevision = Fixtures::sample('turn.dictionary.delta');
        unset($missingRevision['data']['dictionary_revision']);
        $cases['missing revision'] = $missingRevision;

        $stringRevision = Fixtures::sample('turn.dictionary.delta');
        $stringRevision['data']['dictionary_revision'] = '2';
        $cases['string revision'] = $stringRevision;

        $missingDelta = Fixtures::sample('turn.dictionary.delta');
        unset($missingDelta['data']['dictionary_delta']);
        $cases['missing delta'] = $missingDelta;

        $listDelta = Fixtures::sample('turn.dictionary.delta');
        $listDelta['data']['dictionary_delta'] = ['alice@example.test'];
        $cases['list delta'] = $listDelta;

        $stringDelta = Fixtures::sample('turn.dictionary.delta');
        $stringDelta['data']['dictionary_delta'] = 'not-a-map';
        $cases['string delta'] = $stringDelta;

        $badKey = Fixtures::sample('turn.dictionary.delta');
        $badKey['data']['dictionary_delta'] = ['bad' => 'alice@example.test'];
        $cases['bad key'] = $badKey;

        $badValue = Fixtures::sample('turn.dictionary.delta');
        $badValue['data']['dictionary_delta'] = ['[EMAIL_1]' => 42];
        $cases['bad value'] = $badValue;

        $extra = Fixtures::sample('turn.dictionary.delta');
        $extra['data']['extra'] = 1;
        $cases['extra field'] = $extra;

        $mismatch = Fixtures::sample('turn.dictionary.delta');
        $mismatch['data']['turn_id'] = 'cmpl_01j5abcdefghjkmnpqrstuvwxyA';
        $cases['envelope mismatch'] = $mismatch;

        $agent = Fixtures::sample('turn.dictionary.delta');
        $agent['agent'] = Fixtures::orchestrator();
        $cases['agent present'] = $agent;

        foreach ($cases as $name => $wire) {
            $event = $this->decoder->decode($this->json($wire));
            self::assertInstanceOf(ProtocolViolationEvent::class, $event, $name);
            // Violation text must never embed a dictionary value.
            foreach ($event->violations as $violation) {
                self::assertStringNotContainsString('alice@example.test', $violation, $name);
            }
        }
    }

    public function test_anonymization_events_require_v3_and_positive_seq(): void
    {
        $v2 = Fixtures::sample('turn.anonymization.started');
        $v2['v'] = 2;
        $event = $this->decoder->decode($this->json($v2));
        self::assertInstanceOf(ProtocolViolationEvent::class, $event);

        $seqZero = Fixtures::sample('turn.anonymization.finished');
        $seqZero['seq'] = 0;
        $event = $this->decoder->decode($this->json($seqZero));
        self::assertInstanceOf(ProtocolViolationEvent::class, $event);
    }

    public function test_otherwise_valid_v2_pii_events_are_redacted_violations_before_dispatch(): void
    {
        $validEventId = 'evt_01j5abcdefghjkmnpqrstvwxyz';
        $validChatId = 'cht_01j5abcdefghjkmnpqrstvwxyz';
        $validTurnId = 'cmpl_01j5abcdefghjkmnpqrstvwxyz';
        foreach (['turn.anonymization.started', 'turn.anonymization.finished', 'turn.dictionary.delta'] as $type) {
            $wire = Fixtures::sample($type);
            $wire['v'] = 2;
            $wire['id'] = $validEventId;
            $wire['chat_id'] = $validChatId;
            $wire['turn_id'] = $validTurnId;
            $wire['data']['turn_id'] = $validTurnId;
            $wire['agent'] = null;
            // The same wire with v=3 decodes typed, proving the v2
            // envelope is otherwise valid for the legacy schema.
            $v3 = $wire;
            $v3['v'] = 3;
            self::assertNotInstanceOf(ProtocolViolationEvent::class, $this->decoder->decode($this->json($v3)), $type.' v3');

            foreach ([new AtpEventDecoder, new AtpEventDecoder(2)] as $decoder) {
                $event = $decoder->decode($this->json($wire));
                self::assertInstanceOf(ProtocolViolationEvent::class, $event, $type);
                self::assertSame([ProtocolViolationEvent::REDACTED_DIAGNOSTIC], $event->violations, $type);
                self::assertSame([], $event->data, $type);
                self::assertSame([], $event->raw(), $type);
                self::assertSame([], $event->envelope->raw, $type);
                self::assertSame([], $event->envelope->extra, $type);
                self::assertNull($event->envelope->agent, $type);
                self::assertSame(2, $event->envelope->v, $type);
                self::assertSame($validEventId, $event->envelope->id, $type);
                self::assertSame($validChatId, $event->envelope->chatId, $type);
                self::assertSame($validTurnId, $event->envelope->turnId, $type);
                self::assertSame($type, $event->envelope->type, $type);
                foreach ($event->violations as $violation) {
                    self::assertStringNotContainsString('alice@example.test', $violation, $type);
                }
            }
        }
    }

    public function test_terminals_carry_protected_metadata_when_present(): void
    {
        foreach (['turn.completed', 'turn.cancelled', 'turn.failed'] as $type) {
            $wire = Fixtures::sample($type);
            $wire['data']['anonymize'] = true;
            $wire['data']['dictionary_revision'] = 3;
            $wire['data']['dictionary_delta'] = ['[EMAIL_1]' => 'alice@example.test'];
            $event = $this->decoder->decode($this->json($wire));

            self::assertNotInstanceOf(ProtocolViolationEvent::class, $event, $type);
            self::assertTrue($event->anonymize, $type);
            self::assertSame(3, $event->dictionaryRevision, $type);
            self::assertSame(['[EMAIL_1]' => 'alice@example.test'], $event->dictionaryDelta, $type);
            self::assertArrayNotHasKey('anonymize', $event->extra, $type);
            self::assertArrayNotHasKey('dictionary_delta', $event->extra, $type);
        }
    }

    public function test_terminals_reject_invalid_protected_metadata(): void
    {
        $cases = [
            'anonymize false' => ['anonymize' => false],
            'anonymize string' => ['anonymize' => 'true'],
            'anonymize null' => ['anonymize' => null],
            'negative revision' => ['dictionary_revision' => -1],
            'string revision' => ['dictionary_revision' => '3'],
            'bad delta key' => ['dictionary_delta' => ['bad' => 'alice@example.test']],
            'bad delta value' => ['dictionary_delta' => ['[EMAIL_1]' => '']],
            'list delta' => ['dictionary_delta' => ['alice@example.test']],
        ];
        foreach ($cases as $name => $patch) {
            foreach (['turn.completed', 'turn.cancelled', 'turn.failed'] as $type) {
                $wire = Fixtures::sample($type);
                foreach ($patch as $key => $value) {
                    $wire['data'][$key] = $value;
                }
                $event = $this->decoder->decode($this->json($wire));
                self::assertInstanceOf(ProtocolViolationEvent::class, $event, $name.' / '.$type);
                foreach ($event->violations as $violation) {
                    self::assertStringNotContainsString('alice@example.test', $violation, $name.' / '.$type);
                }
            }
        }
    }

    public function test_terminals_without_protected_metadata_stay_null(): void
    {
        $completed = $this->decoder->decode($this->json(Fixtures::sample('turn.completed')));
        self::assertInstanceOf(TurnCompletedEvent::class, $completed);
        self::assertNull($completed->anonymize);
        self::assertNull($completed->dictionaryRevision);
        self::assertNull($completed->dictionaryDelta);

        $cancelled = $this->decoder->decode($this->json(Fixtures::sample('turn.cancelled')));
        self::assertInstanceOf(TurnCancelledEvent::class, $cancelled);
        self::assertNull($cancelled->anonymize);

        $failed = $this->decoder->decode($this->json(Fixtures::sample('turn.failed')));
        self::assertInstanceOf(TurnFailedEvent::class, $failed);
        self::assertNull($failed->anonymize);
    }

    public function test_finished_unknown_status_uses_fixed_diagnostic_without_leaking_value(): void
    {
        $wire = Fixtures::sample('turn.anonymization.finished');
        $wire['data']['status'] = 'alice@example.test';
        $event = $this->decoder->decode($this->json($wire));

        self::assertInstanceOf(ProtocolViolationEvent::class, $event);
        self::assertSame([ProtocolViolationEvent::REDACTED_DIAGNOSTIC], $event->violations);
        self::assertSame([], $event->data);
        self::assertSame([], $event->raw());
        self::assertSame([], $event->envelope->raw);
        self::assertSame([], $event->envelope->extra);
        self::assertNull($event->envelope->agent);
    }

    public function test_rejected_pii_events_do_not_expose_originals_in_public_views(): void
    {
        $secret = 'alice@example.test';
        $cases = [];
        $deltaMismatch = Fixtures::sample('turn.dictionary.delta');
        $deltaMismatch['data']['turn_id'] = 'cmpl_01j5abcdefghjkmnpqrstuvwxyA';
        $cases['delta mismatch'] = $deltaMismatch;
        $deltaMalformed = Fixtures::sample('turn.dictionary.delta');
        $deltaMalformed['data']['dictionary_delta'] = ['bad' => $secret];
        $cases['delta malformed'] = $deltaMalformed;
        $terminalMismatch = Fixtures::sample('turn.completed');
        $terminalMismatch['data']['turn_id'] = 'cmpl_01j5abcdefghjkmnpqrstuvwxyA';
        $terminalMismatch['data']['dictionary_delta'] = ['[EMAIL_1]' => $secret];
        $cases['terminal mismatch'] = $terminalMismatch;
        $terminalMalformed = Fixtures::sample('turn.failed');
        $terminalMalformed['data']['dictionary_delta'] = ['bad' => $secret];
        $terminalMalformed['data']['dictionary_revision'] = 1;
        $cases['terminal malformed delta'] = $terminalMalformed;
        $startedExtra = Fixtures::sample('turn.anonymization.started');
        $startedExtra['data']['dictionary'] = ['[EMAIL_1]' => $secret];
        $cases['anonymization started dictionary field'] = $startedExtra;
        $finishedMismatch = Fixtures::sample('turn.anonymization.finished');
        $finishedMismatch['data']['turn_id'] = 'cmpl_01j5abcdefghjkmnpqrstuvwxyA';
        $finishedMismatch['data']['dictionary_delta'] = ['[EMAIL_1]' => $secret];
        $cases['anonymization finished mismatch'] = $finishedMismatch;
        $v2 = Fixtures::sample('turn.dictionary.delta');
        $v2['v'] = 2;
        $cases['legacy v2 delta'] = $v2;
        $seqZero = Fixtures::sample('turn.dictionary.delta');
        $seqZero['seq'] = 0;
        $cases['delta seq zero'] = $seqZero;
        $cost = Fixtures::sample('turn.completed');
        $cost['data']['anonymize'] = true;
        $cost['data']['dictionary_delta'] = ['[EMAIL_1]' => $secret];
        $cost['data']['usage']['cost_usd'] = 'bad';
        $cases['terminal cost violation'] = $cost;
        // A plausible dictionary field on a non-PII type is still PII.
        $plausible = Fixtures::sample('agent.text.delta');
        $plausible['data']['dictionary_delta'] = ['[EMAIL_1]' => $secret];
        $plausible['data']['delta'] = 42;
        $cases['plausible dictionary field'] = $plausible;
        // Fixture ids are docs examples with non-canonical ULIDs; only
        // canonical evt_/cht_/cmpl_ ids are preserved in sanitized
        // violations, so use valid ids to assert preservation.
        $validEventId = 'evt_01j5abcdefghjkmnpqrstvwxyz';
        $validChatId = 'cht_01j5abcdefghjkmnpqrstvwxyz';
        $validTurnId = 'cmpl_01j5abcdefghjkmnpqrstvwxyz';
        foreach ($cases as $name => $wire) {
            // Keep the legacy v2 wire on its original fixture ids: its
            // violation is triggered by the v2 schema gate, which only
            // rejects the non-canonical fixture envelope.
            if ($name !== 'legacy v2 delta') {
                $wire['id'] = $validEventId;
                $wire['chat_id'] = $validChatId;
                if (($wire['data']['turn_id'] ?? null) === $wire['turn_id']) {
                    $wire['data']['turn_id'] = $validTurnId;
                }
                $wire['turn_id'] = $validTurnId;
            }
            $event = $this->decoder->decode($this->json($wire));
            self::assertInstanceOf(ProtocolViolationEvent::class, $event, $name);
            self::assertSame([ProtocolViolationEvent::REDACTED_DIAGNOSTIC], $event->violations, $name.' violations');
            self::assertSame([], $event->data, $name.' data');
            self::assertSame([], $event->raw(), $name.' raw');
            self::assertSame([], $event->envelope->raw, $name.' envelope raw');
            self::assertSame([], $event->envelope->extra, $name.' envelope extra');
            self::assertNull($event->envelope->agent, $name.' agent');
            self::assertSame($wire['v'], $event->envelope->v, $name.' v');
            // The legacy v2 wire keeps non-canonical fixture ids, which
            // sanitization clears; all other wires use valid ids.
            self::assertSame($name === 'legacy v2 delta' ? '' : $wire['id'], $event->envelope->id, $name.' id');
            self::assertSame($wire['seq'], $event->envelope->seq, $name.' seq');
            self::assertSame($wire['ts'], $event->envelope->ts, $name.' ts');
            self::assertSame($wire['chat_id'], $event->envelope->chatId, $name.' chatId');
            self::assertSame($name === 'legacy v2 delta' ? null : $wire['turn_id'], $event->envelope->turnId, $name.' turnId');
            self::assertSame($wire['type'], $event->envelope->type, $name.' type');
        }
    }

    public function test_sanitized_violation_clears_malformed_identifiers_and_preserves_valid_metadata(): void
    {
        $secret = 'alice@example.test';
        $validEventId = 'evt_01j5abcdefghjkmnpqrstvwxyz';
        $validChatId = 'cht_01j5abcdefghjkmnpqrstvwxyz';
        $validTurnId = 'cmpl_01j5abcdefghjkmnpqrstvwxyz';
        $makeWire = static function () use ($secret, $validEventId, $validChatId, $validTurnId): array {
            $wire = Fixtures::sample('turn.dictionary.delta');
            $wire['id'] = $validEventId;
            $wire['chat_id'] = $validChatId;
            $wire['turn_id'] = $validTurnId;
            $wire['data']['turn_id'] = $validTurnId;
            $wire['data']['dictionary_delta'] = ['bad' => $secret];

            return $wire;
        };
        $assertSanitized = function (ProtocolViolationEvent $event, string $expectedId, string $expectedChatId, ?string $expectedTurnId, string $label): void {
            self::assertSame([ProtocolViolationEvent::REDACTED_DIAGNOSTIC], $event->violations, $label.' violations');
            self::assertSame([], $event->data, $label.' data');
            self::assertSame([], $event->raw(), $label.' raw');
            self::assertSame([], $event->envelope->raw, $label.' envelope raw');
            self::assertSame([], $event->envelope->extra, $label.' envelope extra');
            self::assertNull($event->envelope->agent, $label.' agent');
            self::assertSame(3, $event->envelope->v, $label.' v');
            self::assertSame(1, $event->envelope->seq, $label.' seq');
            self::assertSame('2026-08-17T14:00:00Z', $event->envelope->ts, $label.' ts');
            self::assertSame('turn.dictionary.delta', $event->envelope->type, $label.' type');
            self::assertSame($expectedId, $event->envelope->id, $label.' id');
            self::assertSame($expectedChatId, $event->envelope->chatId, $label.' chatId');
            self::assertSame($expectedTurnId, $event->envelope->turnId, $label.' turnId');
        };

        $event = $this->decoder->decode($this->json($makeWire()));
        self::assertInstanceOf(ProtocolViolationEvent::class, $event);
        $assertSanitized($event, $validEventId, $validChatId, $validTurnId, 'valid');

        $invalidByField = [
            'id' => [
                'too short' => 'evt_01j5abcdefghjkmnpqrstvwxy',
                'too long' => 'evt_01j5abcdefghjkmnpqrstvwxyz1',
                'first char 8' => 'evt_81j5abcdefghjkmnpqrstvwxyz',
                'first char 9' => 'evt_91j5abcdefghjkmnpqrstvwxyz',
                'forbidden I' => 'evt_01j5abcdefghjkmnpqrstvwxyI',
                'forbidden L' => 'evt_01j5abcdefghjkmnpqrstvwxyL',
                'forbidden O' => 'evt_01j5abcdefghjkmnpqrstvwxyO',
                'forbidden U' => 'evt_01j5abcdefghjkmnpqrstvwxyU',
                'forbidden i' => 'evt_01j5abcdefghjkmnpqrstvwxyi',
                'forbidden l' => 'evt_01j5abcdefghjkmnpqrstvwxyl',
                'forbidden o' => 'evt_01j5abcdefghjkmnpqrstvwxyo',
                'forbidden u' => 'evt_01j5abcdefghjkmnpqrstvwxyu',
                'trailing newline' => $validEventId."\n",
                'wrong prefix' => $validChatId,
                'invalid character' => 'evt_01j5abcdefghjkmnpqrstvwxy-',
            ],
            'chat_id' => [
                'too short' => 'cht_01j5abcdefghjkmnpqrstvwxy',
                'too long' => 'cht_01j5abcdefghjkmnpqrstvwxyz1',
                'first char 8' => 'cht_81j5abcdefghjkmnpqrstvwxyz',
                'forbidden I' => 'cht_01j5abcdefghjkmnpqrstvwxyI',
                'forbidden u' => 'cht_01j5abcdefghjkmnpqrstvwxyu',
                'trailing newline' => $validChatId."\n",
                'wrong prefix' => $validEventId,
            ],
            'turn_id' => [
                'too short' => 'cmpl_01j5abcdefghjkmnpqrstvwxy',
                'too long' => 'cmpl_01j5abcdefghjkmnpqrstvwxyz1',
                'first char 8' => 'cmpl_81j5abcdefghjkmnpqrstvwxyz',
                'forbidden I' => 'cmpl_01j5abcdefghjkmnpqrstvwxyI',
                'forbidden u' => 'cmpl_01j5abcdefghjkmnpqrstvwxyu',
                'trailing newline' => $validTurnId."\n",
                'wrong prefix' => $validEventId,
            ],
        ];
        foreach ($invalidByField as $field => $invalids) {
            foreach ($invalids as $label => $invalid) {
                $wire = $makeWire();
                $wire[$field] = $invalid;
                if ($field === 'turn_id') {
                    $wire['data']['turn_id'] = $invalid;
                }
                $event = $this->decoder->decode($this->json($wire));
                self::assertInstanceOf(ProtocolViolationEvent::class, $event, $field.' '.$label);
                $assertSanitized(
                    $event,
                    $field === 'id' ? '' : $validEventId,
                    $field === 'chat_id' ? '' : $validChatId,
                    $field === 'turn_id' ? null : $validTurnId,
                    $field.' '.$label,
                );
            }
        }
    }

    public function test_rejected_pii_events_strip_short_sibling_values_and_untrusted_identity(): void
    {
        $short = 'x';
        $sibling = 'ab';

        $deltaShort = Fixtures::sample('turn.dictionary.delta');
        $deltaShort['data']['dictionary_delta'] = ['[ID_DOC_1]' => $short];
        $deltaShort['data']['note'] = $sibling;
        $deltaShort['data']['turn_id'] = 'bad-turn';
        $deltaShort['id'] = 'not-an-event-id-'.$sibling;
        $deltaShort['ts'] = 'not-a-timestamp-'.$short;
        $deltaShort['chat_id'] = 'bad-chat-'.$sibling;
        $deltaShort['turn_id'] = 'bad-turn-'.$short;
        $deltaShort['agent'] = Fixtures::orchestrator($sibling);
        $deltaShort['envelope_extra'] = $sibling;

        $event = $this->decoder->decode($this->json($deltaShort));
        self::assertInstanceOf(ProtocolViolationEvent::class, $event);
        self::assertSame([ProtocolViolationEvent::REDACTED_DIAGNOSTIC], $event->violations);
        self::assertSame([], $event->data);
        self::assertSame([], $event->raw());
        self::assertSame([], $event->envelope->raw);
        self::assertSame([], $event->envelope->extra);
        self::assertNull($event->envelope->agent);
        self::assertSame(3, $event->envelope->v);
        self::assertSame('', $event->envelope->id);
        self::assertSame('', $event->envelope->ts);
        self::assertSame('', $event->envelope->chatId);
        self::assertNull($event->envelope->turnId);
        self::assertSame('turn.dictionary.delta', $event->envelope->type);

        $unknownWithDict = Fixtures::envelope(0, 'evt_01j5abcdefghjkmnpqrstuvwxy1', '2026-08-17T14:00:00Z', 'custom.secret_event', [
            '[ID_DOC_1]' => $short,
            'sibling' => $sibling,
        ], Fixtures::orchestrator($sibling));
        $unknownEvent = $this->decoder->decode($this->json($unknownWithDict));
        self::assertInstanceOf(ProtocolViolationEvent::class, $unknownEvent);
        self::assertSame([ProtocolViolationEvent::REDACTED_DIAGNOSTIC], $unknownEvent->violations);
        self::assertSame('protocol.violation', $unknownEvent->envelope->type);
        self::assertSame([], $unknownEvent->data);
        self::assertSame([], $unknownEvent->raw());
        self::assertNull($unknownEvent->envelope->agent);
    }

    public function test_ordinary_unknown_and_non_pii_violation_remain_unchanged(): void
    {
        $unknownWire = Fixtures::envelope(1, 'evt_01j5abcdefghjkmnpqrstuvwxy1', '2026-08-17T14:00:00Z', 'custom.future.event', [
            'note' => 'kept',
        ], Fixtures::orchestrator(), extra: ['env_flag' => true]);
        $unknown = $this->decoder->decode($this->json($unknownWire));
        self::assertSame('custom.future.event', $unknown->envelope->type);
        self::assertSame($unknownWire, $unknown->raw());
        self::assertSame(['env_flag' => true], $unknown->envelope->extra);
        self::assertNotNull($unknown->envelope->agent);

        $terminal = Fixtures::sample('turn.cancelled');
        $terminal['data']['reason'] = 42;
        $terminal['extra_top'] = 'kept';
        $event = $this->decoder->decode($this->json($terminal));
        self::assertInstanceOf(ProtocolViolationEvent::class, $event);
        self::assertSame($terminal['data'], $event->data);
        self::assertSame($terminal, $event->raw());
        self::assertSame(['extra_top' => 'kept'], $event->envelope->extra);
        self::assertSame(['turn.cancelled: payload field "reason" must be a string, got int.'], $event->violations);
    }

    public function test_rejected_non_pii_event_keeps_original_data_unchanged(): void
    {
        $wire = Fixtures::sample('agent.text.delta');
        $wire['data']['delta'] = 42;
        $wire['data']['note'] = 'kept';
        $event = $this->decoder->decode($this->json($wire));
        self::assertInstanceOf(ProtocolViolationEvent::class, $event);
        self::assertSame($wire['data'], $event->data);
        self::assertSame($wire, $event->raw());
        $terminal = Fixtures::sample('turn.completed');
        $terminal['data']['turn_id'] = 'cmpl_01j5abcdefghjkmnpqrstuvwxyA';
        $event = $this->decoder->decode($this->json($terminal));
        self::assertInstanceOf(ProtocolViolationEvent::class, $event);
        self::assertSame($terminal['data'], $event->data);
    }

    public function test_state_parse_error_with_plausible_dictionary_fields_does_not_leak(): void
    {
        $secret = 'alice@example.test';
        $wire = Fixtures::sample('turn.dictionary.delta');
        $wire['id'] = 42;
        try {
            $this->decoder->decode($this->json($wire));
            self::fail('State parse error was accepted.');
        } catch (ProtocolViolationException $e) {
            self::assertStringNotContainsString($secret, $e->getMessage());
            self::assertStringNotContainsString($secret, (string) json_encode($e->context()));
            self::assertNull($e->getPrevious());
        }
        try {
            $this->decoder->decode('{not-json-'.$secret);
            self::fail('JSON parse error was accepted.');
        } catch (ProtocolViolationException $e) {
            self::assertStringNotContainsString($secret, $e->getMessage());
            self::assertStringNotContainsString($secret, (string) json_encode($e->context()));
        }
    }

    public function test_terminals_reject_envelope_payload_turn_mismatch_including_null(): void
    {
        foreach (['turn.completed', 'turn.cancelled', 'turn.failed'] as $type) {
            $mismatch = Fixtures::sample($type);
            $mismatch['data']['turn_id'] = 'cmpl_01j5abcdefghjkmnpqrstuvwxyA';
            $event = $this->decoder->decode($this->json($mismatch));
            self::assertInstanceOf(ProtocolViolationEvent::class, $event, $type.' mismatch');
            self::assertContains(sprintf('%s: payload turn_id must match the envelope turn_id.', $type), $event->violations, $type.' mismatch');

            $nullEnvelope = Fixtures::sample($type);
            $nullEnvelope['turn_id'] = null;
            $event = $this->decoder->decode($this->json($nullEnvelope));
            self::assertInstanceOf(ProtocolViolationEvent::class, $event, $type.' null envelope');

            $nullPayload = Fixtures::sample($type);
            $nullPayload['data']['turn_id'] = null;
            $event = $this->decoder->decode($this->json($nullPayload));
            self::assertInstanceOf(ProtocolViolationEvent::class, $event, $type.' null payload');

            $protectedMismatch = Fixtures::sample($type);
            $protectedMismatch['data']['anonymize'] = true;
            $protectedMismatch['data']['dictionary_revision'] = 3;
            $protectedMismatch['turn_id'] = null;
            $event = $this->decoder->decode($this->json($protectedMismatch));
            self::assertInstanceOf(ProtocolViolationEvent::class, $event, $type.' protected null envelope');
        }
    }

    public function test_dictionary_delta_requires_wire_object_raw(): void
    {
        $secret = 'alice@example.test';
        $turn = 'cmpl_01j5abcdefghjkmnpqrstvwxyz';
        $object = '{"v":3,"id":"evt_01j5abcdefghjkmnpqrstvwxyz","seq":1,"ts":"2026-08-17T14:00:00Z","chat_id":"cht_01j5abcdefghjkmnpqrstvwxyz","turn_id":"'.$turn.'","agent":null,"type":"turn.dictionary.delta","data":{"turn_id":"'.$turn.'","dictionary_delta":{},"dictionary_revision":0}}';
        $array = '{"v":3,"id":"evt_01j5abcdefghjkmnpqrstvwxyz","seq":1,"ts":"2026-08-17T14:00:00Z","chat_id":"cht_01j5abcdefghjkmnpqrstvwxyz","turn_id":"'.$turn.'","agent":null,"type":"turn.dictionary.delta","data":{"turn_id":"'.$turn.'","dictionary_delta":[],"dictionary_revision":0,"note":"'.$secret.'"}}';
        $null = '{"v":3,"id":"evt_01j5abcdefghjkmnpqrstvwxyz","seq":1,"ts":"2026-08-17T14:00:00Z","chat_id":"cht_01j5abcdefghjkmnpqrstvwxyz","turn_id":"'.$turn.'","agent":null,"type":"turn.dictionary.delta","data":{"turn_id":"'.$turn.'","dictionary_delta":null,"dictionary_revision":0}}';
        $list = '{"v":3,"id":"evt_01j5abcdefghjkmnpqrstvwxyz","seq":1,"ts":"2026-08-17T14:00:00Z","chat_id":"cht_01j5abcdefghjkmnpqrstvwxyz","turn_id":"'.$turn.'","agent":null,"type":"turn.dictionary.delta","data":{"turn_id":"'.$turn.'","dictionary_delta":["'.$secret.'"],"dictionary_revision":0}}';

        $event = $this->decoder->decode($object);
        self::assertInstanceOf(TurnDictionaryDeltaEvent::class, $event);
        self::assertSame([], $event->dictionaryDelta);
        self::assertSame(0, $event->dictionaryRevision);

        foreach (['wire array' => $array, 'wire null' => $null, 'wire list' => $list] as $name => $raw) {
            $event = $this->decoder->decode($raw);
            self::assertInstanceOf(ProtocolViolationEvent::class, $event, $name);
            self::assertSame([ProtocolViolationEvent::REDACTED_DIAGNOSTIC], $event->violations, $name);
            self::assertSame([], $event->data, $name);
            self::assertSame([], $event->raw(), $name);
            self::assertSame([], $event->envelope->raw, $name);
            self::assertSame([], $event->envelope->extra, $name);
            self::assertNull($event->envelope->agent, $name);
            foreach ($event->violations as $violation) {
                self::assertStringNotContainsString($secret, $violation, $name);
            }
        }
    }

    public function test_terminal_dictionary_requires_wire_object_raw(): void
    {
        $secret = 'alice@example.test';
        $turn = 'cmpl_01j5abcdefghjkmnpqrstvwxyz';
        $usage = '{"input_tokens":120,"output_tokens":450,"cost_usd":0.42,"duration_ms":8123,"sprite_ms":0}';
        $makeTerminal = static function (string $type, string $extraData, string $turn, string $usage): string {
            $base = match ($type) {
                'turn.completed' => '"turn_id":"'.$turn.'","usage":'.$usage.',"cost":0.42,"chat_usage":'.$usage.',"chat_cost":0.42,"finish_reason":"completed"',
                'turn.cancelled' => '"turn_id":"'.$turn.'","reason":"user_cancelled","usage":'.$usage.',"cost":0.42,"chat_usage":'.$usage.',"chat_cost":0.42',
                default => '"turn_id":"'.$turn.'","code":"provider_error","message":"Il provider non risponde","usage":'.$usage.',"cost":0.42,"chat_usage":'.$usage.',"chat_cost":0.42',
            };

            return '{"v":3,"id":"evt_01j5abcdefghjkmnpqrstvwxyz","seq":1,"ts":"2026-08-17T14:00:00Z","chat_id":"cht_01j5abcdefghjkmnpqrstvwxyz","turn_id":"'.$turn.'","agent":null,"type":"'.$type.'","data":{'.$base.$extraData.'}}';
        };

        foreach (['turn.completed', 'turn.cancelled', 'turn.failed'] as $type) {
            $event = $this->decoder->decode($makeTerminal($type, ',"anonymize":true,"dictionary_revision":1,"dictionary_delta":{}', $turn, $usage));
            self::assertNotInstanceOf(ProtocolViolationEvent::class, $event, $type.' wire object');
            self::assertTrue($event->anonymize, $type);
            self::assertSame([], $event->dictionaryDelta, $type);

            $event = $this->decoder->decode($makeTerminal($type, '', $turn, $usage));
            self::assertNotInstanceOf(ProtocolViolationEvent::class, $event, $type.' absent');
            self::assertNull($event->dictionaryDelta, $type.' absent');

            foreach (['wire array' => ',"dictionary_delta":[]', 'wire null' => ',"dictionary_delta":null', 'wire list' => ',"dictionary_delta":["'.$secret.'"]'] as $name => $extra) {
                $event = $this->decoder->decode($makeTerminal($type, $extra, $turn, $usage));
                self::assertInstanceOf(ProtocolViolationEvent::class, $event, $type.' '.$name);
                self::assertSame([ProtocolViolationEvent::REDACTED_DIAGNOSTIC], $event->violations, $type.' '.$name);
                self::assertSame([], $event->data, $type.' '.$name);
                self::assertSame([], $event->raw(), $type.' '.$name);
                foreach ($event->violations as $violation) {
                    self::assertStringNotContainsString($secret, $violation, $type.' '.$name);
                }
            }
        }
    }

    public function test_legacy_non_dictionary_empty_containers_still_decode(): void
    {
        $unknown = $this->decoder->decode('{"v":3,"id":"evt_01j5abcdefghjkmnpqrstvwxyz","seq":1,"ts":"2026-08-17T14:00:00Z","chat_id":"cht_01j5abcdefghjkmnpqrstvwxyz","turn_id":"cmpl_01j5abcdefghjkmnpqrstvwxyz","agent":null,"type":"custom.future.event","data":{"note":"kept","empty_list":[]}}');
        self::assertNotInstanceOf(ProtocolViolationEvent::class, $unknown);
        self::assertSame('custom.future.event', $unknown->envelope->type);

        $ping = $this->decoder->decode('{"v":3,"id":"evt_01j5abcdefghjkmnpqrstvwxyz","seq":0,"ts":"2026-08-17T14:00:00Z","chat_id":"cht_01j5abcdefghjkmnpqrstvwxyz","turn_id":null,"agent":null,"type":"ping","data":[]}');
        self::assertSame('ping', $ping->envelope->type);
        self::assertNotInstanceOf(ProtocolViolationEvent::class, $ping);

        $wire = Fixtures::sample('turn.completed');
        $event = $this->decoder->decode($this->json($wire));
        self::assertInstanceOf(TurnCompletedEvent::class, $event);
        self::assertNull($event->dictionaryDelta);
    }
}
