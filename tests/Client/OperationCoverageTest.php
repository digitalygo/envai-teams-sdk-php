<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Tests\Client;

use Digitalygo\Envai\Client\EnvaiClient;
use Digitalygo\Envai\Client\OperationInventory;
use Digitalygo\Envai\Configuration\EnvaiConfig;
use Digitalygo\Envai\Configuration\SensitiveString;
use Digitalygo\Envai\Http\HttpResponse;
use Digitalygo\Envai\Models\ApiKey\ApiKeyCreateRequest;
use Digitalygo\Envai\Models\Image\ProviderWebhookPayload;
use Digitalygo\Envai\Models\Json\JsonObject;
use PHPUnit\Framework\TestCase;

/**
 * Verifies the explicit public operation surface against the shared
 * operation inventory of the pinned server: 93 ids, the three session-only
 * stubs that must fail locally without any wire, and the credential
 * exclusions of the operations that are not reachable with a project api
 * key.
 */
final class OperationCoverageTest extends TestCase
{
    private const INVENTORY_PATH = __DIR__.'/../fixtures/parity/operations.json';

    private const INVENTORY_SHA256 = '0124990525820cb4c4e0c168d7555ea83549c7f68cea8384c61b1d7ebcde532d';

    /** @return array<string, mixed> */
    private static function inventory(): array
    {
        return json_decode((string) file_get_contents(self::INVENTORY_PATH), true, 512, JSON_THROW_ON_ERROR);
    }

    private static function client(FakeTransport $transport): EnvaiClient
    {
        return new EnvaiClient(new EnvaiConfig('https://envai.example', new SensitiveString('synthetic')), $transport);
    }

    public function test_shared_inventory_is_byte_exact_and_matches_the_sdk_subset(): void
    {
        self::assertSame(self::INVENTORY_SHA256, hash_file('sha256', self::INVENTORY_PATH));
        $inventory = self::inventory();
        self::assertSame(93, $inventory['summary']['total_operations']);
        self::assertSame(90, $inventory['summary']['wire_operations']);
        self::assertSame(['createApiKey', 'listApiKeys', 'deleteApiKey'], $inventory['summary']['no_wire_stubs']);

        $expected = [];
        foreach ($inventory['operations'] as $operation) {
            $expected[$operation['id']] = ['method' => $operation['method'], 'path' => $operation['path']];
        }
        $expected['recoverProtectedContext'] = ['method' => 'GET', 'path' => '/atp/v3/chats/{chat_id}/protected-context'];
        $actual = OperationInventory::OPERATIONS;
        ksort($expected);
        ksort($actual);
        self::assertSame($expected, $actual);
    }

    public function test_auth_classes_are_the_pinned_ones(): void
    {
        $classes = [];
        foreach (self::inventory()['operations'] as $operation) {
            $classes[$operation['id']] = $operation['auth']['class'];
        }
        self::assertSame('session_only_no_wire_stub', $classes['createApiKey']);
        self::assertSame('session_only_no_wire_stub', $classes['listApiKeys']);
        self::assertSame('session_only_no_wire_stub', $classes['deleteApiKey']);
        self::assertSame('public', $classes['healthCheck']);
        self::assertSame('public', $classes['getJwks']);
        self::assertSame('public', $classes['getWikiWebhookJwks']);
        self::assertSame('signed_url', $classes['downloadArtifact']);
        self::assertSame('provider_callback', $classes['handleProviderWebhook']);
        self::assertSame('local_environment_only', $classes['testGenerateImage']);
        self::assertCount(84, array_filter($classes, static fn (string $class): bool => $class === 'project_api_key'));
    }

    public function test_session_only_api_key_operations_fail_locally_without_any_wire(): void
    {
        $transport = new FakeTransport;
        $client = self::client($transport);

        foreach ([
            fn () => $client->apiKeys()->create(new ApiKeyCreateRequest('parity-stub-key')),
            fn () => $client->apiKeys()->list(),
            fn () => $client->apiKeys()->delete('key_01j5abcdefghjkmnpqrstvwxyz'),
        ] as $call) {
            try {
                $call();
                self::fail('A session-only API key operation was accepted.');
            } catch (\LogicException) {
                self::assertSame([], $transport->requests);
                self::assertSame([], $transport->streamRequests);
            }
        }
    }

    public function test_operations_outside_project_key_auth_send_no_bearer(): void
    {
        $transport = new FakeTransport;
        $client = self::client($transport);

        $transport->queueResponse(new HttpResponse(200, [], '{"data":{"status":"up"}}'));
        $client->capabilities()->healthCheck();
        $transport->queueResponse(new HttpResponse(200, [], '{"keys":[]}'));
        $client->capabilities()->jwks();
        $transport->queueResponse(new HttpResponse(200, [], '{"keys":[]}'));
        $client->capabilities()->wikiWebhookJwks();
        $transport->queueResponse(new HttpResponse(200, [], '{"status":"ok"}'));
        $client->images()->submitProviderWebhook('replicate', new ProviderWebhookPayload(new JsonObject(['id' => 'job-1'])));
        $transport->queueResponse(new HttpResponse(200, [], 'binary'));
        $client->images()->downloadArtifact('path', 'signature', 1786320000);

        self::assertCount(5, $transport->requests);
        foreach ($transport->requests as $request) {
            self::assertArrayNotHasKey('authorization', $request->headers, $request->uri);
        }
    }

    public function test_project_key_operations_send_the_bearer_credential(): void
    {
        $transport = new FakeTransport;
        $client = self::client($transport);

        $transport->queueResponse(new HttpResponse(200, ['x-envai-contract-version' => ['3']], json_encode([
            'protocol_version' => 3,
            'contract_version' => 3,
            'supported_contract_versions' => [2, 3],
            'legacy_v2_mode' => 'historical_reads_replay_only',
            'families' => ['turn'],
            'event_types' => ['ping'],
            'tool_kinds' => ['server'],
            'features' => [],
        ])));
        $client->capabilities()->getCapabilities();

        self::assertSame(['Bearer synthetic'], $transport->requests[0]->headers['authorization']);
    }
}
