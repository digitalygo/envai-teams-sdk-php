<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Tests\Client;

use Digitalygo\Envai\Client\EnvaiClient;
use Digitalygo\Envai\Configuration\EnvaiConfig;
use Digitalygo\Envai\Configuration\SensitiveString;
use Digitalygo\Envai\Exceptions\ApiException;
use Digitalygo\Envai\Exceptions\ContractCompatibilityException;
use Digitalygo\Envai\Exceptions\OperationCancelledException;
use Digitalygo\Envai\Exceptions\UnsupportedCapabilityException;
use Digitalygo\Envai\Http\CancellationSource;
use Digitalygo\Envai\Http\HttpResponse;
use Digitalygo\Envai\Http\MultipartBody;
use Digitalygo\Envai\Http\MultipartField;
use Digitalygo\Envai\Http\MultipartFile;
use Digitalygo\Envai\Http\RetrySafety;
use Digitalygo\Envai\Models\Chat\ChatAttachment;
use Digitalygo\Envai\Models\Chat\ChatMessageRequest;
use PHPUnit\Framework\TestCase;

final class ChatAttachmentsTest extends TestCase
{
    private function resource(string $name = 'ready'): array
    {
        return json_decode(file_get_contents(dirname(__DIR__).'/fixtures/chat-attachments/'.$name.'.json'), true)['data'];
    }

    private function protectedResource(string $name = 'ready'): array
    {
        $resource = $this->resource($name);
        $resource['mode'] = 'protected_text';

        return $resource;
    }

    private function client(FakeTransport $transport, array $features = ['chat_attachments' => true, 'chat_attachment_originals' => true]): EnvaiClient
    {
        $transport->queueResponse(new HttpResponse(200, ['X-Envai-Contract-Version' => '3'], json_encode(['protocol_version' => 3, 'contract_version' => 3, 'supported_contract_versions' => [2, 3], 'legacy_v2_mode' => 'historical_reads_replay_only', 'features' => $features])));

        return new EnvaiClient(new EnvaiConfig(baseUrl: 'https://envai.example', apiKey: new SensitiveString('synthetic')), $transport);
    }

    public function test_services_preserve_private_scope_and_upload_without_buffering(): void
    {
        $transport = new FakeTransport;
        $client = $this->client($transport);
        $path = tempnam(sys_get_temp_dir(), 'envai-attachment');
        file_put_contents($path, 'synthetic');
        try {
            self::assertSame($client->attachments(), $client->attachments());
            $transport->queueResponse(new HttpResponse(202, [], json_encode(['data' => $this->resource()])));
            $source = $client->attachments()->upload('w/a', 'c/b', $path, 'upload');
            self::assertInstanceOf(ChatAttachment::class, $source);
            self::assertSame($this->resource(), $source->toArray());
            $request = end($transport->requests);
            self::assertInstanceOf(MultipartBody::class, $request->body);
            self::assertSame($path, $request->body->parts[0]->path);
            self::assertSame(['upload'], $request->headers['idempotency-key']);
            self::assertSame(RetrySafety::NeverRetry, $request->retrySafety);
            self::assertStringEndsWith('/workspaces/w%2Fa/chats/c%2Fb/attachments', $request->uri);
            foreach (['get', 'retry', 'delete'] as $method) {
                $transport->queueResponse(new HttpResponse($method === 'get' ? 200 : 202, [], json_encode(['data' => $this->resource()])));
                $source = $method === 'retry' ? $client->attachments()->retry('w/a', 'c/b', 'a', 'retry') : $client->attachments()->$method('w/a', 'c/b', 'a');
                self::assertSame('ready', $source->lifecycle);
            }
            $transport->queueResponse(new HttpResponse(200, [], json_encode(['data' => ['attachments' => [$this->resource()]]])));
            self::assertCount(1, $client->attachments()->all('w/a', 'c/b'));
            $transport->queueResponse(new HttpResponse(200, [], 'original'));
            $client->attachments()->download('w/a', 'c/b', 'a', 'original');
            self::assertStringEndsWith('/attachments/a/download?kind=original', end($transport->requests)->uri);
        } finally {
            unlink($path);
        }
    }

