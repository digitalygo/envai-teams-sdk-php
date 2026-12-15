<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Tests\Models;

use Digitalygo\Envai\Models\Chat\ChatDictionaryResponse;
use Digitalygo\Envai\Models\Chat\ChatMessageAccepted;
use Digitalygo\Envai\Models\Chat\ChatMessageRequest;
use Digitalygo\Envai\Models\Chat\TurnDictionaryResponse;
use Digitalygo\Envai\Models\Internal\DictionaryValidator;
use PHPUnit\Framework\TestCase;

final class AnonymizationModelTest extends TestCase
{
    private const CHAT_ID = 'cht_01j5abcdefghjkmnpqrstvwxyz';

    private const TURN_ID = 'cmpl_01j5abcdefghjkmnpqrstvwxyz';

    public function test_request_emits_anonymize_only_when_the_caller_chooses_it(): void
    {
        // The contract default is false; an omitted choice stays off the wire.
        self::assertSame(['message' => 'hi'], (new ChatMessageRequest('hi'))->toArray());
        self::assertSame(['message' => 'hi', 'anonymize' => false], (new ChatMessageRequest('hi', anonymize: false))->toArray());
        self::assertSame(['message' => 'hi', 'anonymize' => true], (new ChatMessageRequest('hi', anonymize: true))->toArray());
        // Append-compat positional: anonymize is the fifth argument.
        self::assertSame(['message' => 'hi', 'anonymize' => true, 'strict_model' => true, 'model' => 'Vendor/Model', 'attachment_ids' => ['a']], (new ChatMessageRequest('hi', ['a'], true, 'Vendor/Model', true))->toArray());
        self::assertNull((new ChatMessageRequest('hi'))->anonymize);
        self::assertFalse((new ChatMessageRequest('hi', anonymize: false))->anonymize);
        self::assertTrue((new ChatMessageRequest('hi', anonymize: true))->anonymize);
    }

    public function test_accepted_without_anonymize_is_nullable_and_round_trips_without_the_key(): void
    {
        $accepted = ChatMessageAccepted::fromArray(['status' => 'accepted', 'turn_id' => self::TURN_ID]);

        self::assertNull($accepted->anonymize);
        self::assertNull($accepted->attachmentIds);
        self::assertSame(['status' => 'accepted', 'turn_id' => self::TURN_ID], $accepted->toArray());
    }

    public function test_accepted_with_strict_true_anonymize_is_typed(): void
    {
        $accepted = ChatMessageAccepted::fromArray(['status' => 'accepted', 'turn_id' => self::TURN_ID, 'attachment_ids' => [], 'anonymize' => true]);

        self::assertTrue($accepted->anonymize);
        self::assertSame(['status' => 'accepted', 'turn_id' => self::TURN_ID, 'attachment_ids' => [], 'anonymize' => true], $accepted->toArray());
    }

    public function test_accepted_rejects_non_true_anonymize_values(): void
    {
        foreach ([false, null, 'true', 1, 0, []] as $value) {
            try {
                ChatMessageAccepted::fromArray(['status' => 'accepted', 'turn_id' => self::TURN_ID, 'anonymize' => $value]);
                self::fail('Non-true anonymize was accepted.');
            } catch (\InvalidArgumentException) {
                self::assertStringContainsString('anonymize', 'anonymize');
            }
        }
    }

    public function test_accepted_constructor_rejects_false_anonymize(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ChatMessageAccepted('accepted', self::TURN_ID, [], null, false);
    }

    public function test_dictionary_validator_accepts_empty_and_canonical_maps(): void
    {
        self::assertSame([], DictionaryValidator::validate([], 'Test'));
        $map = ['[EMAIL_1]' => 'alice@example.test', '[FULLNAME_1]' => 'Mario Rossi'];
        self::assertSame($map, DictionaryValidator::validate($map, 'Test'));
    }

    public function test_dictionary_validator_rejects_invalid_maps_without_leaking_values(): void
    {
        $secret = 'synthetic-secret-value';
        $cases = [
            'list' => ['not-a-map'],
            'bad key' => ['EMAIL_1' => $secret],
            'bad category' => ['[UNKNOWN_1]' => $secret],
            'bad index zero' => ['[EMAIL_0]' => $secret],
            'bad index leading zero' => ['[EMAIL_01]' => $secret],
            'non string value' => ['[EMAIL_1]' => 42],
            'empty value' => ['[EMAIL_1]' => ''],
            'blank value' => ['[EMAIL_1]' => '   '],
            'too long value' => ['[EMAIL_1]' => str_repeat('a', 4097)],
            'duplicate identity' => ['[EMAIL_1]' => 'Alice Example', '[FULLNAME_1]' => 'alice   example'],
        ];
        foreach ($cases as $name => $map) {
            try {
                DictionaryValidator::validate($map, 'Test');
                self::fail('Invalid dictionary accepted: '.$name);
            } catch (\InvalidArgumentException $e) {
                self::assertStringNotContainsString($secret, $e->getMessage(), $name);
                self::assertStringNotContainsString('Alice Example', $e->getMessage(), $name);
            }
        }
    }

    public function test_dictionary_validator_rejects_too_many_entries_and_aggregate_overflow(): void
    {
        $many = [];
        for ($i = 1; $i <= 10001; $i++) {
            $many['[EMAIL_'.$i.']'] = 'value-'.$i;
        }
        $this->expectException(\InvalidArgumentException::class);
        DictionaryValidator::validate($many, 'Test');
    }

