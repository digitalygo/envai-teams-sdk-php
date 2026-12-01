<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Tests\Tools\Security;

use Digitalygo\Envai\Exceptions\ProtocolViolationException;
use Digitalygo\Envai\Models\Json\JsonObject;
use Digitalygo\Envai\Streaming\Atp\AtpEventDecoder;
use Digitalygo\Envai\Streaming\Events\AgentToolRequestEvent;
use Digitalygo\Envai\Streaming\Events\ScopedToolSignature;
use Digitalygo\Envai\Streaming\Events\ToolSignature;
use Digitalygo\Envai\Tests\Tools\Support\FakeJwksTransport;
use Digitalygo\Envai\Tests\Tools\Support\TestKeys;
use Digitalygo\Envai\Tests\Tools\Support\ToolRequestFactory;
use Digitalygo\Envai\Tools\Security\JwksResolver;
use Digitalygo\Envai\Tools\Security\ToolRequestVerifier;
use PHPUnit\Framework\TestCase;

final class ToolRequestVerifierScopedTest extends TestCase
{
    private const JWKS_URL = 'https://control.example/.well-known/jwks.json';

    private const CHAT_ID = 'cht_01ARZ3NDEKTSV4RRFFQ69G5FAV';

    private const TURN_ID = 'cmpl_01ARZ3NDEKTSV4RRFFQ69G5FAV';

    private const CALL_ID = 'tc_01ARZ3NDEKTSV4RRFFQ69G5FAV';

    private const TOOL_NAME = 'send_email';

    /**
     * @param  array<string, mixed>  $document
     */
    private function verifier(array $document, ?FakeJwksTransport $transport = null): ToolRequestVerifier
    {
        $transport ??= new FakeJwksTransport;
        $transport->document = $document;

        return new ToolRequestVerifier(new JwksResolver($transport, self::JWKS_URL));
    }

    public function test_valid_scoped_proof_verifies_and_exposes_typed_proof(): void
    {
        $keys = TestKeys::generate();
        $kid = TestKeys::kid();
        $transport = new FakeJwksTransport;
        $verifier = $this->verifier(TestKeys::jwkDocument($kid, $keys['public']), $transport);

        $event = ToolRequestFactory::scopedSigned(self::CALL_ID, self::TOOL_NAME, ['to' => 'synthetic@example.test'], $keys['secret'], $kid, self::CHAT_ID, self::TURN_ID);

        $verified = $verifier->verifyScoped($event, self::CHAT_ID, self::TURN_ID);

        $this->assertSame(self::CALL_ID, $verified->callId);
        $this->assertSame(self::TOOL_NAME, $verified->toolName);
        $this->assertSame(['to' => 'synthetic@example.test'], $verified->args->toArray());
        $this->assertInstanceOf(ScopedToolSignature::class, $verified->signature->scoped);
        $this->assertInstanceOf(ScopedToolSignature::class, $verified->scopedSignature);
        $this->assertSame(1, $verified->scopedSignature->version);
        $this->assertSame($kid, $verified->scopedSignature->kid);
        $this->assertSame(1, $transport->fetchCount);
    }

    public function test_deterministic_teams_interop_vector_verifies(): void
    {
        // Fixed Ed25519 seed (bytes 00..1f) and hand-written Teams
        // preimage: kid/public/signature below are the deterministic
        // values for this vector, matching the Go foreground broker
        // preimage exactly with no trailing newline.
        $kid = 'sig_01ARZ3NDEKTSV4RRFFQ69G5FAV';
        $document = ['keys' => [[
            'kty' => 'OKP',
            'crv' => 'Ed25519',
            'x' => 'A6EHv_POEL4dcN0Y50vAmWfk1jCbpQ1fHdyGZBJVMbg',
            'kid' => $kid,
            'use' => 'sig',
            'alg' => 'EdDSA',
        ]]];
        $verifier = $this->verifier($document);

        $event = ToolRequestFactory::create(
            self::CALL_ID,
            self::TOOL_NAME,
            new JsonObject(['to' => 'a@b.c', 'subject' => 'hi']),
            new ToolSignature(
                'EdDSA',
                $kid,
                'CWCH-Ih0iWAkXKCCPMOKJHX13kFDLc8TK_rKGfngMBdUm6mqAinefXSPINz0CxBAFbGHgzVSqBCLcFeNyMduDw',
                scoped: new ScopedToolSignature(1, $kid, '1VQwuKWVMSa8A-bwPe95gJPlj84gFuvto4JO2i0OICdrKjFdPk6RnZ-exQEUIYhF6vd9KxT_ZiTXd1dVndOYAw'),
            ),
            chatId: self::CHAT_ID,
            turnId: self::TURN_ID,
            version: 3,
        );

        $verified = $verifier->verifyScoped($event, self::CHAT_ID, self::TURN_ID);

        $this->assertSame(self::CALL_ID, $verified->callId);
        $this->assertSame(['subject' => 'hi', 'to' => 'a@b.c'], $verified->args->toArray());
    }