    public function test_message_requires_capability_key_and_matching_acknowledgment(): void
    {
        $request = new ChatMessageRequest('Read', ['a']);
        self::assertSame(['message' => 'Read', 'anonymize' => false, 'attachment_ids' => ['a']], $request->toArray());
        foreach ([false, true] as $feature) {
            $transport = new FakeTransport;
            $client = $this->client($transport, $feature ? ['chat_attachments' => true, 'chat_attachment_originals' => true] : []);
            $transport->queueResponse(new HttpResponse(202, [], json_encode(['status' => 'accepted', 'turn_id' => 'cmpl_test', 'attachment_ids' => ['different']])));
            try {
                $client->chats()->sendMessage('c', $request, 'stable');
                self::fail('Unsafe attachment acceptance');
            } catch (ContractCompatibilityException) {
                self::assertCount($feature ? 2 : 1, $transport->requests);
            }
        }
        $transport = new FakeTransport;
        $client = $this->client($transport);
        $transport->queueResponse(new HttpResponse(202, [], json_encode(['status' => 'accepted', 'turn_id' => 'cmpl_test', 'attachment_ids' => ['a']])));
        self::assertSame('cmpl_test', $client->chat('w', 'c')->sendMessage('Read', ['a'], 'stable')->turnId);
        self::assertSame(['stable'], end($transport->requests)->headers['idempotency-key']);
        $this->expectException(\InvalidArgumentException::class);
        $client->chats()->sendMessage('c', $request);
    }

    public function test_message_model_with_attachments_and_strict_policies(): void
    {
        foreach ([null, false, true] as $strict) {
            $transport = new FakeTransport;
            $features = ['chat_attachments' => true, 'detached_background' => true, 'strict_model' => true];
            $transport->queueResponse(new HttpResponse(200, ['X-Envai-Contract-Version' => '3', 'X-Envai-Extensions' => 'native-tasks-v1'], json_encode(['protocol_version' => 3, 'contract_version' => 3, 'supported_contract_versions' => [2, 3], 'legacy_v2_mode' => 'historical_reads_replay_only', 'features' => $features])));
            $transport->queueResponse(new HttpResponse(202, ['X-Envai-Extensions' => 'native-tasks-v1'], json_encode(['status' => 'accepted', 'turn_id' => 'cmpl_test', 'attachment_ids' => ['a']])));
            $client = new EnvaiClient(new EnvaiConfig('https://envai.example', new SensitiveString('synthetic'), nativeTasks: true), $transport);
            $client->chats()->sendMessage('c', new ChatMessageRequest('Read', ['a'], $strict, 'vendor/model'), 'stable');
            $request = end($transport->requests);
            $body = json_decode($request->body, true);
            self::assertSame('vendor/model', $body['model']);
            self::assertSame(['a'], $body['attachment_ids']);
            self::assertSame($strict, $body['strict_model'] ?? null);
            self::assertSame(['stable'], $request->headers['idempotency-key']);
            self::assertSame(RetrySafety::NeverRetry, $request->retrySafety);
        }
    }

    public function test_original_ready_attachment_returns_without_an_extra_poll(): void
    {
        $transport = new FakeTransport;
        $client = new EnvaiClient(new EnvaiConfig(baseUrl: 'https://envai.example', apiKey: new SensitiveString('synthetic')), $transport);
        $transport->queueResponse(new HttpResponse(200, [], json_encode(['data' => $this->resource('original-ready')])));

        $attachment = $client->attachments()->wait('w', 'c', 'a');

        self::assertInstanceOf(ChatAttachment::class, $attachment);
        self::assertSame('ready', $attachment->lifecycle);
        self::assertSame('not_required', $attachment->conversion->status);
        self::assertNull($attachment->derived);
        self::assertSame(['GET'], array_map(fn ($request) => $request->method, $transport->requests));
    }