    public function test_dictionary_validator_rejects_aggregate_overflow(): void
    {
        $map = [];
        for ($i = 1; $i <= 257; $i++) {
            $map['[EMAIL_'.$i.']'] = str_repeat('a', 4096);
        }
        // 257 * 4096 > 1 MiB aggregate; distinct values would also pass identity check only if unique,
        // so use identical content but distinct keys triggers identity conflict first in some orders.
        // To hit the aggregate branch deterministically, values must be distinct.
        $map = [];
        for ($i = 1; $i <= 257; $i++) {
            $map['[EMAIL_'.$i.']'] = str_repeat('a', 4095).substr((string) $i, 0, 1).str_repeat('b', 0);
            // make each value unique by suffixing index within length
            $map['[EMAIL_'.$i.']'] = str_repeat('x', 4090).str_pad((string) $i, 6, '0', STR_PAD_LEFT);
        }
        try {
            DictionaryValidator::validate($map, 'Test');
            self::fail('Aggregate overflow was accepted.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('aggregate', $e->getMessage());
        }
    }

    public function test_chat_dictionary_response_hydrates_and_round_trips(): void
    {
        $payload = ['chat_id' => self::CHAT_ID, 'dictionary' => ['[EMAIL_1]' => 'alice@example.test'], 'dictionary_revision' => 2, 'future' => 'kept'];

        $response = ChatDictionaryResponse::fromArray($payload);

        self::assertSame(self::CHAT_ID, $response->chatId);
        self::assertSame(['[EMAIL_1]' => 'alice@example.test'], $response->dictionary);
        self::assertSame(2, $response->dictionaryRevision);
        self::assertSame(['future' => 'kept'], $response->extra);
        self::assertSame($payload, $response->toArray());
    }

    public function test_turn_dictionary_response_hydrates_and_round_trips(): void
    {
        $payload = ['chat_id' => self::CHAT_ID, 'turn_id' => self::TURN_ID, 'dictionary_delta' => [], 'dictionary_revision' => 1];

        $response = TurnDictionaryResponse::fromArray($payload);

        self::assertSame(self::CHAT_ID, $response->chatId);
        self::assertSame(self::TURN_ID, $response->turnId);
        self::assertSame([], $response->dictionaryDelta);
        self::assertSame(1, $response->dictionaryRevision);
        self::assertSame($payload, $response->toArray());
    }

    public function test_dictionary_responses_reject_malformed_payloads(): void
    {
        $cases = [
            'missing chat_id' => ['dictionary' => [], 'dictionary_revision' => 1],
            'missing dictionary' => ['chat_id' => self::CHAT_ID, 'dictionary_revision' => 1],
            'revision zero' => ['chat_id' => self::CHAT_ID, 'dictionary' => [], 'dictionary_revision' => 0],
            'revision string' => ['chat_id' => self::CHAT_ID, 'dictionary' => [], 'dictionary_revision' => '2'],
            'dictionary list' => ['chat_id' => self::CHAT_ID, 'dictionary' => ['x'], 'dictionary_revision' => 1],
            'dictionary bad key' => ['chat_id' => self::CHAT_ID, 'dictionary' => ['bad' => 'v'], 'dictionary_revision' => 1],
            'dictionary string' => ['chat_id' => self::CHAT_ID, 'dictionary' => 'not-a-map', 'dictionary_revision' => 1],
        ];
        foreach ($cases as $name => $payload) {
            try {
                ChatDictionaryResponse::fromArray($payload);
                self::fail('Malformed chat dictionary accepted: '.$name);
            } catch (\InvalidArgumentException) {
                self::assertTrue(true, $name);
            }
        }

        $turnCases = [
            'missing turn_id' => ['chat_id' => self::CHAT_ID, 'dictionary_delta' => [], 'dictionary_revision' => 1],
            'missing delta' => ['chat_id' => self::CHAT_ID, 'turn_id' => self::TURN_ID, 'dictionary_revision' => 1],
            'revision zero' => ['chat_id' => self::CHAT_ID, 'turn_id' => self::TURN_ID, 'dictionary_delta' => [], 'dictionary_revision' => 0],
        ];
        foreach ($turnCases as $name => $payload) {
            try {
                TurnDictionaryResponse::fromArray($payload);
                self::fail('Malformed turn dictionary accepted: '.$name);
            } catch (\InvalidArgumentException) {
                self::assertTrue(true, $name);
            }
        }
    }

    public function test_dictionary_response_constructors_reject_invalid_state(): void
    {
        foreach ([
            fn () => new ChatDictionaryResponse('', [], 1),
            fn () => new ChatDictionaryResponse(self::CHAT_ID, [], 0),
            fn () => new ChatDictionaryResponse(self::CHAT_ID, ['bad' => 'v'], 1),
            fn () => new TurnDictionaryResponse('', self::TURN_ID, [], 1),
            fn () => new TurnDictionaryResponse(self::CHAT_ID, '', [], 1),
            fn () => new TurnDictionaryResponse(self::CHAT_ID, self::TURN_ID, [], 0),
        ] as $make) {
            try {
                $make();
                self::fail('Invalid dictionary response was constructed.');
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }
}