    public function test_valid_scoped_proof_is_honored_when_legacy_kid_differs(): void
    {
        $keys = TestKeys::generate();
        $scopedKid = 'sig_scoped_rotated';
        $verifier = $this->verifier(TestKeys::jwkDocument($scopedKid, $keys['public']));

        // Legacy kid is unknown to the JWKS and the legacy algorithm
        // and signature are unusable: strict scoped verification must
        // resolve only the scoped kid and must not consult the legacy
        // proof at all.
        $event = ToolRequestFactory::create(
            self::CALL_ID,
            self::TOOL_NAME,
            new JsonObject(['to' => 'synthetic@example.test']),
            new ToolSignature(
                'RS256',
                'sig_legacy_unknown',
                'AAAA',
                scoped: new ScopedToolSignature(1, $scopedKid, TestKeys::signScoped(self::CHAT_ID, self::TURN_ID, self::CALL_ID, self::TOOL_NAME, ['to' => 'synthetic@example.test'], $keys['secret'])),
            ),
            chatId: self::CHAT_ID,
            turnId: self::TURN_ID,
            version: 3,
        );

        $verified = $verifier->verifyScoped($event, self::CHAT_ID, self::TURN_ID);

        $this->assertSame(self::CALL_ID, $verified->callId);
    }

    public function test_missing_scoped_proof_never_falls_back_to_valid_legacy(): void
    {
        $keys = TestKeys::generate();
        $kid = TestKeys::kid();
        $transport = new FakeJwksTransport;
        $verifier = $this->verifier(TestKeys::jwkDocument($kid, $keys['public']), $transport);

        $event = ToolRequestFactory::create(
            self::CALL_ID,
            self::TOOL_NAME,
            new JsonObject(['to' => 'synthetic@example.test']),
            new ToolSignature('EdDSA', $kid, TestKeys::sign(self::CALL_ID, self::TOOL_NAME, ['to' => 'synthetic@example.test'], $keys['secret'])),
            chatId: self::CHAT_ID,
            turnId: self::TURN_ID,
            version: 3,
        );

        // The legacy proof on this event is valid, so `verify()` would
        // pass: the strict API must still reject.
        $this->assertSame(self::CALL_ID, $verifier->verify($event)->callId);

        $this->expectException(ProtocolViolationException::class);
        $this->expectExceptionMessage('scoped proof is missing');

        try {
            $verifier->verifyScoped($event, self::CHAT_ID, self::TURN_ID);
        } finally {
            $this->assertSame(1, $transport->fetchCount, 'Strict rejection happens before any scoped JWKS resolution.');
        }
    }

    public function test_unsupported_version_never_falls_back_to_valid_legacy(): void
    {
        $keys = TestKeys::generate();
        $kid = TestKeys::kid();
        $transport = new FakeJwksTransport;
        $verifier = $this->verifier(TestKeys::jwkDocument($kid, $keys['public']), $transport);

        $event = ToolRequestFactory::create(
            self::CALL_ID,
            self::TOOL_NAME,
            new JsonObject(['to' => 'synthetic@example.test']),
            new ToolSignature(
                'EdDSA',
                $kid,
                TestKeys::sign(self::CALL_ID, self::TOOL_NAME, ['to' => 'synthetic@example.test'], $keys['secret']),
                scoped: new ScopedToolSignature(2, $kid, TestKeys::signScoped(self::CHAT_ID, self::TURN_ID, self::CALL_ID, self::TOOL_NAME, ['to' => 'synthetic@example.test'], $keys['secret'])),
            ),
            chatId: self::CHAT_ID,
            turnId: self::TURN_ID,
            version: 3,
        );

        $this->expectException(ProtocolViolationException::class);
        $this->expectExceptionMessage('unsupported version');

        try {
            $verifier->verifyScoped($event, self::CHAT_ID, self::TURN_ID);
        } finally {
            $this->assertSame(0, $transport->fetchCount);
        }
    }

