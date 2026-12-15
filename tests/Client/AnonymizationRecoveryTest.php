<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Tests\Client;

use Digitalygo\Envai\Client\EnvaiClient;
use Digitalygo\Envai\Client\WorkspaceChats;
use Digitalygo\Envai\Configuration\EnvaiConfig;
use Digitalygo\Envai\Configuration\SensitiveString;
use Digitalygo\Envai\Exceptions\ApiException;
use Digitalygo\Envai\Exceptions\ContractCompatibilityException;
use Digitalygo\Envai\Exceptions\NotFoundException;
use Digitalygo\Envai\Exceptions\OperationCancelledException;
use Digitalygo\Envai\Exceptions\ProtocolVersionException;
use Digitalygo\Envai\Exceptions\ProtocolViolationException;
use Digitalygo\Envai\Exceptions\RateLimitException;
use Digitalygo\Envai\Exceptions\ServerException;
use Digitalygo\Envai\Exceptions\TransportException;
use Digitalygo\Envai\Exceptions\UnsupportedCapabilityException;
use Digitalygo\Envai\Exceptions\ValidationException;
use Digitalygo\Envai\Http\Client\ContractTransport;
use Digitalygo\Envai\Http\Client\UriResolver;
use Digitalygo\Envai\Http\HttpRequest;
use Digitalygo\Envai\Http\HttpResponse;
use Digitalygo\Envai\Models\Chat\ChatDictionaryResponse;
use Digitalygo\Envai\Models\Chat\ChatMessageRequest;
use Digitalygo\Envai\Models\Chat\TurnDictionaryResponse;
use Digitalygo\Envai\Models\Json\JsonObject;
use Digitalygo\Envai\Tests\Http\Client\RecordingLogger;
use Digitalygo\Envai\Tests\Streaming\Atp\FakeEventStreamConnection;
use Digitalygo\Envai\Tests\Streaming\Fixtures;
use Digitalygo\Envai\Tests\Wiki\ContractTestTransport;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class AnonymizationRecoveryTest extends TestCase
{
    private const WORKSPACE = 'wsp_01j5abcdefghjkmnpqrstvwxyz';

    private const CHAT = 'cht_01j5abcdefghjkmnpqrstvwxyz';

    private const TURN = 'cmpl_01j5abcdefghjkmnpqrstvwxyz';

    private const SENTINEL = 'FIXTURE_SENTINEL_7C9E';

    private function capabilities(array $features = ['pii_anonymization' => true]): HttpResponse
    {
        return new HttpResponse(200, ['X-Envai-Contract-Version' => '3'], json_encode(['protocol_version' => 3, 'contract_version' => 3, 'supported_contract_versions' => [2, 3], 'legacy_v2_mode' => 'historical_reads_replay_only', 'features' => $features, 'families' => [], 'event_types' => [], 'tool_kinds' => []]));
    }

    private function client(FakeTransport $transport, array $features = ['pii_anonymization' => true], int $contractVersion = 3): EnvaiClient
    {
        // ContractTransport preflight for mutations is not used for GETs, but
        // ChatsService::recoverDictionary calls requireCapability() first.
        $transport->queueResponse($this->capabilities($features));

        return new EnvaiClient(new EnvaiConfig(baseUrl: 'https://envai.example', apiKey: new SensitiveString('synthetic'), contractVersion: $contractVersion), $transport);
    }

    private function prefixedClient(FakeTransport $transport): EnvaiClient
    {
        $transport->queueResponse($this->capabilities());

        return new EnvaiClient(new EnvaiConfig(baseUrl: 'https://envai.example/proxy', apiKey: new SensitiveString('synthetic')), $transport);
    }

    private function queueDictionary(FakeTransport $transport, array $payload): void
    {
        $transport->queueResponse(new HttpResponse(200, [], json_encode($payload)));
    }

    /**
     * The simple turn reified with the contract-valid self::TURN id: the
     * shared Fixtures::TURN_ID (`stuvwxyz`) is not a valid ATP v3 ULID
     * (it contains `u` and is 27 chars), so a protected send must use a
     * valid id while the legacy false path keeps the fixture id.
     *
     * @return list<array<string, mixed>>
     */
    private static function validTurnEnvelopes(): array
    {
        return array_map(static function (array $envelope): array {
            if (array_key_exists('turn_id', $envelope) && $envelope['turn_id'] !== null) {
                $envelope['turn_id'] = self::TURN;
            }
            if (is_array($envelope['data'] ?? null) && array_key_exists('turn_id', $envelope['data'])) {
                $envelope['data']['turn_id'] = self::TURN;
            }

            return $envelope;
        }, Fixtures::simpleTurn());
    }

    /** Canonical gateway Error envelope for a specified auth-scoped 404. */
    private function gatewayNotFound(): HttpResponse
    {
        return new HttpResponse(404, ['X-Envai-Contract-Version' => '3', 'content-type' => ['application/json']], json_encode(['error' => ['type' => 'not_found', 'message' => 'The requested chat was not found.', 'details' => null]]));
    }

    private function transportCapabilities(array $features, bool $nativeTasks = false): HttpResponse
    {
        $headers = ['X-Envai-Contract-Version' => '3'];
        if ($nativeTasks) {
            $headers['X-Envai-Extensions'] = 'native-tasks-v1';
        }

        return new HttpResponse(200, $headers, json_encode(['protocol_version' => 3, 'contract_version' => 3, 'supported_contract_versions' => [2, 3], 'legacy_v2_mode' => 'historical_reads_replay_only', 'features' => $features, 'families' => [], 'event_types' => [], 'tool_kinds' => []]));
    }

    public function test_seed_dictionary_is_sent_on_direct_and_streaming_entry_points(): void
    {
        foreach (['sendMessage', 'sendAndStream', 'sendAndWait'] as $method) {
            $transport = new FakeTransport;
            $transport->connection = FakeEventStreamConnection::fromEnvelopes([Fixtures::ping(), ...self::validTurnEnvelopes()]);
            $transport->queueResponse($this->capabilities());
            $transport->queueResponse(new HttpResponse(202, [], json_encode(['status' => 'accepted', 'turn_id' => self::TURN, 'anonymize' => true], JSON_THROW_ON_ERROR)));
            $client = new EnvaiClient(new EnvaiConfig(baseUrl: 'https://envai.example', apiKey: new SensitiveString('synthetic'), strictValidation: true), $transport);
            $result = $client->chat(self::WORKSPACE, self::CHAT)->$method('test message', anonymize: true, dictionary: ['[CITY_1]' => 'Fictional City']);
            if ($result instanceof \Generator) {
                iterator_to_array($result);
            }
            $requests = array_values(array_filter($transport->requests, static fn ($request): bool => $request->method === 'POST'));
            self::assertCount(1, $requests, $method);
            self::assertSame(['message' => 'test message', 'anonymize' => true, 'dictionary' => ['[CITY_1]' => 'Fictional City']], json_decode($requests[0]->body, true, 512, JSON_THROW_ON_ERROR));
        }
    }

    public function test_seed_dictionary_requires_opt_in_and_is_validated_before_the_stream_opens(): void
    {
        foreach ([[false, ['[CITY_1]' => 'Fictional City']], [null, ['[CITY_1]' => 'Fictional City']], [true, ['invalid' => 'Fictional City']]] as [$anonymize, $dictionary]) {
            $transport = new FakeTransport;
            $client = new EnvaiClient(new EnvaiConfig(baseUrl: 'https://envai.example', apiKey: new SensitiveString('synthetic')), $transport);
            try {
                iterator_to_array($client->chat(self::WORKSPACE, self::CHAT)->sendAndStream('test message', anonymize: $anonymize, dictionary: $dictionary));
                self::fail('Invalid dictionary accepted.');
            } catch (\InvalidArgumentException $exception) {
                self::assertStringNotContainsString('Fictional City', $exception->getMessage());
            }
            self::assertSame([], $transport->requests);
            self::assertSame([], $transport->streamRequests);
        }
        self::assertSame('{"message":"test message","dictionary":{}}', json_encode(new JsonObject((new ChatMessageRequest('test message', dictionary: []))->toArray()), JSON_THROW_ON_ERROR));
    }

    public function test_seed_dictionary_without_opt_in_never_reaches_the_wire(): void
    {
        // The argument combination is refused locally: no message, no
        // capability preflight and no dictionary value is transmitted.
        $transport = new FakeTransport;
        $client = new EnvaiClient(new EnvaiConfig(baseUrl: 'https://envai.example', apiKey: new SensitiveString('synthetic')), $transport);

        try {
            $client->chats()->sendMessage(self::CHAT, new ChatMessageRequest('test message', dictionary: ['[CITY_1]' => 'Fictional City']));
            self::fail('The unprotected dictionary send was not refused.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('a dictionary requires anonymize=true', strtolower($exception->getMessage()));
            self::assertStringNotContainsString('Fictional City', $exception->getMessage());
        }
        self::assertSame([], $transport->requests);
        self::assertSame([], $transport->streamRequests);
    }

    public function test_seed_dictionary_is_not_echoed_by_transport_or_api_failures(): void
    {
        $logger = new RecordingLogger;
        foreach ([false, true] as $isTransportFailure) {
            $transport = new FakeTransport;
            $transport->queueResponse($this->capabilities());
            if ($isTransportFailure) {
                $transport->queueException(new TransportException(self::SENTINEL));
            } else {
                $transport->queueResponse(new HttpResponse(422, [], json_encode(['error' => ['type' => 'validation_error', 'message' => self::SENTINEL]], JSON_THROW_ON_ERROR)));
            }
            $client = new EnvaiClient(new EnvaiConfig(baseUrl: 'https://envai.example', apiKey: new SensitiveString('synthetic')), $transport, logger: $logger);
            try {
                $client->chat(self::WORKSPACE, self::CHAT)->sendMessage('test message', anonymize: true, dictionary: ['[CITY_1]' => self::SENTINEL]);
                self::fail('Failed protected send unexpectedly succeeded.');
            } catch (ValidationException|TransportException $exception) {
                self::assertStringNotContainsString(self::SENTINEL, $exception->getMessage());
                self::assertNull($exception->getPrevious());
            }
            self::assertCount(1, array_filter($transport->requests, static fn ($request): bool => $request->method === 'POST'));
        }
        foreach ($logger->records as $record) {
            self::assertStringNotContainsString(self::SENTINEL, (string) $record['message']);
        }
    }

    public function test_recover_chat_dictionary_snapshot(): void
    {
        $transport = new FakeTransport;
        $client = $this->client($transport);
        $this->queueDictionary($transport, ['chat_id' => self::CHAT, 'dictionary' => ['[EMAIL_1]' => 'alice@example.test'], 'dictionary_revision' => 2]);

        $result = $client->chats()->recoverDictionary(self::CHAT);

        self::assertInstanceOf(ChatDictionaryResponse::class, $result);
        self::assertSame(self::CHAT, $result->chatId);
        self::assertSame(['[EMAIL_1]' => 'alice@example.test'], $result->dictionary);
        self::assertSame(2, $result->dictionaryRevision);
        $request = end($transport->requests);
        self::assertSame('GET', $request->method);
        self::assertStringEndsWith('/atp/v3/chats/'.self::CHAT.'/dictionary', parse_url($request->uri, PHP_URL_PATH));
        self::assertSame('', (string) parse_url($request->uri, PHP_URL_QUERY));
    }

    public function test_private_dictionary_404_is_classified_from_the_status_alone(): void
    {
        // Two different 404 envelopes must surface as the same sanitized
        // failure: no returned field may decide the classification and no
        // raw code, message or details may reach the caller.
        $bodies = [
            ['error' => ['type' => 'not_found', 'message' => 'dictionary not found']],
            ['error' => ['type' => 'validation_error', 'message' => 'scope is not visible', 'code' => 'dictionary_scope_denied', 'details' => ['chat_id' => self::CHAT, 'note' => self::SENTINEL]]],
        ];
        $surfaced = [];
        foreach ($bodies as $body) {
            $transport = new FakeTransport;
            $client = $this->client($transport);
            $transport->queueResponse(new HttpResponse(404, ['content-type' => ['application/json']], json_encode($body)));

            try {
                $client->chats()->recoverDictionary(self::CHAT);
                self::fail('A private dictionary 404 was accepted.');
            } catch (ApiException $exception) {
                $surfaced[] = [
                    $exception::class,
                    $exception->httpStatus,
                    $exception->apiError?->type,
                    $exception->apiError?->code,
                    $exception->apiError?->message,
                    $exception->apiError?->details,
                    $exception->apiError?->extra,
                    $exception->getMessage(),
                    (string) json_encode($exception->context()),
                    $exception->getPrevious(),
                ];
            }
        }

        self::assertSame($surfaced[0], $surfaced[1], 'The classification depends on a returned field.');
        self::assertSame(NotFoundException::class, $surfaced[0][0]);
        self::assertSame(404, $surfaced[0][1]);
        self::assertSame('not_found', $surfaced[0][2]);
        self::assertNull($surfaced[0][3], 'A raw error code was surfaced.');
        self::assertNull($surfaced[0][5], 'Raw error details were surfaced.');
        self::assertNull($surfaced[0][6], 'Raw envelope fields were surfaced.');
        self::assertNull($surfaced[0][9], 'The untrusted failure was chained.');
        self::assertStringNotContainsString(self::SENTINEL, (string) json_encode($surfaced[0]));
    }

    public function test_recover_turn_dictionary_delta(): void
    {
        $transport = new FakeTransport;
        $client = $this->client($transport);
        $this->queueDictionary($transport, ['chat_id' => self::CHAT, 'turn_id' => self::TURN, 'dictionary_delta' => ['[EMAIL_1]' => 'alice@example.test'], 'dictionary_revision' => 2]);

        $result = $client->chats()->recoverDictionary(self::CHAT, self::TURN);

        self::assertInstanceOf(TurnDictionaryResponse::class, $result);
        self::assertSame(self::TURN, $result->turnId);
        self::assertSame(['[EMAIL_1]' => 'alice@example.test'], $result->dictionaryDelta);
        $request = end($transport->requests);
        self::assertSame('turn_id='.self::TURN, parse_url($request->uri, PHP_URL_QUERY));
    }

    public function test_recover_rejects_foreign_chat_and_turn(): void
    {
        $transport = new FakeTransport;
        $client = $this->client($transport);
        $this->queueDictionary($transport, ['chat_id' => 'cht_01j5abcdefghjkmnpqrstuvwxyA', 'dictionary' => new \stdClass, 'dictionary_revision' => 1]);
        try {
            $client->chats()->recoverDictionary(self::CHAT);
            self::fail('Foreign chat was accepted.');
        } catch (ContractCompatibilityException $e) {
            self::assertStringNotContainsString('alice@example.test', $e->getMessage());
        }

        $transport = new FakeTransport;
        $client = $this->client($transport);
        $this->queueDictionary($transport, ['chat_id' => self::CHAT, 'turn_id' => 'cmpl_01j5abcdefghjkmnpqrstuvwxyA', 'dictionary_delta' => new \stdClass, 'dictionary_revision' => 1]);
        try {
            $client->chats()->recoverDictionary(self::CHAT, self::TURN);
            self::fail('Foreign turn was accepted.');
        } catch (ContractCompatibilityException) {
            self::assertTrue(true);
        }
    }

    public function test_recover_rejects_malformed_and_mixed_shapes_without_leaking_values(): void
    {
        $cases = [
            'missing dictionary' => [[], ['chat_id' => self::CHAT, 'dictionary_revision' => 1]],
            'revision zero' => [[], ['chat_id' => self::CHAT, 'dictionary' => new \stdClass, 'dictionary_revision' => 0]],
            'bad dictionary key' => [[], ['chat_id' => self::CHAT, 'dictionary' => ['bad' => 'alice@example.test'], 'dictionary_revision' => 1]],
            'chat response with turn' => [[], ['chat_id' => self::CHAT, 'turn_id' => self::TURN, 'dictionary' => new \stdClass, 'dictionary_revision' => 1]],
            'turn response with dictionary' => [[self::TURN], ['chat_id' => self::CHAT, 'turn_id' => self::TURN, 'dictionary' => new \stdClass, 'dictionary_delta' => new \stdClass, 'dictionary_revision' => 1]],
            'turn missing delta' => [[self::TURN], ['chat_id' => self::CHAT, 'turn_id' => self::TURN, 'dictionary_revision' => 1]],
        ];
        foreach ($cases as $name => [$args, $payload]) {
            $transport = new FakeTransport;
            $client = $this->client($transport);
            $this->queueDictionary($transport, $payload);
            try {
                $client->chats()->recoverDictionary(self::CHAT, ...$args);
                self::fail('Malformed recovery accepted: '.$name);
            } catch (ContractCompatibilityException $e) {
                self::assertStringNotContainsString('alice@example.test', $e->getMessage(), $name);
            }
        }
    }

    public function test_recover_requires_pii_capability_and_v3(): void
    {
        $transport = new FakeTransport;
        $client = $this->client($transport, []);
        try {
            $client->chats()->recoverDictionary(self::CHAT);
            self::fail('Missing capability was accepted.');
        } catch (UnsupportedCapabilityException) {
            self::assertTrue(true);
        }

        $transport = new FakeTransport;
        $client = $this->client($transport, ['pii_anonymization' => true], contractVersion: 2);
        // A v2 client cannot negotiate the v3 dictionary route: the
        // contract transport / requireCapability gate rejects it before
        // any dictionary request is issued.
        try {
            $client->chats()->recoverDictionary(self::CHAT);
            self::fail('Legacy contract was accepted.');
        } catch (UnsupportedCapabilityException|ContractCompatibilityException) {
            self::assertTrue(true);
        }
    }

    public function test_recover_dictionary_404_with_capability_is_not_found_without_fallback(): void
    {
        foreach ([null, self::TURN] as $turnId) {
            $transport = new FakeTransport;
            $client = $this->client($transport);
            $transport->queueResponse($this->gatewayNotFound());

            try {
                $client->chats()->recoverDictionary(self::CHAT, $turnId);
                self::fail('Specified dictionary 404 was accepted.');
            } catch (NotFoundException $e) {
                self::assertSame(404, $e->httpStatus);
                self::assertSame('not_found', $e->apiError->type);
                self::assertSame('Dictionary not found.', $e->getMessage());
                self::assertStringNotContainsString('alice@example.test', $e->getMessage());
                self::assertStringNotContainsString('alice@example.test', (string) json_encode($e->context()));
            }

            // Exactly the capabilities lookup and the single dictionary
            // GET: no retry, no legacy downgrade, no fallback request.
            self::assertCount(2, $transport->requests);
            self::assertSame('GET', $transport->requests[0]->method);
            self::assertStringEndsWith('/atp/v3/capabilities', $transport->requests[0]->uri);
            self::assertSame('GET', $transport->requests[1]->method);
            self::assertStringContainsString('/atp/v3/chats/'.self::CHAT.'/dictionary', $transport->requests[1]->uri);
            self::assertSame($turnId === null ? '' : 'turn_id='.self::TURN, (string) parse_url($transport->requests[1]->uri, PHP_URL_QUERY));
            foreach ($transport->requests as $request) {
                self::assertStringNotContainsString('/api/v1/chats/', $request->uri);
            }
            self::assertSame(0, $transport->queueCount());
        }
    }

    public function test_transport_dictionary_404_with_capability_is_returned_not_rewritten(): void
    {
        $transport = new ContractTestTransport;
        $transport->responses = [$this->transportCapabilities(['pii_anonymization' => true]), $this->gatewayNotFound()];
        $guard = new ContractTransport($transport, new UriResolver('https://envai.example'));

        $response = $guard->send(HttpRequest::get('https://envai.example/api/v1/atp/v3/chats/'.self::CHAT.'/dictionary?turn_id='.self::TURN));

        self::assertSame(404, $response->status);
        self::assertCount(2, $transport->requests);
        self::assertStringEndsWith('/atp/v3/capabilities', $transport->requests[0]->uri);
        self::assertSame('https://envai.example/api/v1/atp/v3/chats/'.self::CHAT.'/dictionary?turn_id='.self::TURN, $transport->requests[1]->uri);
        self::assertSame([], $transport->responses, 'No fallback request was attempted.');
    }

    public function test_transport_dictionary_without_capability_is_unsupported_before_request(): void
    {
        $transport = new ContractTestTransport;
        $transport->responses = [$this->transportCapabilities([])];
        $guard = new ContractTransport($transport, new UriResolver('https://envai.example'));

        try {
            $guard->send(HttpRequest::get('https://envai.example/api/v1/atp/v3/chats/'.self::CHAT.'/dictionary'));
            self::fail('Missing pii_anonymization capability was accepted.');
        } catch (UnsupportedCapabilityException) {
            self::assertCount(1, $transport->requests);
            self::assertStringEndsWith('/atp/v3/capabilities', $transport->requests[0]->uri);
        }
    }

    public function test_transport_dictionary_v2_is_rejected_without_downgrade(): void
    {
        $transport = new ContractTestTransport;
        $guard = new ContractTransport($transport, new UriResolver('https://envai.example'), 2);

        try {
            $guard->send(HttpRequest::get('https://envai.example/api/v1/atp/v3/chats/'.self::CHAT.'/dictionary'));
            self::fail('Contract 2 dictionary request was accepted.');
        } catch (ContractCompatibilityException) {
            self::assertSame([], $transport->requests);
        }
    }

    public function test_transport_dictionary_wrong_contract_404_is_contract_rejection(): void
    {
        $transport = new ContractTestTransport;
        $transport->responses = [
            $this->transportCapabilities(['pii_anonymization' => true]),
            new HttpResponse(404, ['X-Envai-Contract-Version' => '3'], json_encode(['error' => ['type' => 'not_found', 'code' => 'contract_upgrade_required', 'message' => 'Upgrade required.']])),
        ];
        $guard = new ContractTransport($transport, new UriResolver('https://envai.example'));

        try {
            $guard->send(HttpRequest::get('https://envai.example/api/v1/atp/v3/chats/'.self::CHAT.'/dictionary'));
            self::fail('Wrong-contract dictionary 404 was accepted.');
        } catch (ContractCompatibilityException) {
            self::assertCount(2, $transport->requests);
            self::assertSame([], $transport->responses, 'No fallback request was attempted.');
        }
    }

    public function test_transport_unknown_atp_route_404_still_is_contract_rejection(): void
    {
        $transport = new ContractTestTransport;
        $transport->responses = [$this->gatewayNotFound()];
        $guard = new ContractTransport($transport, new UriResolver('https://envai.example'));

        try {
            $guard->send(HttpRequest::get('https://envai.example/api/v1/atp/v3/chats/'.self::CHAT.'/unknown-route'));
            self::fail('Unknown contract 3 route 404 was accepted.');
        } catch (ContractCompatibilityException) {
            self::assertCount(1, $transport->requests);
        }
    }

    public function test_transport_dictionary_404_does_not_require_detached_background(): void
    {
        $transport = new ContractTestTransport;
        $transport->responses = [$this->transportCapabilities(['pii_anonymization' => true], nativeTasks: true), $this->gatewayNotFound()];
        $guard = new ContractTransport($transport, new UriResolver('https://envai.example'), 3, 67_108_864, true);

        $response = $guard->send(HttpRequest::get('https://envai.example/api/v1/atp/v3/chats/'.self::CHAT.'/dictionary'));

        self::assertSame(404, $response->status);
        self::assertCount(2, $transport->requests);
    }

    public function test_recover_rejects_empty_ids_before_network(): void
    {
        $transport = new FakeTransport;
        $client = $this->client($transport);

        foreach ([['', null], [self::CHAT, '']] as [$chatId, $turnId]) {
            try {
                $client->chats()->recoverDictionary($chatId, $turnId);
                self::fail('Empty id was accepted.');
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
        // Only the capabilities response queued for client setup was consumed
        // by construction laziness; no dictionary request was made.
        self::assertSame([], $transport->requests);
    }

    public function test_public_authorized_recovery_remains_available(): void
    {
        // The workspace-scoped wrapper was removed: it forwarded only
        // chat and turn to the chat-scoped dictionary route, so a chat
        // from another authorized workspace could return its originals
        // through a facade that implies workspace scope. Typed
        // retrieval remains on the public, capability-checked service
        // and on the single-chat runtime bound to that chat.
        self::assertFalse(method_exists(WorkspaceChats::class, 'recoverDictionary'));

        $transport = new FakeTransport;
        $client = $this->client($transport);
        $this->queueDictionary($transport, ['chat_id' => self::CHAT, 'dictionary' => new \stdClass, 'dictionary_revision' => 1]);

        $result = $client->chats()->recoverDictionary(self::CHAT);
        self::assertInstanceOf(ChatDictionaryResponse::class, $result);
        self::assertSame([], $result->dictionary);

        // Fresh client for ChatRuntime scope (capabilities consumed again).
        $transport = new FakeTransport;
        $client = $this->client($transport);
        $this->queueDictionary($transport, ['chat_id' => self::CHAT, 'turn_id' => self::TURN, 'dictionary_delta' => new \stdClass, 'dictionary_revision' => 1]);

        $result = $client->chat(self::WORKSPACE, self::CHAT)->recoverDictionary(self::TURN);
        self::assertInstanceOf(TurnDictionaryResponse::class, $result);
    }

    public function test_send_message_wire_emits_anonymize_only_for_an_explicit_choice(): void
    {
        foreach ([[null, false], [false, false], [true, true]] as [$given, $expected]) {
            $transport = new FakeTransport;
            $transport->queueResponse($this->capabilities());
            $transport->queueResponse(new HttpResponse(202, [], json_encode(array_merge(['status' => 'accepted', 'turn_id' => self::TURN], $expected ? ['anonymize' => true] : []))));
            $client = new EnvaiClient(new EnvaiConfig(baseUrl: 'https://envai.example', apiKey: new SensitiveString('synthetic')), $transport);

            $request = $given === null ? new ChatMessageRequest('hi') : new ChatMessageRequest('hi', anonymize: $given);
            $accepted = $client->chats()->sendMessage(self::CHAT, $request);

            self::assertSame($expected ? true : null, $accepted->anonymize);
            $body = json_decode((string) end($transport->requests)->body, true, 512, JSON_THROW_ON_ERROR);
            if ($given === null) {
                self::assertArrayNotHasKey('anonymize', $body);
            } else {
                self::assertSame($expected, $body['anonymize']);
                self::assertArrayHasKey('anonymize', $body);
            }
        }
    }

    public function test_send_message_rejects_malformed_ack_anonymize(): void
    {
        foreach ([false, 'true', null, 1] as $value) {
            $transport = new FakeTransport;
            $transport->queueResponse($this->capabilities());
            $transport->queueResponse(new HttpResponse(202, [], json_encode(['status' => 'accepted', 'turn_id' => self::TURN, 'anonymize' => $value])));
            $client = new EnvaiClient(new EnvaiConfig(baseUrl: 'https://envai.example', apiKey: new SensitiveString('synthetic')), $transport);
            try {
                $client->chats()->sendMessage(self::CHAT, new ChatMessageRequest('hi', anonymize: true));
                self::fail('Malformed ACK anonymize was accepted.');
            } catch (ProtocolViolationException $e) {
                // The wire contract rejects a non-literal-true ACK with
                // its fixed diagnostic before typed hydration.
                self::assertSame('Anonymized message acceptance did not confirm anonymize=true.', $e->getMessage());
            }
        }
    }

    public function test_send_message_opt_in_path_prefixed_requires_literal_true_ack(): void
    {
        $secret = 'alice@example.test';
        $acks = [
            'missing' => ['status' => 'accepted', 'turn_id' => self::TURN],
            'false' => ['status' => 'accepted', 'turn_id' => self::TURN, 'anonymize' => false],
            'string' => ['status' => 'accepted', 'turn_id' => self::TURN, 'anonymize' => 'true'],
            'secret-bearing missing' => ['status' => 'accepted', 'turn_id' => self::TURN, 'note' => $secret],
        ];
        foreach ($acks as $name => $ack) {
            $transport = new FakeTransport;
            $client = $this->prefixedClient($transport);
            $transport->queueResponse(new HttpResponse(202, [], json_encode($ack)));
            try {
                $client->chats()->sendMessage(self::CHAT, new ChatMessageRequest('hi', anonymize: true));
                self::fail('Unconfirmed path-prefixed anonymized send was accepted: '.$name);
            } catch (ContractCompatibilityException $e) {
                self::assertSame('Anonymized message acceptance did not confirm anonymize=true.', $e->getMessage(), $name);
                self::assertStringNotContainsString($secret, $e->getMessage(), $name);
                self::assertStringNotContainsString($secret, (string) json_encode($e->context()), $name);
                self::assertNull($e->getPrevious(), $name);
            }
            self::assertCount(2, $transport->requests, $name);
            self::assertStringContainsString('/proxy/api/v1/atp/v3/chats/'.self::CHAT.'/messages', $transport->requests[1]->uri, $name);
        }

        $transport = new FakeTransport;
        $client = $this->prefixedClient($transport);
        $transport->queueResponse(new HttpResponse(202, [], json_encode(['status' => 'accepted', 'turn_id' => self::TURN, 'anonymize' => true])));
        $accepted = $client->chats()->sendMessage(self::CHAT, new ChatMessageRequest('hi', anonymize: true));
        self::assertTrue($accepted->anonymize);
        self::assertStringContainsString('/proxy/api/v1/atp/v3/chats/'.self::CHAT.'/messages', $transport->requests[1]->uri);
    }

    public function test_send_message_opt_in_refuses_unexpected_success_and_redirect_before_decoding(): void
    {
        $secret = 'alice@example.test';
        foreach ([200, 201, 301, 302] as $status) {
            $transport = new FakeTransport;
            $client = $this->client($transport);
            $headers = $status >= 300 ? ['Location' => 'https://envai.example/elsewhere'] : [];
            $transport->queueResponse(new HttpResponse($status, $headers, json_encode(['status' => 'accepted', 'turn_id' => self::TURN, 'anonymize' => true, 'note' => $secret])));
            try {
                $client->chats()->sendMessage(self::CHAT, new ChatMessageRequest('hi', anonymize: true));
                self::fail('Non-202 opted-in send was accepted: '.$status);
            } catch (ApiException $e) {
                self::assertSame($status, $e->httpStatus, (string) $status);
                self::assertSame('Envai API responded with HTTP '.$status.'.', $e->getMessage(), (string) $status);
                self::assertSame('invalid_request', $e->apiError->type, (string) $status);
                self::assertStringNotContainsString($secret, $e->getMessage(), (string) $status);
                self::assertStringNotContainsString($secret, (string) json_encode($e->context()), (string) $status);
                self::assertNull($e->getPrevious(), (string) $status);
            }
            self::assertCount(2, $transport->requests, (string) $status);
            self::assertSame('POST', $transport->requests[1]->method, (string) $status);
        }
    }

    public function test_send_message_legacy_false_path_prefixed_unchanged(): void
    {
        foreach ([null, false] as $given) {
            $transport = new FakeTransport;
            $client = $this->prefixedClient($transport);
            $transport->queueResponse(new HttpResponse(202, [], json_encode(['status' => 'accepted', 'turn_id' => self::TURN])));
            $request = $given === null ? new ChatMessageRequest('hi') : new ChatMessageRequest('hi', anonymize: false);
            $accepted = $client->chats()->sendMessage(self::CHAT, $request);
            self::assertNull($accepted->anonymize);
            self::assertStringContainsString('/proxy/api/v1/atp/v3/chats/'.self::CHAT.'/messages', $transport->requests[1]->uri);
            $body = json_decode((string) end($transport->requests)->body, true, 512, JSON_THROW_ON_ERROR);
            if ($given === null) {
                self::assertArrayNotHasKey('anonymize', $body);
            } else {
                self::assertSame(false, $body['anonymize']);
            }
        }
    }

    public function test_chat_runtime_stream_and_wait_propagate_anonymize(): void
    {
        foreach (['sendAndStream', 'sendAndWait'] as $method) {
            $transport = new FakeTransport;
            $transport->connection = FakeEventStreamConnection::fromEnvelopes([Fixtures::ping(), ...self::validTurnEnvelopes()]);
            $transport->queueResponse($this->capabilities());
            $transport->queueResponse(new HttpResponse(202, [], json_encode(['status' => 'accepted', 'turn_id' => self::TURN, 'anonymize' => true])));
            $client = new EnvaiClient(new EnvaiConfig(baseUrl: 'https://envai.example', apiKey: new SensitiveString('synthetic')), $transport);

            $result = $client->chat(self::WORKSPACE, self::CHAT)->$method('hi', anonymize: true);
            if ($result instanceof \Generator) {
                iterator_to_array($result);
            }
            $body = json_decode((string) end($transport->requests)->body, true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(true, $body['anonymize'], $method);
        }
    }

    public function test_chat_runtime_send_message_propagates_anonymize(): void
    {
        $transport = new FakeTransport;
        // sendMessage is a mutation: ContractTransport preflight consumes one
        // capabilities response, then the POST consumes the acceptance.
        $transport->queueResponse($this->capabilities());
        $transport->queueResponse(new HttpResponse(202, [], json_encode(['status' => 'accepted', 'turn_id' => self::TURN, 'anonymize' => true])));
        $client = new EnvaiClient(new EnvaiConfig(baseUrl: 'https://envai.example', apiKey: new SensitiveString('synthetic')), $transport);

        $accepted = $client->chat(self::WORKSPACE, self::CHAT)->sendMessage('hi', anonymize: true);

        self::assertTrue($accepted->anonymize);
        $request = end($transport->requests);
        $body = json_decode((string) $request->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(true, $body['anonymize']);
    }

    public function test_send_message_anonymize_true_requires_positive_capability(): void
    {
        foreach ([[], ['pii_anonymization' => false]] as $features) {
            $transport = new FakeTransport;
            $client = $this->client($transport, $features);

            try {
                $client->chats()->sendMessage(self::CHAT, new ChatMessageRequest('hi', anonymize: true));
                self::fail('Opted-in send without positive capability was accepted.');
            } catch (UnsupportedCapabilityException) {
                // Only the capabilities lookup may have been issued.
            }
            self::assertCount(1, $transport->requests);
            self::assertStringEndsWith('/atp/v3/capabilities', $transport->requests[0]->uri);
        }
    }

    public function test_send_message_anonymize_true_accepts_list_capability(): void
    {
        $transport = new FakeTransport;
        $client = $this->client($transport, ['pii_anonymization']);
        $transport->queueResponse(new HttpResponse(202, [], json_encode(['status' => 'accepted', 'turn_id' => self::TURN, 'anonymize' => true])));

        $accepted = $client->chats()->sendMessage(self::CHAT, new ChatMessageRequest('hi', anonymize: true));

        self::assertTrue($accepted->anonymize);
        self::assertCount(2, $transport->requests);
    }

    public function test_send_message_anonymize_false_unchanged_without_capability(): void
    {
        foreach ([null, false] as $given) {
            $transport = new FakeTransport;
            $client = $this->client($transport, []);
            $transport->queueResponse(new HttpResponse(202, [], json_encode(['status' => 'accepted', 'turn_id' => self::TURN])));

            $request = $given === null ? new ChatMessageRequest('hi') : new ChatMessageRequest('hi', anonymize: false);
            $accepted = $client->chats()->sendMessage(self::CHAT, $request);

            self::assertNull($accepted->anonymize);
            self::assertCount(2, $transport->requests);
            $body = json_decode((string) end($transport->requests)->body, true, 512, JSON_THROW_ON_ERROR);
            if ($given === null) {
                self::assertArrayNotHasKey('anonymize', $body);
            } else {
                self::assertSame(false, $body['anonymize']);
            }
        }
    }

    public function test_send_message_anonymize_true_v2_no_downgrade(): void
    {
        $transport = new FakeTransport;
        $client = $this->client($transport, ['pii_anonymization' => true], contractVersion: 2);

        try {
            $client->chats()->sendMessage(self::CHAT, new ChatMessageRequest('hi', anonymize: true));
            self::fail('Contract 2 anonymized send was accepted.');
        } catch (UnsupportedCapabilityException|ContractCompatibilityException) {
            // No POST may have been downgraded to anonymize false.
        }
        foreach ($transport->requests as $request) {
            self::assertSame('GET', $request->method);
            self::assertStringNotContainsString('/messages', $request->uri);
        }
        self::assertSame(0, $transport->queueCount());
    }

    public function test_transport_anonymize_true_requires_capability(): void
    {
        $transport = new ContractTestTransport;
        $transport->responses = [$this->transportCapabilities([])];
        $guard = new ContractTransport($transport, new UriResolver('https://envai.example'));

        try {
            $guard->send(HttpRequest::post('https://envai.example/api/v1/atp/v3/chats/'.self::CHAT.'/messages', body: json_encode(['message' => 'hi', 'anonymize' => true])));
            self::fail('Transport anonymized send without capability was accepted.');
        } catch (UnsupportedCapabilityException) {
            self::assertCount(1, $transport->requests);
        }

        $transport = new ContractTestTransport;
        $transport->responses = [$this->transportCapabilities([]), new HttpResponse(202, ['X-Envai-Contract-Version' => '3'], json_encode(['status' => 'accepted', 'turn_id' => self::TURN]))];
        $guard = new ContractTransport($transport, new UriResolver('https://envai.example'));

        $response = $guard->send(HttpRequest::post('https://envai.example/api/v1/atp/v3/chats/'.self::CHAT.'/messages', body: json_encode(['message' => 'hi', 'anonymize' => false])));

        self::assertSame(202, $response->status);
        self::assertCount(2, $transport->requests);

        $transport = new ContractTestTransport;
        $transport->responses = [$this->transportCapabilities(['pii_anonymization' => true]), new HttpResponse(202, ['X-Envai-Contract-Version' => '3'], json_encode(['status' => 'accepted', 'turn_id' => self::TURN, 'anonymize' => true]))];
        $guard = new ContractTransport($transport, new UriResolver('https://envai.example'));

        $response = $guard->send(HttpRequest::post('https://envai.example/api/v1/atp/v3/chats/'.self::CHAT.'/messages', body: json_encode(['message' => 'hi', 'anonymize' => true])));

        self::assertSame(202, $response->status);
        self::assertCount(2, $transport->requests);
    }

    public function test_transport_anonymize_true_requires_literal_true_ack_without_retry(): void
    {
        $secret = 'alice@example.test';
        $acks = [
            'missing' => ['status' => 'accepted', 'turn_id' => self::TURN],
            'false' => ['status' => 'accepted', 'turn_id' => self::TURN, 'anonymize' => false],
            'string' => ['status' => 'accepted', 'turn_id' => self::TURN, 'anonymize' => 'true'],
            'number' => ['status' => 'accepted', 'turn_id' => self::TURN, 'anonymize' => 1],
            'null' => ['status' => 'accepted', 'turn_id' => self::TURN, 'anonymize' => null],
            'secret-bearing' => ['status' => 'accepted', 'turn_id' => self::TURN, 'note' => $secret],
        ];
        foreach ($acks as $name => $ack) {
            $transport = new ContractTestTransport;
            $transport->responses = [
                $this->transportCapabilities(['pii_anonymization' => true]),
                new HttpResponse(202, ['X-Envai-Contract-Version' => '3'], json_encode($ack)),
            ];
            $guard = new ContractTransport($transport, new UriResolver('https://envai.example'));
            try {
                $guard->send(HttpRequest::post('https://envai.example/api/v1/atp/v3/chats/'.self::CHAT.'/messages', body: json_encode(['message' => 'hi', 'anonymize' => true])));
                self::fail('Unconfirmed anonymized POST was accepted: '.$name);
            } catch (ContractCompatibilityException $e) {
                self::assertInstanceOf(ProtocolViolationException::class, $e, $name);
                self::assertSame('Anonymized message acceptance did not confirm anonymize=true.', $e->getMessage(), $name);
                self::assertStringNotContainsString($secret, $e->getMessage(), $name);
                self::assertStringNotContainsString($secret, (string) json_encode($e->context()), $name);
                self::assertNull($e->getPrevious(), $name);
            }
            // Exactly the capabilities lookup and the single POST: no retry.
            self::assertCount(2, $transport->requests, $name);
            self::assertSame('POST', $transport->requests[1]->method, $name);
            self::assertSame([], $transport->responses, $name);
        }

        // False/default choice is unaffected by an omitted confirmation.
        foreach ([null, false] as $choice) {
            $transport = new ContractTestTransport;
            $transport->responses = [
                $this->transportCapabilities(['pii_anonymization' => true]),
                new HttpResponse(202, ['X-Envai-Contract-Version' => '3'], json_encode(['status' => 'accepted', 'turn_id' => self::TURN])),
            ];
            $guard = new ContractTransport($transport, new UriResolver('https://envai.example'));
            $body = ['message' => 'hi'];
            if ($choice !== null) {
                $body['anonymize'] = $choice;
            }
            $response = $guard->send(HttpRequest::post('https://envai.example/api/v1/atp/v3/chats/'.self::CHAT.'/messages', body: json_encode($body)));
            self::assertSame(202, $response->status);
            self::assertCount(2, $transport->requests);
        }
    }

    public function test_stream_and_wait_helpers_require_literal_true_ack_before_proceeding(): void
    {
        foreach (['sendAndStream', 'sendAndWait'] as $method) {
            foreach ([false, true] as $withMissingAck) {
                $transport = new FakeTransport;
                $transport->connection = FakeEventStreamConnection::fromEnvelopes([Fixtures::ping(), ...self::validTurnEnvelopes()]);
                $transport->queueResponse($this->capabilities());
                $ack = ['status' => 'accepted', 'turn_id' => self::TURN];
                if (! $withMissingAck) {
                    $ack['anonymize'] = true;
                }
                $transport->queueResponse(new HttpResponse(202, [], json_encode($ack)));
                $client = new EnvaiClient(new EnvaiConfig(baseUrl: 'https://envai.example', apiKey: new SensitiveString('synthetic')), $transport);
                try {
                    $result = $client->chat(self::WORKSPACE, self::CHAT)->$method('hi', anonymize: true);
                    if ($result instanceof \Generator) {
                        iterator_to_array($result);
                    }
                    if ($withMissingAck) {
                        self::fail('Unconfirmed anonymized helper was accepted: '.$method);
                    }
                } catch (ProtocolViolationException $e) {
                    self::assertTrue($withMissingAck, $method);
                    self::assertSame('Anonymized message acceptance did not confirm anonymize=true.', $e->getMessage(), $method);
                }
                // The single POST is the last HTTP request; no retry POST.
                $posts = array_filter($transport->requests, static fn ($request): bool => $request->method === 'POST');
                self::assertCount(1, $posts, $method);
            }
        }

        // False/default helper choice is unaffected by an omitted confirmation.
        $transport = new FakeTransport;
        $transport->connection = FakeEventStreamConnection::fromEnvelopes([Fixtures::ping(), ...Fixtures::simpleTurn()]);
        $transport->queueResponse(new HttpResponse(202, [], json_encode(['status' => 'accepted', 'turn_id' => Fixtures::TURN_ID])));
        $client = new EnvaiClient(new EnvaiConfig(baseUrl: 'https://envai.example', apiKey: new SensitiveString('synthetic')), $transport);
        $result = $client->chat(self::WORKSPACE, self::CHAT)->sendAndWait('hi');
        self::assertSame(Fixtures::TURN_ID, $result->turnId);
    }

    #[TestWith(['preflight', 'Protected send capability negotiation transport failed.'])]
    #[TestWith(['post', 'Protected send transport failed.'])]
    #[TestWith(['dictionary', 'Dictionary transport failed.'])]
    public function test_private_failure_trace_does_not_retain_the_original_exception(string $stage, string $message): void
    {
        $transport = new ContractTestTransport;
        if ($stage !== 'preflight') {
            $transport->responses[] = $this->capabilities();
        }
        $transport->responses[] = new TransportException(self::SENTINEL, ['marker' => self::SENTINEL]);
        $client = new EnvaiClient(new EnvaiConfig(baseUrl: 'https://envai.example', apiKey: new SensitiveString('synthetic'), contractVersion: 3), $transport);

        $previous = ini_set('zend.exception_ignore_args', '0');
        try {
            if ($stage === 'dictionary') {
                $client->chats()->recoverDictionary(self::CHAT);
            } else {
                $client->chats()->sendMessage(self::CHAT, new ChatMessageRequest('hello', anonymize: true, dictionary: ['[CITY_1]' => 'Fictional City']));
            }
            self::fail('Expected a sanitized transport failure.');
        } catch (TransportException $error) {
            self::assertSame($message, $error->getMessage());
            self::assertSame([], $error->context());
            self::assertNull($error->getPrevious());
            foreach ($error->getTrace() as $frame) {
                foreach ($frame['args'] ?? [] as $argument) {
                    self::assertNotInstanceOf(\Throwable::class, $argument);
                }
            }
        } finally {
            if ($previous !== false) {
                ini_set('zend.exception_ignore_args', $previous);
            }
        }
    }

    public function test_recover_dictionary_error_sanitizes_untrusted_body_and_context(): void
    {
        $transport = new FakeTransport;
        $client = $this->client($transport);
        $transport->queueResponse(new HttpResponse(404, ['X-Envai-Contract-Version' => '3', 'content-type' => ['application/json']], json_encode(['error' => ['type' => 'not_found', 'message' => 'alice@example.test', 'details' => 'alice@example.test']])));

        try {
            $client->chats()->recoverDictionary(self::CHAT);
            self::fail('Secret-bearing 404 was accepted.');
        } catch (NotFoundException $e) {
            self::assertSame(404, $e->httpStatus);
            self::assertSame('not_found', $e->apiError->type);
            self::assertSame('Dictionary not found.', $e->getMessage());
            self::assertSame('Dictionary not found.', $e->apiError->message);
            self::assertNull($e->apiError->code);
            self::assertNull($e->apiError->details);
            self::assertStringNotContainsString('alice@example.test', $e->getMessage());
            self::assertStringNotContainsString('alice@example.test', (string) json_encode($e->context()));
            self::assertNull($e->getPrevious());
        }
        self::assertCount(2, $transport->requests);
    }

    public function test_recover_dictionary_error_sanitizes_other_statuses_and_transport(): void
    {
        $cases = [
            ['status' => 500, 'class' => ServerException::class, 'message' => 'Dictionary recovery failed with HTTP 500.'],
            ['status' => 422, 'class' => ValidationException::class, 'message' => 'Dictionary recovery failed with HTTP 422.'],
        ];
        foreach ($cases as $case) {
            $transport = new FakeTransport;
            $client = $this->client($transport);
            $transport->queueResponse(new HttpResponse($case['status'], ['X-Envai-Contract-Version' => '3', 'content-type' => ['application/json']], json_encode(['error' => ['type' => 'not_found', 'message' => 'alice@example.test', 'details' => 'alice@example.test']])));
            try {
                $client->chats()->recoverDictionary(self::CHAT);
                self::fail('Secret-bearing error was accepted.');
            } catch (ApiException $e) {
                self::assertInstanceOf($case['class'], $e);
                self::assertSame($case['status'], $e->httpStatus);
                self::assertSame($case['message'], $e->getMessage());
                self::assertStringNotContainsString('alice@example.test', $e->getMessage());
                self::assertStringNotContainsString('alice@example.test', (string) json_encode($e->context()));
                self::assertNull($e->getPrevious());
            }
        }

        $transport = new FakeTransport;
        $client = $this->client($transport);
        $transport->queueException(new TransportException('failure for alice@example.test', ['detail' => 'alice@example.test']));
        try {
            $client->chats()->recoverDictionary(self::CHAT);
            self::fail('Secret-bearing transport failure was accepted.');
        } catch (TransportException $e) {
            self::assertSame('Dictionary transport failed.', $e->getMessage());
            self::assertSame([], $e->context());
            self::assertNull($e->getPrevious());
        }
    }

    public function test_transport_dictionary_404_version_conflict_is_compatibility(): void
    {
        $cases = [
            'header mismatch' => new HttpResponse(404, ['X-Envai-Contract-Version' => '2'], json_encode(['error' => ['type' => 'not_found', 'message' => 'not found', 'details' => null]])),
            'header duplicate' => new HttpResponse(404, ['X-Envai-Contract-Version' => ['3', '3']], json_encode(['error' => ['type' => 'not_found', 'message' => 'not found', 'details' => null]])),
            'top level body version' => new HttpResponse(404, ['X-Envai-Contract-Version' => '3'], json_encode(['contract_version' => 2, 'error' => ['type' => 'not_found', 'message' => 'not found', 'details' => null]])),
            'error body version' => new HttpResponse(404, ['X-Envai-Contract-Version' => '3'], json_encode(['error' => ['type' => 'not_found', 'message' => 'not found', 'contract_version' => 2]])),
            'error type version' => new HttpResponse(404, ['X-Envai-Contract-Version' => '3'], json_encode(['error' => ['type' => 'unsupported_contract_version', 'message' => 'upgrade']])),
        ];
        foreach ($cases as $name => $response) {
            $transport = new ContractTestTransport;
            $transport->responses = [$this->transportCapabilities(['pii_anonymization' => true]), $response];
            $guard = new ContractTransport($transport, new UriResolver('https://envai.example'));

            try {
                $guard->send(HttpRequest::get('https://envai.example/api/v1/atp/v3/chats/'.self::CHAT.'/dictionary'));
                self::fail('Version-conflict dictionary 404 was accepted: '.$name);
            } catch (ContractCompatibilityException) {
                self::assertCount(2, $transport->requests, $name);
            }
        }

        $transport = new ContractTestTransport;
        $transport->responses = [$this->transportCapabilities(['pii_anonymization' => true]), new HttpResponse(404, ['X-Envai-Contract-Version' => '3'], json_encode(['contract_version' => 3, 'error' => ['type' => 'not_found', 'message' => 'not found', 'details' => null]]))];
        $guard = new ContractTransport($transport, new UriResolver('https://envai.example'));

        $response = $guard->send(HttpRequest::get('https://envai.example/api/v1/atp/v3/chats/'.self::CHAT.'/dictionary'));

        self::assertSame(404, $response->status);
    }

    public function test_recover_dictionary_404_version_conflict_is_sanitized_compatibility(): void
    {
        $transport = new FakeTransport;
        $client = $this->client($transport);
        $transport->queueResponse(new HttpResponse(404, ['X-Envai-Contract-Version' => '2'], json_encode(['error' => ['type' => 'not_found', 'message' => 'alice@example.test', 'details' => 'alice@example.test']])));

        try {
            $client->chats()->recoverDictionary(self::CHAT);
            self::fail('Version-conflict dictionary 404 was accepted.');
        } catch (ContractCompatibilityException $e) {
            self::assertSame('Dictionary recovery failed due to a contract incompatibility.', $e->getMessage());
            self::assertStringNotContainsString('alice@example.test', $e->getMessage());
            self::assertStringNotContainsString('alice@example.test', (string) json_encode($e->context()));
        }
        self::assertCount(2, $transport->requests);
    }

    public function test_recover_dictionary_error_sanitizes_edge_taxonomies(): void
    {
        $transport = new FakeTransport;
        $client = $this->client($transport);
        $transport->queueResponse(new HttpResponse(400, ['X-Envai-Contract-Version' => '3', 'content-type' => ['application/json']], json_encode(['error' => ['type' => 'not_found', 'message' => 'alice@example.test', 'details' => 'alice@example.test']])));

        try {
            $client->chats()->recoverDictionary(self::CHAT);
            self::fail('Secret-bearing 400 was accepted.');
        } catch (ApiException $e) {
            self::assertSame(400, $e->httpStatus);
            self::assertSame('invalid_request', $e->apiError->type);
            self::assertSame('Dictionary recovery failed with HTTP 400.', $e->getMessage());
            self::assertStringNotContainsString('alice@example.test', $e->getMessage());
            self::assertStringNotContainsString('alice@example.test', (string) json_encode($e->context()));
        }

        $transport = new FakeTransport;
        $client = $this->client($transport);
        $transport->queueException(new ApiException('alice@example.test', 0, null));

        try {
            $client->chats()->recoverDictionary(self::CHAT);
            self::fail('Secret-bearing local failure was accepted.');
        } catch (ProtocolViolationException $e) {
            self::assertSame('Dictionary recovery failed.', $e->getMessage());
            self::assertStringNotContainsString('alice@example.test', $e->getMessage());
        }

        $transport = new FakeTransport;
        $client = $this->client($transport);
        $transport->queueException(new ProtocolVersionException('alice@example.test'));

        try {
            $client->chats()->recoverDictionary(self::CHAT);
            self::fail('Secret-bearing version failure was accepted.');
        } catch (ProtocolVersionException $e) {
            self::assertSame('Dictionary recovery failed due to a protocol version mismatch.', $e->getMessage());
            self::assertStringNotContainsString('alice@example.test', $e->getMessage());
            self::assertNull($e->getPrevious());
        }

        $transport = new FakeTransport;
        $client = $this->client($transport);
        $transport->queueException(new ProtocolViolationException('alice@example.test'));

        try {
            $client->chats()->recoverDictionary(self::CHAT);
            self::fail('Secret-bearing protocol failure was accepted.');
        } catch (ProtocolViolationException $e) {
            self::assertSame('Dictionary recovery response is malformed.', $e->getMessage());
            self::assertStringNotContainsString('alice@example.test', $e->getMessage());
        }

        $transport = new FakeTransport;
        $client = $this->client($transport);
        $transport->queueException(new OperationCancelledException('alice@example.test'));

        try {
            $client->chats()->recoverDictionary(self::CHAT);
            self::fail('Secret-bearing fallback failure was accepted.');
        } catch (ProtocolViolationException $e) {
            self::assertSame('Dictionary recovery failed.', $e->getMessage());
            self::assertStringNotContainsString('alice@example.test', $e->getMessage());
        }
    }

    public function test_recover_rejects_non_200_without_parsing_body(): void
    {
        foreach ([201, 204, 301, 302, 304] as $status) {
            $transport = new FakeTransport;
            $client = $this->client($transport);
            $body = $status === 204 ? '' : json_encode(['chat_id' => self::CHAT, 'dictionary' => ['[EMAIL_1]' => 'alice@example.test'], 'dictionary_revision' => 2]);
            $transport->queueResponse(new HttpResponse($status, ['Location' => 'https://envai.example/elsewhere'], $body));
            try {
                $client->chats()->recoverDictionary(self::CHAT);
                self::fail('Non-200 dictionary response was accepted: '.$status);
            } catch (ApiException $e) {
                self::assertSame($status, $e->httpStatus, (string) $status);
                self::assertSame('Dictionary recovery failed with HTTP '.$status.'.', $e->getMessage(), (string) $status);
                self::assertSame('invalid_request', $e->apiError->type, (string) $status);
                self::assertStringNotContainsString('alice@example.test', $e->getMessage(), (string) $status);
                self::assertStringNotContainsString('alice@example.test', (string) json_encode($e->context()), (string) $status);
                self::assertNull($e->getPrevious(), (string) $status);
            }
        }
    }

    public function test_transport_dictionary_404_malformed_explicit_version_is_contract_rejection(): void
    {
        $cases = [
            'float matching top' => '{"contract_version":3.0,"error":{"type":"not_found","message":"not found"}}',
            'float mismatching error' => '{"error":{"type":"not_found","message":"not found","protocol_version":2.0}}',
            'collection matching top' => json_encode(['contract_version' => [3], 'error' => ['type' => 'not_found', 'message' => 'not found']]),
            'empty collection error' => json_encode(['error' => ['type' => 'not_found', 'message' => 'not found', 'contract_version' => []]]),
            'object version' => json_encode(['error' => ['type' => 'not_found', 'message' => 'not found', 'contract_version' => ['version' => 3]]]),
            'bool version' => json_encode(['contract_version' => true, 'error' => ['type' => 'not_found', 'message' => 'not found']]),
            'non numeric string' => json_encode(['contract_version' => 'v3', 'error' => ['type' => 'not_found', 'message' => 'not found']]),
            'float string' => json_encode(['contract_version' => '3.0', 'error' => ['type' => 'not_found', 'message' => 'not found']]),
        ];
        foreach ($cases as $name => $body) {
            $transport = new ContractTestTransport;
            $transport->responses = [$this->transportCapabilities(['pii_anonymization' => true]), new HttpResponse(404, ['X-Envai-Contract-Version' => '3'], $body)];
            $guard = new ContractTransport($transport, new UriResolver('https://envai.example'));
            try {
                $guard->send(HttpRequest::get('https://envai.example/api/v1/atp/v3/chats/'.self::CHAT.'/dictionary'));
                self::fail('Malformed explicit dictionary version was treated as absence: '.$name);
            } catch (ContractCompatibilityException) {
                self::assertCount(2, $transport->requests, $name);
            }
        }
    }

    public function test_transport_dictionary_404_omitted_and_matching_version_stays_not_found(): void
    {
        $cases = [
            'omitted' => json_encode(['error' => ['type' => 'not_found', 'message' => 'not found']]),
            'null version' => json_encode(['contract_version' => null, 'error' => ['type' => 'not_found', 'message' => 'not found', 'protocol_version' => null]]),
            'int matching' => json_encode(['contract_version' => 3, 'error' => ['type' => 'not_found', 'message' => 'not found']]),
            'string matching' => json_encode(['contract_version' => '3', 'error' => ['type' => 'not_found', 'message' => 'not found']]),
        ];
        foreach ($cases as $name => $body) {
            $transport = new ContractTestTransport;
            $transport->responses = [$this->transportCapabilities(['pii_anonymization' => true]), new HttpResponse(404, ['X-Envai-Contract-Version' => '3'], $body)];
            $guard = new ContractTransport($transport, new UriResolver('https://envai.example'));
            $result = $guard->send(HttpRequest::get('https://envai.example/api/v1/atp/v3/chats/'.self::CHAT.'/dictionary'));
            self::assertSame(404, $result->status, $name);
        }
    }

    public function test_recover_dictionary_transport_failure_does_not_log_secret_or_path(): void
    {
        $transport = new FakeTransport;
        $transport->queueResponse($this->capabilities(['pii_anonymization' => true]));
        $logger = new RecordingLogger;
        $client = new EnvaiClient(new EnvaiConfig(baseUrl: 'https://envai.example', apiKey: new SensitiveString('synthetic')), $transport, $logger);
        $transport->queueException(new TransportException('failure for alice@example.test', ['detail' => 'alice@example.test']));
        try {
            $client->chats()->recoverDictionary(self::CHAT);
            self::fail('Secret-bearing transport failure was accepted.');
        } catch (TransportException $e) {
            self::assertSame('Dictionary transport failed.', $e->getMessage());
            self::assertSame([], $e->context());
            self::assertNull($e->getPrevious());
        }
        self::assertNotEmpty($logger->records);
        foreach ($logger->records as $record) {
            self::assertStringNotContainsString('alice@example.test', $record['message']);
            self::assertStringNotContainsString(self::CHAT, $record['message']);
            self::assertStringNotContainsString(self::TURN, $record['message']);
            self::assertStringNotContainsString('failure for alice@example.test', $record['message']);
            self::assertSame([], $record['context']);
        }
        $messages = implode("\n", array_column($logger->records, 'message'));
        self::assertStringContainsString('Transport failure for dictionary recovery.', $messages);
        self::assertStringContainsString('dictionary recovery', $messages);
    }

    public function test_transport_dictionary_404_empty_and_malformed_bodies_stay_not_found(): void
    {
        $cases = [
            'empty body' => new HttpResponse(404, ['X-Envai-Contract-Version' => '3'], ''),
            'plain body' => new HttpResponse(404, ['X-Envai-Contract-Version' => '3'], 'not json'),
            'no error object' => new HttpResponse(404, ['X-Envai-Contract-Version' => '3'], json_encode(['foo' => 'bar'])),
        ];
        foreach ($cases as $name => $response) {
            $transport = new ContractTestTransport;
            $transport->responses = [$this->transportCapabilities(['pii_anonymization' => true]), $response];
            $guard = new ContractTransport($transport, new UriResolver('https://envai.example'));

            $result = $guard->send(HttpRequest::get('https://envai.example/api/v1/atp/v3/chats/'.self::CHAT.'/dictionary'));

            self::assertSame(404, $result->status, $name);
        }

        $transport = new ContractTestTransport;
        $transport->responses = [$this->transportCapabilities(['pii_anonymization' => true]), new HttpResponse(404, ['X-Envai-Contract-Version' => '3'], json_encode(['contract_version' => '2', 'error' => ['type' => 'not_found', 'message' => 'not found', 'details' => null]]))];
        $guard = new ContractTransport($transport, new UriResolver('https://envai.example'));

        try {
            $guard->send(HttpRequest::get('https://envai.example/api/v1/atp/v3/chats/'.self::CHAT.'/dictionary'));
            self::fail('String version-conflict dictionary 404 was accepted.');
        } catch (ContractCompatibilityException) {
            self::assertCount(2, $transport->requests);
        }
    }

    public function test_send_message_opt_in_error_redacts_structured_and_unstructured_responses(): void
    {
        $sentinelHeaders = [
            'content-type' => ['application/json'],
            'x-request-id' => [self::SENTINEL],
            'x-fixture-secret' => [self::SENTINEL],
        ];
        $structured = (string) json_encode(['error' => ['type' => 'not_found', 'code' => self::SENTINEL, 'message' => self::SENTINEL, 'details' => self::SENTINEL, 'trace' => self::SENTINEL]]);
        $unstructured = 'plain '.self::SENTINEL.' body';
        $cases = [
            'structured 500' => [500, $structured, ServerException::class, 'server_error', false],
            'structured 410' => [410, $structured, ApiException::class, 'invalid_request', false],
            'structured 429' => [429, $structured, RateLimitException::class, 'too_many_requests', false],
            'unstructured 500' => [500, $unstructured, ServerException::class, 'server_error', false],
            'unstructured 410' => [410, $unstructured, ApiException::class, 'invalid_request', false],
            'unstructured 429' => [429, $unstructured, RateLimitException::class, 'too_many_requests', false],
            'structured 500 proxied' => [500, $structured, ServerException::class, 'server_error', true],
        ];
        foreach ($cases as $name => [$status, $body, $expectedClass, $expectedType, $prefixed]) {
            $transport = new FakeTransport;
            $client = $prefixed ? $this->prefixedClient($transport) : $this->client($transport);
            $transport->queueResponse(new HttpResponse($status, $sentinelHeaders, $body));

            try {
                $client->chats()->sendMessage(self::CHAT, new ChatMessageRequest('hi', anonymize: true));
                self::fail('Sentinel-bearing opt-in send error was accepted: '.$name);
            } catch (ApiException $e) {
                self::assertInstanceOf($expectedClass, $e, $name);
                self::assertSame($status, $e->httpStatus, $name);
                self::assertSame('Envai API responded with HTTP '.$status.'.', $e->getMessage(), $name);
                self::assertSame($expectedType, $e->apiError->type, $name);
                self::assertNull($e->apiError->code, $name);
                self::assertNull($e->apiError->details, $name);
                self::assertNull($e->apiError->extra, $name);
                self::assertSame([], $e->headers, $name);
                self::assertNull($e->getPrevious(), $name);
                self::assertNull($e->requestId(), $name);
                self::assertStringNotContainsString(self::SENTINEL, $e->getMessage(), $name);
                self::assertStringNotContainsString(self::SENTINEL, (string) json_encode($e->context()), $name);
                self::assertStringNotContainsString(self::SENTINEL, (string) json_encode($e->apiError), $name);
                if ($e instanceof RateLimitException) {
                    self::assertNull($e->retryAfterSeconds, $name);
                }
            }
            self::assertCount(2, $transport->requests, $name);
            self::assertSame('POST', $transport->requests[1]->method, $name);
        }
    }

    public function test_recover_dictionary_error_redacts_structured_and_unstructured_responses(): void
    {
        $sentinelHeaders = [
            'content-type' => ['application/json'],
            'x-request-id' => [self::SENTINEL],
            'x-fixture-secret' => [self::SENTINEL],
        ];
        $structured = (string) json_encode(['error' => ['type' => 'not_found', 'code' => self::SENTINEL, 'message' => self::SENTINEL, 'details' => self::SENTINEL, 'trace' => self::SENTINEL]]);
        $unstructured = 'plain '.self::SENTINEL.' body';
        $cases = [
            'structured 404' => [404, $structured, NotFoundException::class, 'not_found', 'Dictionary not found.', false],
            'unstructured 410' => [410, $unstructured, ApiException::class, 'invalid_request', 'Dictionary recovery failed with HTTP 410.', false],
            'structured 429' => [429, $structured, RateLimitException::class, 'too_many_requests', 'Dictionary recovery failed with HTTP 429.', false],
            'unstructured 500' => [500, $unstructured, ServerException::class, 'server_error', 'Dictionary recovery failed with HTTP 500.', false],
            'structured 500 proxied' => [500, $structured, ServerException::class, 'server_error', 'Dictionary recovery failed with HTTP 500.', true],
        ];
        foreach ($cases as $name => [$status, $body, $expectedClass, $expectedType, $expectedMessage, $prefixed]) {
            $transport = new FakeTransport;
            $client = $prefixed ? $this->prefixedClient($transport) : $this->client($transport);
            $transport->queueResponse(new HttpResponse($status, $sentinelHeaders, $body));

            try {
                $client->chats()->recoverDictionary(self::CHAT);
                self::fail('Sentinel-bearing dictionary error was accepted: '.$name);
            } catch (ApiException $e) {
                self::assertInstanceOf($expectedClass, $e, $name);
                self::assertSame($status, $e->httpStatus, $name);
                self::assertSame($expectedMessage, $e->getMessage(), $name);
                self::assertSame($expectedType, $e->apiError->type, $name);
                self::assertNull($e->apiError->code, $name);
                self::assertNull($e->apiError->details, $name);
                self::assertNull($e->apiError->extra, $name);
                self::assertSame([], $e->headers, $name);
                self::assertNull($e->getPrevious(), $name);
                self::assertNull($e->requestId(), $name);
                self::assertStringNotContainsString(self::SENTINEL, $e->getMessage(), $name);
                self::assertStringNotContainsString(self::SENTINEL, (string) json_encode($e->context()), $name);
                self::assertStringNotContainsString(self::SENTINEL, (string) json_encode($e->apiError), $name);
                if ($e instanceof RateLimitException) {
                    self::assertNull($e->retryAfterSeconds, $name);
                }
            }
            self::assertCount(2, $transport->requests, $name);
        }
    }

    public function test_send_message_unprotected_error_preserves_legacy_diagnostics(): void
    {
        $sentinelHeaders = [
            'content-type' => ['application/json'],
            'x-request-id' => [self::SENTINEL],
            'x-fixture-secret' => [self::SENTINEL],
        ];
        $structured = (string) json_encode(['error' => ['type' => 'server_error', 'code' => self::SENTINEL, 'message' => self::SENTINEL, 'details' => self::SENTINEL, 'trace' => self::SENTINEL]]);

        $transport = new FakeTransport;
        $client = $this->client($transport);
        $transport->queueResponse(new HttpResponse(500, $sentinelHeaders, $structured));

        try {
            $client->chats()->sendMessage(self::CHAT, new ChatMessageRequest('hi', anonymize: false));
            self::fail('Legacy structured error was accepted.');
        } catch (ServerException $e) {
            self::assertSame(self::SENTINEL, $e->getMessage());
            self::assertSame(self::SENTINEL, $e->apiError->code);
            self::assertSame(self::SENTINEL, $e->apiError->details);
            self::assertSame(['trace' => self::SENTINEL], $e->apiError->extra);
            self::assertSame([self::SENTINEL], $e->headers['x-fixture-secret']);
            self::assertSame(self::SENTINEL, $e->requestId());
        }

        $transport = new FakeTransport;
        $client = $this->client($transport);
        $transport->queueResponse(new HttpResponse(500, [], 'plain '.self::SENTINEL.' body'));

        try {
            $client->chats()->sendMessage(self::CHAT, new ChatMessageRequest('hi'));
            self::fail('Legacy unstructured error was accepted.');
        } catch (ServerException $e) {
            self::assertSame('plain '.self::SENTINEL.' body', $e->apiError->details);
        }
    }

    public function test_send_message_opt_in_rejects_invalid_status_and_turn_id_on_both_routes_without_leaking(): void
    {
        $secret = 'alice@example.test';
        $cases = [
            'status pending' => [['status' => 'pending', 'turn_id' => self::TURN, 'anonymize' => true], 'Anonymized message acceptance did not confirm status=accepted.'],
            'status uppercase' => [['status' => 'ACCEPTED', 'turn_id' => self::TURN, 'anonymize' => true], 'Anonymized message acceptance did not confirm status=accepted.'],
            'status trailing space' => [['status' => 'accepted ', 'turn_id' => self::TURN, 'anonymize' => true], 'Anonymized message acceptance did not confirm status=accepted.'],
            'status secret' => [['status' => $secret, 'turn_id' => self::TURN, 'anonymize' => true], 'Anonymized message acceptance did not confirm status=accepted.'],
            'status int' => [['status' => 42, 'turn_id' => self::TURN, 'anonymize' => true], 'Anonymized message acceptance is malformed.'],
            'status null' => [['status' => null, 'turn_id' => self::TURN, 'anonymize' => true], 'Anonymized message acceptance is malformed.'],
            'status array' => [['status' => ['accepted'], 'turn_id' => self::TURN, 'anonymize' => true], 'Anonymized message acceptance is malformed.'],
            'status missing' => [['turn_id' => self::TURN, 'anonymize' => true], 'Anonymized message acceptance is malformed.'],
            'turn uppercase prefix' => [['status' => 'accepted', 'turn_id' => 'CMPL_01j5abcdefghjkmnpqrstvwxyz', 'anonymize' => true], 'Anonymized message acceptance did not confirm a valid turn id.'],
            'turn trailing newline' => [['status' => 'accepted', 'turn_id' => self::TURN."\n", 'anonymize' => true], 'Anonymized message acceptance did not confirm a valid turn id.'],
            'turn too short' => [['status' => 'accepted', 'turn_id' => 'cmpl_01j5abcdefghjkmnpqrstvwxy', 'anonymize' => true], 'Anonymized message acceptance did not confirm a valid turn id.'],
            'turn too long' => [['status' => 'accepted', 'turn_id' => self::TURN.'1', 'anonymize' => true], 'Anonymized message acceptance did not confirm a valid turn id.'],
            'turn first char 8' => [['status' => 'accepted', 'turn_id' => 'cmpl_81j5abcdefghjkmnpqrstvwxyz', 'anonymize' => true], 'Anonymized message acceptance did not confirm a valid turn id.'],
            'turn forbidden u' => [['status' => 'accepted', 'turn_id' => 'cmpl_01j5abcdefghjkmnpqrstuvwxyz', 'anonymize' => true], 'Anonymized message acceptance did not confirm a valid turn id.'],
            'turn secret' => [['status' => 'accepted', 'turn_id' => 'cmpl_'.$secret, 'anonymize' => true], 'Anonymized message acceptance did not confirm a valid turn id.'],
            'turn int' => [['status' => 'accepted', 'turn_id' => 42, 'anonymize' => true], 'Anonymized message acceptance is malformed.'],
            'turn null' => [['status' => 'accepted', 'turn_id' => null, 'anonymize' => true], 'Anonymized message acceptance is malformed.'],
            'turn array' => [['status' => 'accepted', 'turn_id' => [self::TURN], 'anonymize' => true], 'Anonymized message acceptance is malformed.'],
            'turn missing' => [['status' => 'accepted', 'anonymize' => true], 'Anonymized message acceptance is malformed.'],
            'attachment string' => [['status' => 'accepted', 'turn_id' => self::TURN, 'anonymize' => true, 'attachment_ids' => $secret], 'Anonymized message acceptance is malformed.'],
            'attachment non-string entry' => [['status' => 'accepted', 'turn_id' => self::TURN, 'anonymize' => true, 'attachment_ids' => [42]], 'Anonymized message acceptance is malformed.'],
        ];
        foreach ($cases as $name => [$ack, $expectedMessage]) {
            foreach (['direct' => false, 'prefixed' => true] as $route => $prefixed) {
                $transport = new FakeTransport;
                $client = $prefixed ? $this->prefixedClient($transport) : $this->client($transport);
                $transport->queueResponse(new HttpResponse(202, [], (string) json_encode($ack)));
                try {
                    $client->chats()->sendMessage(self::CHAT, new ChatMessageRequest('hi', anonymize: true));
                    self::fail('Invalid opt-in acceptance was accepted: '.$name.' / '.$route);
                } catch (ContractCompatibilityException $e) {
                    self::assertSame($expectedMessage, $e->getMessage(), $name.' / '.$route);
                    self::assertStringNotContainsString($secret, $e->getMessage(), $name.' / '.$route);
                    self::assertStringNotContainsString($secret, (string) json_encode($e->context()), $name.' / '.$route);
                    self::assertNull($e->getPrevious(), $name.' / '.$route);
                    if ($e instanceof ApiException) {
                        self::assertNull($e->apiError, $name.' / '.$route);
                    }
                }
                self::assertCount(2, $transport->requests, $name.' / '.$route);
                self::assertSame('POST', $transport->requests[1]->method, $name.' / '.$route);
            }
        }
    }

    public function test_send_message_legacy_false_keeps_status_and_turn_id_shape(): void
    {
        foreach ([null, false] as $given) {
            foreach ([['status' => 'pending', 'turn_id' => 'bad-turn'], ['status' => 'accepted', 'turn_id' => 'CMPL_01j5abcdefghjkmnpqrstvwxyz']] as $ack) {
                $transport = new FakeTransport;
                $client = $this->client($transport);
                $transport->queueResponse(new HttpResponse(202, [], (string) json_encode($ack)));
                $request = $given === null ? new ChatMessageRequest('hi') : new ChatMessageRequest('hi', anonymize: false);
                $accepted = $client->chats()->sendMessage(self::CHAT, $request);
                self::assertSame($ack['status'], $accepted->status);
                self::assertSame($ack['turn_id'], $accepted->turnId);
                self::assertNull($accepted->anonymize);
            }
        }

        $transport = new FakeTransport;
        $client = $this->client($transport);
        $transport->queueResponse(new HttpResponse(202, [], (string) json_encode(['status' => 42, 'turn_id' => self::TURN])));
        try {
            $client->chats()->sendMessage(self::CHAT, new ChatMessageRequest('hi', anonymize: false));
            self::fail('Legacy non-string status was accepted.');
        } catch (\InvalidArgumentException $e) {
            self::assertNotInstanceOf(ContractCompatibilityException::class, $e);
        }
    }

    public function test_stream_and_wait_never_use_bad_turn_id(): void
    {
        $secret = 'alice@example.test';
        foreach (['sendAndStream', 'sendAndWait'] as $method) {
            $transport = new FakeTransport;
            $transport->connection = FakeEventStreamConnection::fromEnvelopes([Fixtures::ping(), ...self::validTurnEnvelopes()]);
            $transport->queueResponse($this->capabilities());
            $transport->queueResponse(new HttpResponse(202, [], (string) json_encode(['status' => 'accepted', 'turn_id' => 'cmpl_'.$secret, 'anonymize' => true])));
            $client = new EnvaiClient(new EnvaiConfig(baseUrl: 'https://envai.example', apiKey: new SensitiveString('synthetic')), $transport);
            try {
                $result = $client->chat(self::WORKSPACE, self::CHAT)->$method('hi', anonymize: true);
                if ($result instanceof \Generator) {
                    iterator_to_array($result);
                }
                self::fail('Bad turn id was used: '.$method);
            } catch (ContractCompatibilityException $e) {
                self::assertSame('Anonymized message acceptance did not confirm a valid turn id.', $e->getMessage(), $method);
                self::assertStringNotContainsString($secret, $e->getMessage(), $method);
                self::assertNull($e->getPrevious(), $method);
            }
            $posts = array_filter($transport->requests, static fn ($request): bool => $request->method === 'POST');
            self::assertCount(1, $posts, $method);
            self::assertTrue($transport->connection->isClosed(), $method);
        }
    }

    public function test_recover_dictionary_requires_wire_object_for_empty_dictionary_raw(): void
    {
        $secret = 'alice@example.test';
        $chatOk = '{"chat_id":"'.self::CHAT.'","dictionary":{},"dictionary_revision":1}';
        $chatArray = '{"chat_id":"'.self::CHAT.'","dictionary":[],"dictionary_revision":1,"note":"'.$secret.'"}';
        $chatNull = '{"chat_id":"'.self::CHAT.'","dictionary":null,"dictionary_revision":1}';
        $chatList = '{"chat_id":"'.self::CHAT.'","dictionary":["'.$secret.'"],"dictionary_revision":1}';
        $chatExtraList = '{"chat_id":"'.self::CHAT.'","dictionary":{},"dictionary_revision":1,"future_list":[]}';
        $turnOk = '{"chat_id":"'.self::CHAT.'","turn_id":"'.self::TURN.'","dictionary_delta":{},"dictionary_revision":1}';
        $turnArray = '{"chat_id":"'.self::CHAT.'","turn_id":"'.self::TURN.'","dictionary_delta":[],"dictionary_revision":1,"note":"'.$secret.'"}';
        $turnNull = '{"chat_id":"'.self::CHAT.'","turn_id":"'.self::TURN.'","dictionary_delta":null,"dictionary_revision":1}';

        $transport = new FakeTransport;
        $client = $this->client($transport);
        $transport->queueResponse(new HttpResponse(200, [], $chatOk));
        $result = $client->chats()->recoverDictionary(self::CHAT);
        self::assertSame([], $result->dictionary);

        $transport = new FakeTransport;
        $client = $this->client($transport);
        $transport->queueResponse(new HttpResponse(200, [], $turnOk));
        $result = $client->chats()->recoverDictionary(self::CHAT, self::TURN);
        self::assertSame([], $result->dictionaryDelta);

        $cases = [
            'chat wire array' => [$chatArray, null, 'Dictionary recovery response is malformed.'],
            'chat wire null' => [$chatNull, null, 'Dictionary recovery response is malformed.'],
            'chat wire list' => [$chatList, null, 'Dictionary recovery response is malformed.'],
            'turn wire array' => [$turnArray, self::TURN, 'Dictionary recovery response is malformed.'],
            'turn wire null' => [$turnNull, self::TURN, 'Dictionary recovery response is malformed.'],
        ];
        foreach ($cases as $name => [$raw, $turnId, $expectedMessage]) {
            $transport = new FakeTransport;
            $client = $this->client($transport);
            $transport->queueResponse(new HttpResponse(200, [], $raw));
            try {
                $client->chats()->recoverDictionary(self::CHAT, $turnId);
                self::fail('Wire array/null dictionary was accepted: '.$name);
            } catch (ProtocolViolationException $e) {
                self::assertSame($expectedMessage, $e->getMessage(), $name);
                self::assertStringNotContainsString($secret, $e->getMessage(), $name);
                self::assertStringNotContainsString($secret, (string) json_encode($e->context()), $name);
                self::assertNull($e->getPrevious(), $name);
            }
            self::assertCount(2, $transport->requests, $name);
        }

        $transport = new FakeTransport;
        $client = $this->client($transport);
        $transport->queueResponse(new HttpResponse(200, [], $chatExtraList));
        $result = $client->chats()->recoverDictionary(self::CHAT);
        self::assertSame([], $result->dictionary);
        self::assertSame([], $result->extra['future_list'] ?? null);
    }
}
