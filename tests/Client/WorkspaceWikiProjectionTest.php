<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Tests\Client;

use Digitalygo\Envai\Client\EnvaiClient;
use Digitalygo\Envai\Configuration\EnvaiConfig;
use Digitalygo\Envai\Configuration\SensitiveString;
use Digitalygo\Envai\Http\HttpResponse;
use PHPUnit\Framework\TestCase;

final class WorkspaceWikiProjectionTest extends TestCase
{
    /** @param array<string, mixed> $data */
    private static function client(array $data): EnvaiClient
    {
        $transport = new FakeTransport;
        $transport->queueResponse(new HttpResponse(200, [], json_encode(['data' => $data], JSON_THROW_ON_ERROR)));

        return new EnvaiClient(new EnvaiConfig(baseUrl: 'https://envai.example', apiKey: new SensitiveString('synthetic')), $transport);
    }

    /** @return array<string, mixed> */
    private static function directory(): array
    {
        return ['path' => '/wiki', 'name' => 'wiki', 'type' => 'directory', 'size' => 0, 'modified_at' => null, 'mime_type' => null];
    }

    public function test_managed_entry_and_source_are_typed_on_public_read(): void
    {
        $wiki = ['kind' => 'source', 'id' => 'file_demo', 'status' => 'raw', 'revision' => 1, 'created_at' => '2026-12-01T10:00:00Z'];
        $entry = ['path' => '/wiki/raw/demo.md', 'name' => 'demo.md', 'type' => 'file', 'size' => 4, 'modified_at' => null, 'mime_type' => 'text/markdown', 'wiki' => $wiki];
        $source = [
            'id' => 'file_demo', 'file_id' => 'file_demo', 'kind' => 'source', 'name' => 'demo.md', 'original_name' => 'demo.md', 'path' => null,
            'canonical_raw_path' => null, 'mime_type' => 'text/markdown', 'byte_size' => 4, 'lifecycle' => 'uploaded', 'status' => 'uploaded',
            'source_revision' => 0, 'revision' => 0, 'conversion' => ['status' => 'queued'], 'indexing' => ['status' => 'pending_conversion'],
            'error_code' => null, 'recoverable' => false, 'created_at' => null, 'updated_at' => null,
        ];
        $data = self::directory() + ['entries' => [$entry], 'wiki_sources' => [$source]];
        $result = self::client($data)->workspaceFiles()->readOrList('wsp_01j5abcdefghjkmnpqrstvwxyz', '/wiki');

        self::assertNotNull($result->entries);
        self::assertNotNull($result->entries[0]->wiki);
        self::assertSame('raw', $result->entries[0]->wiki->status);
        self::assertSame(1, $result->entries[0]->wiki->revision);
        self::assertSame($wiki, $result->entries[0]->extra['wiki']);
        self::assertNotNull($result->wikiSources);
        self::assertSame('file_demo', $result->wikiSources[0]->fileId);
        self::assertSame('queued', $result->wikiSources[0]->conversion->status);
        self::assertNull($result->wikiSources[0]->path);
        self::assertSame([$source], $result->extra['wiki_sources']);
        self::assertEquals($data, $result->toArray());

        $file = self::client($entry)->workspaceFiles()->readOrList('wsp_01j5abcdefghjkmnpqrstvwxyz', '/wiki/raw/demo.md');
        self::assertSame('file_demo', $file->wiki?->id);
        self::assertEquals($entry, $file->toArray());
    }

    public function test_projection_distinguishes_omitted_and_empty_sources(): void
    {
        $client = self::client(self::directory());
        $result = $client->workspaceFiles()->readOrList('wsp_01j5abcdefghjkmnpqrstvwxyz');
        self::assertNull($result->wiki);
        self::assertNull($result->wikiSources);
        self::assertArrayNotHasKey('wiki_sources', $result->toArray());

        $client = self::client(self::directory() + ['wiki_sources' => []]);
        $result = $client->workspaceFiles()->readOrList('wsp_01j5abcdefghjkmnpqrstvwxyz');
        self::assertSame([], $result->wikiSources);
        self::assertSame([], $result->toArray()['wiki_sources']);
    }
}