    public function test_malformed_scoped_proof_in_extra_is_rejected(): void
    {
        $keys = TestKeys::generate();
        $kid = TestKeys::kid();
        $validSig = TestKeys::signScoped(self::CHAT_ID, self::TURN_ID, self::CALL_ID, self::TOOL_NAME, ['to' => 'synthetic@example.test'], $keys['secret']);

        $cases = [
            'string version' => ['version' => '1', 'kid' => $kid, 'sig' => $validSig],
            'float version' => ['version' => 1.0, 'kid' => $kid, 'sig' => $validSig],
            'missing sig' => ['version' => 1, 'kid' => $kid],
            'missing kid' => ['version' => 1, 'sig' => $validSig],
            'empty kid' => ['version' => 1, 'kid' => '', 'sig' => $validSig],
            'empty sig' => ['version' => 1, 'kid' => $kid, 'sig' => ''],
            'null proof' => null,
            'string proof' => 'not-a-proof',
        ];

        foreach ($cases as $name => $rawScoped) {
            $transport = new FakeJwksTransport;
            $verifier = $this->verifier(TestKeys::jwkDocument($kid, $keys['public']), $transport);
            $event = ToolRequestFactory::create(
                self::CALL_ID,
                self::TOOL_NAME,
                new JsonObject(['to' => 'synthetic@example.test']),
                new ToolSignature(
                    'EdDSA',
                    $kid,
                    TestKeys::sign(self::CALL_ID, self::TOOL_NAME, ['to' => 'synthetic@example.test'], $keys['secret']),
                    extra: ['scoped' => $rawScoped],
                ),
                chatId: self::CHAT_ID,
                turnId: self::TURN_ID,
                version: 3,
            );

            try {
                $verifier->verifyScoped($event, self::CHAT_ID, self::TURN_ID);
                $this->fail('Malformed scoped case "'.$name.'" was accepted.');
            } catch (ProtocolViolationException) {
            }

            $this->assertSame(0, $transport->fetchCount, 'Malformed case "'.$name.'" reached JWKS.');
        }
    }

    public function test_scoped_proof_in_extra_is_normalized_and_verifies(): void
    {
        $keys = TestKeys::generate();
        $kid = TestKeys::kid();
        $verifier = $this->verifier(TestKeys::jwkDocument($kid, $keys['public']));

        $event = ToolRequestFactory::create(
            self::CALL_ID,
            self::TOOL_NAME,
            new JsonObject(['to' => 'synthetic@example.test']),
            new ToolSignature(
                'EdDSA',
                $kid,
                TestKeys::sign(self::CALL_ID, self::TOOL_NAME, ['to' => 'synthetic@example.test'], $keys['secret']),
                extra: ['scoped' => [
                    'version' => 1,
                    'kid' => $kid,
                    'sig' => TestKeys::signScoped(self::CHAT_ID, self::TURN_ID, self::CALL_ID, self::TOOL_NAME, ['to' => 'synthetic@example.test'], $keys['secret']),
                    'note' => 'synthetic-extra',
                ]],
            ),
            chatId: self::CHAT_ID,
            turnId: self::TURN_ID,
            version: 3,
        );

        $verified = $verifier->verifyScoped($event, self::CHAT_ID, self::TURN_ID);

        $this->assertSame(self::CALL_ID, $verified->callId);
        $this->assertInstanceOf(ScopedToolSignature::class, $verified->scopedSignature);
        $this->assertSame(['note' => 'synthetic-extra'], $verified->scopedSignature->extra);
    }