    public function test_not_required_attachment_waits_until_ready_and_preserves_legacy_terminal_states(): void
    {
        $transport = new FakeTransport;
        $client = new EnvaiClient(new EnvaiConfig(baseUrl: 'https://envai.example', apiKey: new SensitiveString('synthetic')), $transport);
        $notReady = $this->resource('original-ready');
        $notReady['lifecycle'] = 'uploaded';
        foreach ([$notReady, $this->resource('original-ready'), $this->resource('pending'), $this->resource('ready'), $this->resource('recoverable'), $this->resource('failed')] as $resource) {
            $transport->queueResponse(new HttpResponse(200, [], json_encode(['data' => $resource])));
        }

        self::assertSame('ready', $client->attachments()->wait('w', 'c', 'a', intervalMilliseconds: 1)->lifecycle);
        self::assertSame('ready', $client->attachments()->wait('w', 'c', 'a', intervalMilliseconds: 1)->lifecycle);
        $failed = $client->attachments()->wait('w', 'c', 'a', intervalMilliseconds: 1);
        self::assertFalse($failed->conversion->recoverable);
        self::assertTrue($failed->conversion->retryable);
        self::assertSame(['GET', 'GET', 'GET', 'GET', 'GET', 'GET'], array_map(fn ($request) => $request->method, $transport->requests));
    }

    public function test_wait_preserves_withdrawn_and_cancellation_behavior(): void
    {
        $transport = new FakeTransport;
        $client = new EnvaiClient(new EnvaiConfig(baseUrl: 'https://envai.example', apiKey: new SensitiveString('synthetic')), $transport);
        $withdrawn = $this->resource('pending');
        $withdrawn['lifecycle'] = 'deleted';
        $transport->queueResponse(new HttpResponse(200, [], json_encode(['data' => $withdrawn])));
        self::assertSame('deleted', $client->attachments()->wait('w', 'c', 'a')->lifecycle);

        $cancelled = new CancellationSource;
        $cancelled->cancel();
        try {
            $client->attachments()->wait('w', 'c', 'a', token: $cancelled);
            self::fail('Cancelled polling continued.');
        } catch (OperationCancelledException) {
            self::assertCount(1, $transport->requests);
        }

        $this->expectException(\InvalidArgumentException::class);
        $client->attachments()->wait('w', 'c', 'a', timeoutSeconds: 0);
    }

