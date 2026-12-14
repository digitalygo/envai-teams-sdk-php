<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Tests\Http\Client;

use Digitalygo\Envai\Client\EnvaiClient;
use Digitalygo\Envai\Configuration\EnvaiConfig;
use Digitalygo\Envai\Configuration\SensitiveString;
use Digitalygo\Envai\Exceptions\ContractCompatibilityException;
use Digitalygo\Envai\Http\HttpResponse;
use Digitalygo\Envai\Models\Chat\ChatAttachment;
use Digitalygo\Envai\Tests\Wiki\ContractTestTransport;
use PHPUnit\Framework\TestCase;

/**
 * The negotiated acknowledgments of the pinned server are mandatory on every
 * successful answer of a negotiated route, reads included.
 *
 * The scripted transport serves its responses verbatim: it never adds,
 * mirrors or removes an acknowledgment, so a missing header is a real
 * missing header.
 */
final class NegotiatedAcknowledgmentTest extends TestCase
{
    private const CHAT = 'cht_01j5abcdefghjkmnpqrstvwxyz';

    private const TASK = 'cmpl_01j5abcdefghjkmnpqrstvwxy2';

    /** @param list<string> $features */
    private function client(ContractTestTransport $transport, bool $nativeTasks = false): EnvaiClient
    {
        return new EnvaiClient(new EnvaiConfig(
            baseUrl: 'https://envai.example',
            apiKey: new SensitiveString('synthetic'),
            contractVersion: 3,
            nativeTasks: $nativeTasks,
        ), $transport);
    }

    /** @param list<string> $features */
    private function capabilities(array $features, bool $extension): HttpResponse
    {
        $headers = ['X-Envai-Contract-Version' => '3'];
        if ($extension) {
            $headers['X-Envai-Extensions'] = 'native-tasks-v1';
        }

        return new HttpResponse(200, $headers, (string) json_encode([
            'protocol_version' => 3,
            'contract_version' => 3,
            'supported_contract_versions' => [2, 3],
            'legacy_v2_mode' => 'historical_reads_replay_only',
            'families' => [],
            'event_types' => [],
            'tool_kinds' => [],
            'features' => $features,
        ]));
    }

    private function task(bool $extension): HttpResponse
    {
        $headers = ['X-Envai-Contract-Version' => '3'];
        if ($extension) {
            $headers['X-Envai-Extensions'] = 'native-tasks-v1';
        }

        return new HttpResponse(200, $headers, (string) json_encode([
            'task_id' => self::TASK,
            'origin_turn_id' => '',
            'target_chat_id' => self::CHAT,
            'status' => 'running',
        ]));
    }

    private function attachment(bool $contractAck): HttpResponse
    {
        $resource = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/fixtures/chat-attachments/ready.json'), true)['data'];

        return new HttpResponse(202, $contractAck ? ['X-Envai-Contract-Version' => '3'] : [], (string) json_encode(['data' => $resource]));
    }

    public function test_opted_in_capability_read_requires_the_native_acknowledgment(): void
    {
        $transport = new ContractTestTransport;
        $transport->responses = [$this->capabilities(['detached_background'], false)];

        $this->expectException(ContractCompatibilityException::class);
        $this->client($transport, nativeTasks: true)->capabilities()->getCapabilities();
    }

    public function test_opted_in_capability_read_with_the_native_acknowledgment_succeeds(): void
    {
        $transport = new ContractTestTransport;
        $transport->responses = [$this->capabilities(['detached_background'], true)];

        $capabilities = $this->client($transport, nativeTasks: true)->capabilities()->getCapabilities();

        self::assertSame(3, $capabilities->protocolVersion);
        self::assertCount(1, $transport->requests);
        self::assertSame(['native-tasks-v1'], $transport->requests[0]->headers['x-envai-extensions']);
    }

    public function test_opted_in_task_read_requires_the_native_acknowledgment(): void
    {
        $transport = new ContractTestTransport;
        $transport->responses = [
            $this->capabilities(['detached_background', 'independent_jobs'], true),
            $this->task(false),
        ];

        $this->expectException(ContractCompatibilityException::class);
        $this->client($transport, nativeTasks: true)->chats()->getTask(self::CHAT, self::TASK);
    }

    public function test_opted_in_task_read_with_the_native_acknowledgment_succeeds(): void
    {
        $transport = new ContractTestTransport;
        $transport->responses = [
            $this->capabilities(['detached_background', 'independent_jobs'], true),
            $this->task(true),
        ];

        $snapshot = $this->client($transport, nativeTasks: true)->chats()->getTask(self::CHAT, self::TASK);

        self::assertSame(self::TASK, $snapshot->taskId);
        self::assertCount(2, $transport->requests);
    }

    public function test_attachment_success_requires_the_contract_acknowledgment(): void
    {
        $transport = new ContractTestTransport;
        $transport->responses = [
            $this->capabilities(['chat_attachments', 'chat_attachment_originals'], false),
            $this->attachment(false),
        ];
        $path = tempnam(sys_get_temp_dir(), 'envai-ack-');
        self::assertIsString($path);
        file_put_contents($path, 'synthetic');

        try {
            $this->client($transport)->attachments()->upload('wsp_1', self::CHAT, $path, 'idem-ack');
            self::fail('An attachment answer without the contract acknowledgment was accepted.');
        } catch (ContractCompatibilityException) {
            self::assertCount(2, $transport->requests);
        } finally {
            @unlink($path);
        }
    }

    public function test_attachment_success_with_the_contract_acknowledgment_succeeds(): void
    {
        $transport = new ContractTestTransport;
        $transport->responses = [
            $this->capabilities(['chat_attachments', 'chat_attachment_originals'], false),
            $this->attachment(true),
        ];
        $path = tempnam(sys_get_temp_dir(), 'envai-ack-');
        self::assertIsString($path);
        file_put_contents($path, 'synthetic');

        try {
            $attachment = $this->client($transport)->attachments()->upload('wsp_1', self::CHAT, $path, 'idem-ack');
            self::assertInstanceOf(ChatAttachment::class, $attachment);
        } finally {
            @unlink($path);
        }
    }
}