    public function test_non_canonicalizable_args_are_rejected_before_jwks(): void
    {
        $keys = TestKeys::generate();
        $kid = TestKeys::kid();
        $transport = new FakeJwksTransport;
        $verifier = $this->verifier(TestKeys::jwkDocument($kid, $keys['public']), $transport);

        $event = ToolRequestFactory::create(
            self::CALL_ID,
            self::TOOL_NAME,
            new JsonObject(['value' => NAN]),
            new ToolSignature('EdDSA', $kid, 'AAAA', scoped: new ScopedToolSignature(1, $kid, TestKeys::signScoped(self::CHAT_ID, self::TURN_ID, self::CALL_ID, self::TOOL_NAME, ['to' => 'synthetic@example.test'], $keys['secret']))),
            chatId: self::CHAT_ID,
            turnId: self::TURN_ID,
            version: 3,
        );

        $this->expectException(ProtocolViolationException::class);
        $this->expectExceptionMessage('cannot be canonicalized');

        try {
            $verifier->verifyScoped($event, self::CHAT_ID, self::TURN_ID);
        } finally {
            $this->assertSame(0, $transport->fetchCount);
        }
    }

    public function test_mismatched_expected_chat_or_turn_is_rejected_before_jwks(): void
    {
        $keys = TestKeys::generate();
        $kid = TestKeys::kid();

        foreach (['cht_01ARZ3NDEKTSV4RRFFQ69G5FBV', 'cmpl_01ARZ3NDEKTSV4RRFFQ69G5FBV'] as $index => $other) {
            $transport = new FakeJwksTransport;
            $verifier = $this->verifier(TestKeys::jwkDocument($kid, $keys['public']), $transport);
            $event = ToolRequestFactory::scopedSigned(self::CALL_ID, self::TOOL_NAME, ['to' => 'synthetic-secret@example.test'], $keys['secret'], $kid, self::CHAT_ID, self::TURN_ID);

            try {
                $verifier->verifyScoped($event, $index === 0 ? $other : self::CHAT_ID, $index === 0 ? self::TURN_ID : $other);
                $this->fail('Mismatched expected context was accepted.');
            } catch (ProtocolViolationException $exception) {
                $this->assertStringNotContainsString('synthetic-secret', $exception->getMessage());
                $this->assertStringNotContainsString($event->signature->scoped?->sig ?? '', $exception->getMessage());
            }

            $this->assertSame(0, $transport->fetchCount);
        }
    }

    public function test_non_v3_and_null_turn_are_rejected_before_jwks(): void
    {
        $keys = TestKeys::generate();
        $kid = TestKeys::kid();

        $nonV3 = ToolRequestFactory::scopedSigned(self::CALL_ID, self::TOOL_NAME, ['to' => 'synthetic@example.test'], $keys['secret'], $kid, self::CHAT_ID, self::TURN_ID);
        $nonV3 = ToolRequestFactory::create(self::CALL_ID, self::TOOL_NAME, $nonV3->args, $nonV3->signature, chatId: self::CHAT_ID, turnId: self::TURN_ID, version: 2);

        $nullTurn = ToolRequestFactory::create(self::CALL_ID, self::TOOL_NAME, new JsonObject(['to' => 'synthetic@example.test']), $nonV3->signature, chatId: self::CHAT_ID, turnId: null, version: 3);

        foreach ([$nonV3, $nullTurn] as $event) {
            $transport = new FakeJwksTransport;
            $verifier = $this->verifier(TestKeys::jwkDocument($kid, $keys['public']), $transport);

            try {
                $verifier->verifyScoped($event, self::CHAT_ID, self::TURN_ID);
                $this->fail('Non-foreground scoped event was accepted.');
            } catch (ProtocolViolationException) {
            }

            $this->assertSame(0, $transport->fetchCount);
        }
    }