    public function test_native_upload_requires_both_advertised_capabilities(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'envai-attachment');
        file_put_contents($path, 'synthetic');
        try {
            foreach ([
                'missing original flag' => ['chat_attachments' => true],
                'legacy list missing original flags' => ['chat_attachments'],
                'false original flag' => ['chat_attachments' => true, 'chat_attachment_originals' => false],
                'unknown original flag' => ['chat_attachments' => true, 'chat_attachment_originals_beta' => true],
                'unknown original name in list' => ['chat_attachments', 'chat_attachment_originals_beta'],
                'non boolean original flag' => ['chat_attachments' => true, 'chat_attachment_originals' => 'true'],
                'mixed feature list' => ['chat_attachments', 'chat_attachment_originals', 42],
            ] as $features) {
                $transport = new FakeTransport;
                $client = $this->client($transport, $features);
                try {
                    $client->attachments()->upload('w', 'c', $path, 'stable-upload');
                    self::fail('Native upload passed without both capabilities.');
                } catch (UnsupportedCapabilityException) {
                    self::assertCount(1, $transport->requests, 'Only the capability preflight may reach the transport.');
                    self::assertSame('GET', $transport->requests[0]->method);
                    self::assertCount(0, array_filter($transport->requests, static fn ($request): bool => $request->method !== 'GET'));
                }
            }
        } finally {
            unlink($path);
        }
    }

    public function test_native_upload_accepts_an_advertised_feature_name_list(): void
    {
        $bytes = "listed native bytes\n";
        $path = tempnam(sys_get_temp_dir(), 'envai-attachment');
        file_put_contents($path, $bytes);
        try {
            $transport = new FakeTransport;
            $client = $this->client($transport, ['chat_attachments', 'chat_attachment_originals']);
            $transport->queueResponse(new HttpResponse(202, [], json_encode(['data' => $this->resource('original-ready')])));

            $attachment = $client->attachments()->upload('w', 'c', $path, 'listed-upload');

            self::assertSame('ready', $attachment->lifecycle);
            self::assertSame(['GET', 'POST'], array_map(static fn ($request): string => $request->method, $transport->requests));
            $request = $transport->requests[1];
            self::assertSame(['listed-upload'], $request->headers['idempotency-key']);
            self::assertSame(RetrySafety::NeverRetry, $request->retrySafety);
            self::assertInstanceOf(MultipartBody::class, $request->body);
            self::assertInstanceOf(MultipartFile::class, $request->body->parts[0]);
            self::assertSame($bytes, $request->body->parts[0]->contents());
        } finally {
            unlink($path);
        }
    }

    public function test_native_upload_also_requires_legacy_attachment_capability(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'envai-attachment');
        file_put_contents($path, 'synthetic');
        try {
            $transport = new FakeTransport;
            $client = $this->client($transport, []);
            try {
                $client->attachments()->upload('w', 'c', $path, 'stable-upload');
                self::fail('Native upload passed without chat_attachments.');
            } catch (UnsupportedCapabilityException) {
                self::assertCount(1, $transport->requests);
                self::assertSame('GET', $transport->requests[0]->method);
            }
        } finally {
            unlink($path);
        }
    }

    public function test_legacy_attachment_reads_and_deletes_do_not_require_original_capability(): void
    {
        $transport = new FakeTransport;
        $client = new EnvaiClient(new EnvaiConfig(baseUrl: 'https://envai.example', apiKey: new SensitiveString('synthetic')), $transport);
        $transport->queueResponse(new HttpResponse(200, [], json_encode(['data' => $this->resource()])));
        self::assertSame('ready', $client->attachments()->get('w', 'c', 'a')->lifecycle);

        $transport->queueResponse(new HttpResponse(200, ['X-Envai-Contract-Version' => '3'], json_encode(['protocol_version' => 3, 'contract_version' => 3, 'supported_contract_versions' => [2, 3], 'legacy_v2_mode' => 'historical_reads_replay_only', 'features' => ['chat_attachments']])));
        $transport->queueResponse(new HttpResponse(202, [], json_encode(['data' => $this->resource()])));
        self::assertSame('ready', $client->attachments()->delete('w', 'c', 'a')->lifecycle);
    }

    public function test_protected_text_upload_sends_exact_mode_field_and_requires_mode_confirmation(): void
    {
        $bytes = "%PDF-1.4 synthetic\n";
        $path = tempnam(sys_get_temp_dir(), 'envai-protected-attachment');
        file_put_contents($path, $bytes);
        try {
            $transport = new FakeTransport;
            // Protected text deliberately does not require the native
            // originals capability.
            $client = $this->client($transport, ['chat_attachments' => true, 'chat_attachment_protected_text' => true]);
            $transport->queueResponse(new HttpResponse(202, [], json_encode(['data' => $this->protectedResource('pending')])));

            $attachment = $client->attachments()->upload('w', 'c', $path, 'protected-upload', 'application/pdf', protectedText: true);

            self::assertSame('protected_text', $attachment->mode);
            self::assertSame('protected_text', $attachment->toArray()['mode']);
            self::assertSame(['GET', 'POST'], array_map(static fn ($request): string => $request->method, $transport->requests));
            $request = $transport->requests[1];
            self::assertSame(['protected-upload'], $request->headers['idempotency-key']);
            self::assertSame(RetrySafety::NeverRetry, $request->retrySafety);
            self::assertInstanceOf(MultipartBody::class, $request->body);
            self::assertCount(2, $request->body->parts);
            self::assertInstanceOf(MultipartField::class, $request->body->parts[0]);
            self::assertSame('mode', $request->body->parts[0]->name);
            self::assertSame('protected_text', $request->body->parts[0]->value);
            self::assertInstanceOf(MultipartFile::class, $request->body->parts[1]);
            self::assertSame('file', $request->body->parts[1]->name);
            self::assertSame($path, $request->body->parts[1]->path);
            self::assertSame($bytes, $request->body->parts[1]->contents());
            self::assertStringContainsString('name="mode"', $request->body->encode());
            self::assertStringContainsString("\r\n\r\nprotected_text\r\n", $request->body->encode());
        } finally {
            unlink($path);
        }
    }

    public function test_protected_text_upload_accepts_feature_name_list(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'envai-protected-attachment');
        file_put_contents($path, 'synthetic');
        try {
            $transport = new FakeTransport;
            $client = $this->client($transport, ['chat_attachments', 'chat_attachment_protected_text']);
            $transport->queueResponse(new HttpResponse(202, [], json_encode(['data' => $this->protectedResource('pending')])));

            $attachment = $client->attachments()->upload('w', 'c', $path, 'listed-protected-upload', protectedText: true);

            self::assertSame('protected_text', $attachment->mode);
            self::assertSame(['GET', 'POST'], array_map(static fn ($request): string => $request->method, $transport->requests));
        } finally {
            unlink($path);
        }
    }

    public function test_protected_text_upload_requires_protected_capability_without_fallback(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'envai-protected-attachment');
        file_put_contents($path, 'synthetic');
        try {
            foreach ([
                'missing protected flag' => ['chat_attachments' => true],
                'originals present but protected absent' => ['chat_attachments' => true, 'chat_attachment_originals' => true],
                'legacy list without protected flag' => ['chat_attachments', 'chat_attachment_originals'],
                'false protected flag' => ['chat_attachments' => true, 'chat_attachment_protected_text' => false],
                'unknown protected flag' => ['chat_attachments' => true, 'chat_attachment_protected_text_beta' => true],
                'unknown protected name in list' => ['chat_attachments', 'chat_attachment_protected_text_beta'],
                'non boolean protected flag' => ['chat_attachments' => true, 'chat_attachment_protected_text' => 'true'],
                'mixed feature list' => ['chat_attachments', 'chat_attachment_protected_text', 42],
            ] as $features) {
                $transport = new FakeTransport;
                $client = $this->client($transport, $features);
                try {
                    $client->attachments()->upload('w', 'c', $path, 'stable-protected-upload', protectedText: true);
                    self::fail('Protected upload passed without the protected capability.');
                } catch (UnsupportedCapabilityException) {
                    self::assertCount(1, $transport->requests, 'Only the capability preflight may reach the transport.');
                    self::assertSame('GET', $transport->requests[0]->method);
                    self::assertCount(0, array_filter($transport->requests, static fn ($request): bool => $request->method !== 'GET'));
                }
            }
        } finally {
            unlink($path);
        }
    }

    public function test_protected_text_upload_rejects_old_server_that_ignores_mode_without_retry(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'envai-protected-attachment');
        file_put_contents($path, 'synthetic');
        try {
            foreach (['omitted' => $this->resource('ready'), 'wrong value' => array_merge($this->resource('ready'), ['mode' => 'native'])] as $name => $accepted) {
                $transport = new FakeTransport;
                $client = $this->client($transport, ['chat_attachments' => true, 'chat_attachment_protected_text' => true]);
                $transport->queueResponse(new HttpResponse(202, [], json_encode(['data' => $accepted])));
                try {
                    $client->attachments()->upload('w', 'c', $path, 'ignored-protected-upload', protectedText: true);
                    self::fail('Protected upload accepted an unconfirmed mode: '.$name);
                } catch (ContractCompatibilityException $e) {
                    self::assertSame('Protected text attachment acceptance did not confirm mode=protected_text.', $e->getMessage(), $name);
                    self::assertSame(['GET', 'POST'], array_map(static fn ($request): string => $request->method, $transport->requests), $name);
                    self::assertSame(RetrySafety::NeverRetry, $transport->requests[1]->retrySafety, $name);
                }
            }
        } finally {
            unlink($path);
        }
    }

    public function test_protected_text_wait_returns_only_confirmed_mode(): void
    {
        $transport = new FakeTransport;
        $client = new EnvaiClient(new EnvaiConfig(baseUrl: 'https://envai.example', apiKey: new SensitiveString('synthetic')), $transport);
        $transport->queueResponse(new HttpResponse(200, [], json_encode(['data' => $this->protectedResource('pending')])));
        $transport->queueResponse(new HttpResponse(200, [], json_encode(['data' => $this->protectedResource('ready')])));

        $attachment = $client->attachments()->wait('w', 'c', 'a', intervalMilliseconds: 1, protectedText: true);

        self::assertSame('ready', $attachment->lifecycle);
        self::assertSame('protected_text', $attachment->mode);
        self::assertSame(['GET', 'GET'], array_map(fn ($request) => $request->method, $transport->requests));

        $transport->queueResponse(new HttpResponse(200, [], json_encode(['data' => $this->resource('ready')])));
        try {
            $client->attachments()->wait('w', 'c', 'a', protectedText: true);
            self::fail('Protected wait accepted a ready record without mode.');
        } catch (ContractCompatibilityException $e) {
            self::assertSame('Protected text attachment acceptance did not confirm mode=protected_text.', $e->getMessage());
        }

        // The default wait keeps the legacy shape: no mode, no claim.
        $transport->queueResponse(new HttpResponse(200, [], json_encode(['data' => $this->resource('ready')])));
        $legacy = $client->attachments()->wait('w', 'c', 'a');
        self::assertNull($legacy->mode);
        self::assertArrayNotHasKey('mode', $legacy->toArray());
    }

    public function test_protected_text_upload_requires_exact_202_acceptance(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'envai-protected-attachment');
        file_put_contents($path, 'synthetic');
        try {
            $transport = new FakeTransport;
            $client = $this->client($transport, ['chat_attachments' => true, 'chat_attachment_protected_text' => true]);
            $transport->queueResponse(new HttpResponse(200, [], json_encode(['data' => $this->protectedResource('pending')])));
            try {
                $client->attachments()->upload('w', 'c', $path, 'non-202-protected-upload', protectedText: true);
                self::fail('Protected upload accepted a non-202 response.');
            } catch (ApiException $e) {
                self::assertSame('Envai API responded with HTTP 200.', $e->getMessage());
                self::assertSame(['GET', 'POST'], array_map(static fn ($request): string => $request->method, $transport->requests));
                self::assertSame(RetrySafety::NeverRetry, $transport->requests[1]->retrySafety);
            }

            $legacyTransport = new FakeTransport;
            $legacyClient = $this->client($legacyTransport);
            $legacyTransport->queueResponse(new HttpResponse(200, [], json_encode(['data' => $this->resource('original-ready')])));
            self::assertSame('ready', $legacyClient->attachments()->upload('w', 'c', $path, 'legacy-200-upload')->lifecycle);
        } finally {
            unlink($path);
        }
    }

    public function test_protected_text_upload_refuses_unrecognized_uri_before_dispatch(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'envai-protected-attachment');
        file_put_contents($path, 'synthetic');
        try {
            // UriResolver treats the /api/v1 suffix of an allowed base
            // URL case-insensitively, so this ordinary configuration
            // reaches ContractTransport with a preserved-case prefix
            // that it does not recognize as the attachment endpoint.
            $transport = new FakeTransport;
            $client = new EnvaiClient(new EnvaiConfig(baseUrl: 'https://envai.example/API/V1', apiKey: new SensitiveString('synthetic')), $transport);
            $transport->queueResponse(new HttpResponse(202, [], json_encode(['data' => $this->protectedResource('pending')])));
            try {
                $client->attachments()->upload('w', 'c', $path, 'unrecognized-protected-upload', protectedText: true);
                self::fail('Protected upload was dispatched to an unrecognized endpoint.');
            } catch (ContractCompatibilityException $e) {
                self::assertSame('Protected text attachment upload requires a recognized chat attachment endpoint; the request was refused before dispatch.', $e->getMessage());
                self::assertCount(0, $transport->requests, 'No multipart bytes or preflight may reach the transport.');
                self::assertSame(1, $transport->queueCount());
            }
        } finally {
            unlink($path);
        }
    }

    public function test_legacy_upload_passes_through_unrecognized_uri(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'envai-attachment');
        file_put_contents($path, 'synthetic');
        try {
            $transport = new FakeTransport;
            $client = new EnvaiClient(new EnvaiConfig(baseUrl: 'https://envai.example/API/V1', apiKey: new SensitiveString('synthetic')), $transport);
            $transport->queueResponse(new HttpResponse(202, [], json_encode(['data' => $this->resource('original-ready')])));

            $attachment = $client->attachments()->upload('w', 'c', $path, 'unrecognized-legacy-upload');

            self::assertSame('ready', $attachment->lifecycle);
            self::assertCount(1, $transport->requests);
            self::assertSame('POST', $transport->requests[0]->method);
            self::assertStringEndsWith('/API/V1/workspaces/w/chats/c/attachments', $transport->requests[0]->uri);
        } finally {
            unlink($path);
        }
    }

    public function test_protected_text_wait_fails_early_on_wrong_mode_during_polling(): void
    {
        foreach (['omitted' => $this->resource('pending'), 'wrong value' => array_merge($this->resource('pending'), ['mode' => 'native'])] as $name => $wrongMode) {
            $transport = new FakeTransport;
            $client = new EnvaiClient(new EnvaiConfig(baseUrl: 'https://envai.example', apiKey: new SensitiveString('synthetic')), $transport);
            $transport->queueResponse(new HttpResponse(200, [], json_encode(['data' => $wrongMode])));
            $transport->queueResponse(new HttpResponse(200, [], json_encode(['data' => $this->protectedResource('ready')])));
            try {
                $client->attachments()->wait('w', 'c', 'a', intervalMilliseconds: 1, protectedText: true);
                self::fail('Protected wait polled past a wrong-mode record: '.$name);
            } catch (ContractCompatibilityException $e) {
                self::assertSame('Protected text attachment acceptance did not confirm mode=protected_text.', $e->getMessage(), $name);
                self::assertCount(1, $transport->requests, 'The wrong-mode record must fail on its first poll: '.$name);
                self::assertSame(1, $transport->queueCount(), 'A later correct record must not be consumed: '.$name);
            }
        }
    }

    public function test_protected_text_wait_requires_ready_and_completed(): void
    {
        $transport = new FakeTransport;
        $client = new EnvaiClient(new EnvaiConfig(baseUrl: 'https://envai.example', apiKey: new SensitiveString('synthetic')), $transport);
        $nativeReady = $this->protectedResource('original-ready');
        $completedNotReady = $this->protectedResource('ready');
        $completedNotReady['lifecycle'] = 'uploaded';
        foreach ([$nativeReady, $completedNotReady, $this->protectedResource('ready')] as $resource) {
            $transport->queueResponse(new HttpResponse(200, [], json_encode(['data' => $resource])));
        }

        $attachment = $client->attachments()->wait('w', 'c', 'a', intervalMilliseconds: 1, protectedText: true);

        self::assertSame('ready', $attachment->lifecycle);
        self::assertSame('completed', $attachment->conversion->status);
        self::assertSame('protected_text', $attachment->mode);
        self::assertCount(3, $transport->requests, 'Neither not_required nor completed without ready may end a protected wait.');
    }

    public function test_protected_text_wait_terminal_failures_are_not_ready(): void
    {
        $transport = new FakeTransport;
        $client = new EnvaiClient(new EnvaiConfig(baseUrl: 'https://envai.example', apiKey: new SensitiveString('synthetic')), $transport);
        $transport->queueResponse(new HttpResponse(200, [], json_encode(['data' => $this->protectedResource('failed')])));
        $failed = $client->attachments()->wait('w', 'c', 'a', intervalMilliseconds: 1, protectedText: true);
        self::assertSame('failed', $failed->conversion->status);
        self::assertNotSame('ready', $failed->lifecycle);
        self::assertSame('protected_text', $failed->mode);

        $deleted = $this->protectedResource('pending');
        $deleted['lifecycle'] = 'deleted';
        $transport->queueResponse(new HttpResponse(200, [], json_encode(['data' => $deleted])));
        $withdrawn = $client->attachments()->wait('w', 'c', 'a', intervalMilliseconds: 1, protectedText: true);
        self::assertSame('deleted', $withdrawn->lifecycle);
        self::assertSame('protected_text', $withdrawn->mode);

        $transport->queueResponse(new HttpResponse(200, [], json_encode(['data' => $this->protectedResource('recoverable')])));
        $transport->queueResponse(new HttpResponse(200, [], json_encode(['data' => $this->protectedResource('ready')])));
        $recovered = $client->attachments()->wait('w', 'c', 'a', intervalMilliseconds: 1, protectedText: true);
        self::assertSame('ready', $recovered->lifecycle);
        self::assertSame('completed', $recovered->conversion->status);
        self::assertCount(4, $transport->requests);
    }

    public function test_chat_attachment_mode_omitted_protected_and_explicit_null_round_trip(): void
    {
        $legacy = ChatAttachment::fromArray($this->resource());
        self::assertNull($legacy->mode);
        self::assertSame($this->resource(), $legacy->toArray());

        $protected = ChatAttachment::fromArray($this->protectedResource());
        self::assertSame('protected_text', $protected->mode);
        self::assertSame($this->protectedResource(), $protected->toArray());
        self::assertArrayNotHasKey('mode', $protected->extra);

        $explicitNull = $this->resource();
        $explicitNull['mode'] = null;
        $nullMode = ChatAttachment::fromArray($explicitNull);
        self::assertNull($nullMode->mode);
        self::assertArrayNotHasKey('mode', $nullMode->toArray());
    }

    public function test_legacy_upload_sends_no_mode_field(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'envai-attachment');
        file_put_contents($path, 'synthetic');
        try {
            $transport = new FakeTransport;
            $client = $this->client($transport);
            $transport->queueResponse(new HttpResponse(202, [], json_encode(['data' => $this->resource('original-ready')])));

            $client->attachments()->upload('w', 'c', $path, 'legacy-upload');

            $request = $transport->requests[1];
            self::assertInstanceOf(MultipartBody::class, $request->body);
            self::assertCount(1, $request->body->parts);
            self::assertInstanceOf(MultipartFile::class, $request->body->parts[0]);
            self::assertStringNotContainsString('name="mode"', $request->body->encode());
        } finally {
            unlink($path);
        }
    }

    public function test_invalid_ids_do_not_reach_transport(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ChatMessageRequest('Read', ['a', 'a']);
    }
}
