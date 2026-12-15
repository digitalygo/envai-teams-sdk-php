<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Tests\Client;

use Digitalygo\Envai\Client\EnvaiClient;
use Digitalygo\Envai\Configuration\EnvaiConfig;
use Digitalygo\Envai\Configuration\SensitiveString;
use Digitalygo\Envai\Http\HttpResponse;
use Digitalygo\Envai\Models\Image\ProviderWebhookPayload;
use Digitalygo\Envai\Models\Json\JsonObject;
use PHPUnit\Framework\TestCase;

/**
 * The pinned provider webhook contract exposes eight optional provider
 * signature headers next to the optional callback token query parameter.
 * They are forwarded verbatim, never synthesized, and the endpoint stays
 * unauthenticated.
 */
final class ProviderWebhookHeadersTest extends TestCase
{
    private static function client(FakeTransport $transport): EnvaiClient
    {
        return new EnvaiClient(new EnvaiConfig('https://envai.example', new SensitiveString('synthetic')), $transport);
    }

    private static function payload(): ProviderWebhookPayload
    {
        return new ProviderWebhookPayload(new JsonObject(['id' => 'job-1', 'status' => 'processing']));
    }

    private static function ok(): HttpResponse
    {
        return new HttpResponse(200, ['content-type' => ['application/json']], '{"status":"ok"}');
    }

    public function test_without_headers_only_the_optional_callback_token_is_sent(): void
    {
        $transport = new FakeTransport;
        $transport->queueResponse(self::ok());

        self::client($transport)->images()->submitProviderWebhook('replicate', self::payload());

        $request = $transport->requests[0];
        self::assertArrayNotHasKey('authorization', $request->headers);
        foreach (['webhook-id', 'webhook-timestamp', 'webhook-signature', 'x-fal-webhook-request-id', 'x-fal-webhook-user-id', 'x-fal-webhook-timestamp', 'x-fal-webhook-signature', 'x-bfl-signature'] as $header) {
            self::assertArrayNotHasKey($header, $request->headers, $header);
        }
    }

    public function test_every_optional_provider_signature_header_is_forwarded_verbatim(): void
    {
        $transport = new FakeTransport;
        $transport->queueResponse(self::ok());

        self::client($transport)->images()->submitProviderWebhook(
            'fal',
            self::payload(),
            '0192f3a4-6b1c',
            'msg_01j5abcdefghjkmnpqrstvwxyz',
            '1786320000',
            'v1,abc123def456ghi789',
            'req_01j5abcdefghjkmnpqrstvwxyz',
            'usr_01j5abcdefghjkmnpqrstvwxyz',
            '1786320001',
            'abc123def456',
            'abc123def456',
        );

        $request = $transport->requests[0];
        self::assertSame(['msg_01j5abcdefghjkmnpqrstvwxyz'], $request->headers['webhook-id']);
        self::assertSame(['1786320000'], $request->headers['webhook-timestamp']);
        self::assertSame(['v1,abc123def456ghi789'], $request->headers['webhook-signature']);
        self::assertSame(['req_01j5abcdefghjkmnpqrstvwxyz'], $request->headers['x-fal-webhook-request-id']);
        self::assertSame(['usr_01j5abcdefghjkmnpqrstvwxyz'], $request->headers['x-fal-webhook-user-id']);
        self::assertSame(['1786320001'], $request->headers['x-fal-webhook-timestamp']);
        self::assertSame(['abc123def456'], $request->headers['x-fal-webhook-signature']);
        self::assertSame(['abc123def456'], $request->headers['x-bfl-signature']);
        self::assertArrayNotHasKey('authorization', $request->headers);
        parse_str((string) parse_url($request->uri, PHP_URL_QUERY), $query);
        self::assertSame('0192f3a4-6b1c', $query['callback_token'] ?? null);
    }

    public function test_header_injection_is_rejected_before_any_request(): void
    {
        $transport = new FakeTransport;

        $this->expectException(\InvalidArgumentException::class);
        try {
            self::client($transport)->images()->submitProviderWebhook('fal', self::payload(), null, "id\r\nX-Injected: 1");
        } finally {
            self::assertSame([], $transport->requests);
        }
    }
}