    public function test_invalid_scope_coordinates_are_rejected_before_jwks(): void
    {
        $keys = TestKeys::generate();
        $kid = TestKeys::kid();
        $signature = new ScopedToolSignature(1, $kid, TestKeys::signScoped(self::CHAT_ID, self::TURN_ID, self::CALL_ID, self::TOOL_NAME, ['to' => 'synthetic@example.test'], $keys['secret']));

        $cases = [
            'chat prefix' => [self::CHAT_ID, self::TURN_ID, self::CALL_ID, self::TOOL_NAME, 'chat_01ARZ3NDEKTSV4RRFFQ69G5FAV', self::TURN_ID],
            'turn prefix' => [self::CHAT_ID, 'turn_01ARZ3NDEKTSV4RRFFQ69G5FAV', self::CALL_ID, self::TOOL_NAME, self::CHAT_ID, 'turn_01ARZ3NDEKTSV4RRFFQ69G5FAV'],
            'chat newline' => [self::CHAT_ID, self::TURN_ID, self::CALL_ID, self::TOOL_NAME, "cht_bad\ninjection", self::TURN_ID],
            'chat illegal' => [self::CHAT_ID, self::TURN_ID, self::CALL_ID, self::TOOL_NAME, 'cht_bad space', self::TURN_ID],
            'call prefix' => [self::CHAT_ID, self::TURN_ID, 'call_01', self::TOOL_NAME, self::CHAT_ID, self::TURN_ID],
            'tool newline' => [self::CHAT_ID, self::TURN_ID, self::CALL_ID, "send_email\ninjection", self::CHAT_ID, self::TURN_ID],
            'tool uppercase' => [self::CHAT_ID, self::TURN_ID, self::CALL_ID, 'Send_email', self::CHAT_ID, self::TURN_ID],
            'tool dash' => [self::CHAT_ID, self::TURN_ID, self::CALL_ID, 'send-email', self::CHAT_ID, self::TURN_ID],
            'tool digit lead' => [self::CHAT_ID, self::TURN_ID, self::CALL_ID, '9send_email', self::CHAT_ID, self::TURN_ID],
            'empty expected chat' => [self::CHAT_ID, self::TURN_ID, self::CALL_ID, self::TOOL_NAME, '', self::TURN_ID],
            'empty expected turn' => [self::CHAT_ID, self::TURN_ID, self::CALL_ID, self::TOOL_NAME, self::CHAT_ID, ''],
        ];

        foreach ($cases as $name => [$eventChat, $eventTurn, $eventCall, $eventTool, $expectedChat, $expectedTurn]) {
            $transport = new FakeJwksTransport;
            $verifier = $this->verifier(TestKeys::jwkDocument($kid, $keys['public']), $transport);
            $event = ToolRequestFactory::create(
                $eventCall,
                $eventTool,
                new JsonObject(['to' => 'synthetic@example.test']),
                new ToolSignature('EdDSA', $kid, 'AAAA', scoped: $signature),
                chatId: $eventChat,
                turnId: $eventTurn,
                version: 3,
            );

            try {
                $verifier->verifyScoped($event, $expectedChat, $expectedTurn);
                $this->fail('Invalid coordinate case "'.$name.'" was accepted.');
            } catch (ProtocolViolationException $exception) {
                $this->assertStringNotContainsString('synthetic@example.test', $exception->getMessage());
            }

            $this->assertSame(0, $transport->fetchCount, 'Invalid coordinate case "'.$name.'" reached JWKS.');
        }
    }

    public function test_tampered_and_rebound_scoped_proofs_are_rejected(): void
    {
        $keys = TestKeys::generate();
        $otherKeys = TestKeys::generate();
        $kid = TestKeys::kid();
        $args = ['to' => 'synthetic@example.test'];

        $tampered = ToolRequestFactory::create(
            self::CALL_ID,
            self::TOOL_NAME,
            new JsonObject($args),
            new ToolSignature('EdDSA', $kid, 'AAAA', scoped: new ScopedToolSignature(1, $kid, TestKeys::signScoped(self::CHAT_ID, self::TURN_ID, self::CALL_ID, self::TOOL_NAME, $args, $otherKeys['secret']))),
            chatId: self::CHAT_ID,
            turnId: self::TURN_ID,
            version: 3,
        );

        $canonicalArgs = '{"to":"synthetic@example.test"}';
        $reboundSigs = [
            'chat' => TestKeys::signScopedPayload("envai-teams:client-tool:scope:v1\ncht_01ARZ3NDEKTSV4RRFFQ69G5FBV\n".self::TURN_ID."\n".self::CALL_ID."\n".self::TOOL_NAME."\n".$canonicalArgs, $keys['secret']),
            'turn' => TestKeys::signScopedPayload("envai-teams:client-tool:scope:v1\n".self::CHAT_ID."\ncmpl_01ARZ3NDEKTSV4RRFFQ69G5FBV\n".self::CALL_ID."\n".self::TOOL_NAME."\n".$canonicalArgs, $keys['secret']),
            'call' => TestKeys::signScopedPayload("envai-teams:client-tool:scope:v1\n".self::CHAT_ID."\n".self::TURN_ID."\ntc_01ARZ3NDEKTSV4RRFFQ69G5FBV\n".self::TOOL_NAME."\n".$canonicalArgs, $keys['secret']),
            'tool' => TestKeys::signScopedPayload("envai-teams:client-tool:scope:v1\n".self::CHAT_ID."\n".self::TURN_ID."\n".self::CALL_ID."\nother_tool\n".$canonicalArgs, $keys['secret']),
            'args' => TestKeys::signScopedPayload("envai-teams:client-tool:scope:v1\n".self::CHAT_ID."\n".self::TURN_ID."\n".self::CALL_ID."\n".self::TOOL_NAME."\n{\"to\":\"other@example.test\"}", $keys['secret']),
        ];

        $events = [$tampered];

        foreach ($reboundSigs as $reboundSig) {
            $events[] = ToolRequestFactory::create(
                self::CALL_ID,
                self::TOOL_NAME,
                new JsonObject($args),
                new ToolSignature('EdDSA', $kid, 'AAAA', scoped: new ScopedToolSignature(1, $kid, $reboundSig)),
                chatId: self::CHAT_ID,
                turnId: self::TURN_ID,
                version: 3,
            );
        }

        $rejected = 0;

        foreach ($events as $event) {
            $verifier = $this->verifier(TestKeys::jwkDocument($kid, $keys['public']));

            try {
                $verifier->verifyScoped($event, self::CHAT_ID, self::TURN_ID);
                $this->fail('Tampered or rebound scoped proof was accepted.');
            } catch (ProtocolViolationException) {
                $rejected++;
            }
        }

        $this->assertSame(count($events), $rejected);
    }

    public function test_unknown_scoped_kid_is_rejected_with_neutral_error_and_no_cause(): void
    {
        $keys = TestKeys::generate();
        $verifier = $this->verifier(TestKeys::jwkDocument(TestKeys::kid(), $keys['public']));

        $event = ToolRequestFactory::create(
            self::CALL_ID,
            self::TOOL_NAME,
            new JsonObject(['to' => 'synthetic-secret@example.test']),
            new ToolSignature('EdDSA', 'sig_legacy_unknown', 'AAAA', scoped: new ScopedToolSignature(1, 'sig_scoped_unknown', TestKeys::signScoped(self::CHAT_ID, self::TURN_ID, self::CALL_ID, self::TOOL_NAME, ['to' => 'synthetic-secret@example.test'], $keys['secret']))),
            chatId: self::CHAT_ID,
            turnId: self::TURN_ID,
            version: 3,
        );

        try {
            $verifier->verifyScoped($event, self::CHAT_ID, self::TURN_ID);
            $this->fail('Unknown scoped kid was accepted.');
        } catch (ProtocolViolationException $exception) {
            $message = $exception->getMessage();
            $this->assertNull($exception->getPrevious());
            $this->assertStringNotContainsString('sig_scoped_unknown', $message);
            $this->assertStringNotContainsString('synthetic-secret', $message);
            $this->assertStringNotContainsString($event->signature->scoped?->sig ?? '', $message);
            $this->assertStringNotContainsString(TestKeys::b64url($keys['public']), $message);
        }
    }

    public function test_scoped_key_and_proof_encoding_are_strict(): void
    {
        $keys = TestKeys::generate();
        $kid = TestKeys::kid();
        $validSig = TestKeys::signScoped(self::CHAT_ID, self::TURN_ID, self::CALL_ID, self::TOOL_NAME, ['to' => 'synthetic@example.test'], $keys['secret']);
        $args = ['to' => 'synthetic@example.test'];

        $makeVerifier = function (array $document): ToolRequestVerifier {
            return $this->verifier($document);
        };

        $makeEvent = function (string $sig) use ($kid, $args): AgentToolRequestEvent {
            return ToolRequestFactory::create(
                self::CALL_ID,
                self::TOOL_NAME,
                new JsonObject($args),
                new ToolSignature('EdDSA', $kid, 'AAAA', scoped: new ScopedToolSignature(1, $kid, $sig)),
                chatId: self::CHAT_ID,
                turnId: self::TURN_ID,
                version: 3,
            );
        };

        $rejected = 0;

        // Padded, standard-alphabet, non-canonical trailing bits,
        // remainder-one and wrong-length scoped signatures.
        $nonCanonical = substr($validSig, 0, -1).'B';

        foreach ([$validSig.'==', str_repeat('+', 86), $nonCanonical, 'AAAAA', TestKeys::b64url(random_bytes(10)), '!!!not-base64!!!'] as $badSig) {
            try {
                $makeVerifier(TestKeys::jwkDocument($kid, $keys['public']))->verifyScoped($makeEvent($badSig), self::CHAT_ID, self::TURN_ID);
                $this->fail('Non-canonical scoped signature was accepted: '.$badSig);
            } catch (ProtocolViolationException) {
                $rejected++;
            }
        }

        // Wrong key type.
        $wrongCrv = TestKeys::jwkEntry($kid, $keys['public']);
        $wrongCrv['crv'] = 'P-256';

        try {
            $makeVerifier(['keys' => [$wrongCrv]])->verifyScoped($makeEvent($validSig), self::CHAT_ID, self::TURN_ID);
            $this->fail('Scoped key with wrong curve was accepted.');
        } catch (ProtocolViolationException) {
            $rejected++;
        }

        // Wrong-length and padded public keys.
        foreach ([TestKeys::b64url('too short'), TestKeys::b64url($keys['public']).'='] as $badX) {
            $entry = TestKeys::jwkEntry($kid, $keys['public']);
            $entry['x'] = $badX;

            try {
                $makeVerifier(['keys' => [$entry]])->verifyScoped($makeEvent($validSig), self::CHAT_ID, self::TURN_ID);
                $this->fail('Scoped key with invalid encoding was accepted.');
            } catch (ProtocolViolationException) {
                $rejected++;
            }
        }

        $this->assertSame(9, $rejected);
    }

    public function test_decoder_promotes_well_formed_scoped_to_typed_proof(): void
    {
        $keys = TestKeys::generate();
        $kid = TestKeys::kid();
        $verifier = $this->verifier(TestKeys::jwkDocument($kid, $keys['public']));

        $event = (new AtpEventDecoder)->decode($this->requestWire(
            TestKeys::sign(self::CALL_ID, self::TOOL_NAME, ['to' => 'synthetic@example.test'], $keys['secret']),
            new ScopedToolSignature(1, $kid, TestKeys::signScoped(self::CHAT_ID, self::TURN_ID, self::CALL_ID, self::TOOL_NAME, ['to' => 'synthetic@example.test'], $keys['secret'])),
        ));

        $this->assertInstanceOf(AgentToolRequestEvent::class, $event);
        $this->assertInstanceOf(ScopedToolSignature::class, $event->signature->scoped);
        $this->assertArrayNotHasKey('scoped', $event->signature->extra);

        $verified = $verifier->verifyScoped($event, self::CHAT_ID, self::TURN_ID);

        $this->assertSame(self::CALL_ID, $verified->callId);
    }

    public function test_decoder_keeps_malformed_scoped_in_extra_and_strict_rejects_while_legacy_passes(): void
    {
        $keys = TestKeys::generate();
        $kid = TestKeys::kid();
        $verifier = $this->verifier(TestKeys::jwkDocument($kid, $keys['public']));

        $wire = json_encode([
            'v' => 3,
            'id' => 'evt_scoped_malformed',
            'seq' => 1,
            'ts' => '2026-08-28T14:00:00Z',
            'chat_id' => self::CHAT_ID,
            'turn_id' => self::TURN_ID,
            'agent' => null,
            'type' => 'agent.tool.request',
            'data' => [
                'kind' => 'client',
                'call_id' => self::CALL_ID,
                'tool_name' => self::TOOL_NAME,
                'args' => ['to' => 'synthetic@example.test'],
                'signature' => [
                    'alg' => 'EdDSA',
                    'kid' => $kid,
                    'sig' => TestKeys::sign(self::CALL_ID, self::TOOL_NAME, ['to' => 'synthetic@example.test'], $keys['secret']),
                    'scoped' => ['version' => '1', 'kid' => $kid, 'sig' => TestKeys::signScoped(self::CHAT_ID, self::TURN_ID, self::CALL_ID, self::TOOL_NAME, ['to' => 'synthetic@example.test'], $keys['secret'])],
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $event = (new AtpEventDecoder)->decode($wire);

        $this->assertInstanceOf(AgentToolRequestEvent::class, $event);
        $this->assertNull($event->signature->scoped);
        $this->assertArrayHasKey('scoped', $event->signature->extra);

        // Legacy mode is unchanged: it verifies the legacy proof and
        // ignores the malformed scoped field.
        $this->assertSame(self::CALL_ID, $verifier->verify($event)->callId);
        $this->assertNull($verifier->verify($event)->scopedSignature);

        $this->expectException(ProtocolViolationException::class);
        $verifier->verifyScoped($event, self::CHAT_ID, self::TURN_ID);
    }

    public function test_decoder_keeps_non_object_scoped_in_extra(): void
    {
        $keys = TestKeys::generate();
        $kid = TestKeys::kid();

        $wire = json_encode([
            'v' => 3,
            'id' => 'evt_scoped_non_object',
            'seq' => 1,
            'ts' => '2026-08-28T14:00:00Z',
            'chat_id' => self::CHAT_ID,
            'turn_id' => self::TURN_ID,
            'agent' => null,
            'type' => 'agent.tool.request',
            'data' => [
                'kind' => 'client',
                'call_id' => self::CALL_ID,
                'tool_name' => self::TOOL_NAME,
                'args' => ['to' => 'synthetic@example.test'],
                'signature' => [
                    'alg' => 'EdDSA',
                    'kid' => $kid,
                    'sig' => TestKeys::sign(self::CALL_ID, self::TOOL_NAME, ['to' => 'synthetic@example.test'], $keys['secret']),
                    'scoped' => 'not-a-proof',
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $event = (new AtpEventDecoder)->decode($wire);

        $this->assertInstanceOf(AgentToolRequestEvent::class, $event);
        $this->assertNull($event->signature->scoped);
        $this->assertSame('not-a-proof', $event->signature->extra['scoped']);
    }

    /**
     * @param  array<string, mixed>|null  $scopedOverride
     */
    private function requestWire(string $legacySig, ?ScopedToolSignature $scopedOverride): string
    {
        $signature = ['alg' => 'EdDSA', 'kid' => TestKeys::kid(), 'sig' => $legacySig];

        // The caller-built wire below uses the harness-independent
        // kid/signature pair supplied through the event builder in
        // the test; this helper is only used with matching values.
        $data = [
            'kind' => 'client',
            'call_id' => self::CALL_ID,
            'tool_name' => self::TOOL_NAME,
            'args' => ['to' => 'synthetic@example.test'],
            'signature' => $signature,
        ];

        // Rebuild with the correct kid from the scoped proof when present.
        if ($scopedOverride !== null) {
            $data['signature']['kid'] = $scopedOverride->kid;
            $data['signature']['scoped'] = ['version' => $scopedOverride->version, 'kid' => $scopedOverride->kid, 'sig' => $scopedOverride->sig];
        }

        return json_encode([
            'v' => 3,
            'id' => 'evt_scoped_wire',
            'seq' => 1,
            'ts' => '2026-08-28T14:00:00Z',
            'chat_id' => self::CHAT_ID,
            'turn_id' => self::TURN_ID,
            'agent' => null,
            'type' => 'agent.tool.request',
            'data' => $data,
        ], JSON_THROW_ON_ERROR);
    }
}
