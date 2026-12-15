<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Tests\Http\Curl;

use Digitalygo\Envai\Exceptions\TransportException;
use Digitalygo\Envai\Http\Curl\CurlTransport;
use Digitalygo\Envai\Http\DeadlineCancellationToken;
use Digitalygo\Envai\Http\StreamRequest;

/**
 * A streaming HTTP failure keeps the status and, at most, the pinned error
 * identities of the contract. The drained error body and the returned
 * headers are used for that local classification only: neither reaches the
 * caller, neither in the message nor in the exception context.
 */
final class CurlStreamErrorIdentitiesTest extends CurlFunctionalTestCase
{
    private const SECRET = 'SECRET-RETURNED-VALUE';

    /**
     * @param  array<string, string>  $headers
     */
    private function rejectedStream(int $status, string $body, array $headers = []): TransportException
    {
        $caught = null;
        $lines = '';
        foreach ($headers as $name => $value) {
            $lines .= $name.': '.$value."\r\n";
        }

        $this->withServer(
            function (string $request, TestHttpServer $server) use ($status, $body, $lines): array {
                $server->respond(sprintf(
                    "HTTP/1.1 %d Rejected\r\nContent-Type: application/json\r\n%sContent-Length: %d\r\n\r\n%s",
                    $status,
                    $lines,
                    strlen($body),
                    $body,
                ));

                return [];
            },
            function (string $baseUrl) use (&$caught): void {
                try {
                    (new CurlTransport)->open(new StreamRequest(
                        $baseUrl.'/events?after=0',
                        ['Accept' => 'text/event-stream'],
                        streamTimeoutSeconds: 10,
                    ));
                } catch (TransportException $exception) {
                    $caught = $exception;
                }
            },
        );

        self::assertInstanceOf(TransportException::class, $caught);

        return $caught;
    }

    public function test_pinned_identities_are_the_only_retained_error_values(): void
    {
        $body = (string) json_encode(['error' => [
            'type' => 'not_found',
            'code' => 'not_found',
            'message' => self::SECRET,
            'details' => ['leak' => self::SECRET],
        ], 'leak' => self::SECRET]);

        $exception = $this->rejectedStream(404, $body, ['X-Request-Id' => self::SECRET, 'Set-Cookie' => self::SECRET]);

        self::assertSame(['http_status' => 404, 'error_code' => 'not_found', 'error_type' => 'not_found'], $exception->context());
        self::assertStringContainsString('/events', $exception->getMessage());
        self::assertStringContainsString('returned HTTP 404.', $exception->getMessage());
        self::assertStringNotContainsString('after=0', $exception->getMessage());
        self::assertStringNotContainsString(self::SECRET, $exception->getMessage());
        self::assertStringNotContainsString(self::SECRET, (string) json_encode($exception->context()));
        self::assertNull($exception->getPrevious());
    }

    public function test_arbitrary_envelope_values_yield_no_identity(): void
    {
        $body = (string) json_encode(['error' => [
            'type' => 'arbitrary_type',
            'code' => 'arbitrary_code',
            'message' => self::SECRET,
        ]]);

        $exception = $this->rejectedStream(404, $body);

        self::assertSame(['http_status' => 404], $exception->context());
        self::assertStringNotContainsString(self::SECRET, $exception->getMessage());
        self::assertStringNotContainsString(self::SECRET, (string) json_encode($exception->context()));
    }

    public function test_malformed_and_truncated_envelopes_yield_no_identity(): void
    {
        foreach (['not json at all', '{"error":{"type":"not_found","code":"not_found"', '[]', '{"error":"not_found"}'] as $body) {
            $exception = $this->rejectedStream(404, $body);

            self::assertSame(['http_status' => 404], $exception->context());
        }
    }

    public function test_an_oversized_error_body_is_bounded_and_never_retained(): void
    {
        $body = (string) json_encode(['error' => [
            'type' => 'not_found',
            'code' => 'not_found',
            'message' => str_repeat(self::SECRET, 16384),
        ]]);
        self::assertGreaterThan(64 * 1024, strlen($body));

        $exception = $this->rejectedStream(404, $body);

        self::assertSame(['http_status' => 404], $exception->context());
        self::assertStringNotContainsString(self::SECRET, $exception->getMessage());
        self::assertStringNotContainsString(self::SECRET, (string) json_encode($exception->context()));
    }

    /**
     * A rejected stream whose error answer announces more than it sends and
     * then stalls must never delay the rejection, and must never classify
     * from the incomplete prefix it did send. The request carries no stream
     * deadline on purpose: the rejection may not depend on one.
     */
    public function test_a_stalled_incomplete_error_answer_is_rejected_promptly_without_identity(): void
    {
        $envelope = (string) json_encode(['error' => [
            'type' => 'not_found',
            'code' => 'not_found',
            'message' => self::SECRET,
        ]]);

        $caught = null;
        $elapsed = null;

        $this->withServer(
            function (string $request, TestHttpServer $server) use ($envelope): array {
                $server->respond(sprintf(
                    "HTTP/1.1 404 Rejected\r\nContent-Type: application/json\r\nContent-Length: %d\r\n\r\n%s",
                    strlen($envelope) + 4096,
                    $envelope,
                ));
                $server->waitForClientClose(10);

                return [];
            },
            function (string $baseUrl) use (&$caught, &$elapsed): void {
                $started = microtime(true);

                try {
                    (new CurlTransport)->open(new StreamRequest(
                        $baseUrl.'/events?after=0',
                        ['Accept' => 'text/event-stream'],
                    ));
                } catch (TransportException $exception) {
                    $caught = $exception;
                } finally {
                    $elapsed = microtime(true) - $started;
                }
            },
        );

        self::assertInstanceOf(TransportException::class, $caught);
        self::assertSame(['http_status' => 404], $caught->context());
        self::assertStringContainsString('returned HTTP 404.', $caught->getMessage());
        self::assertStringNotContainsString(self::SECRET, $caught->getMessage());
        self::assertStringNotContainsString(self::SECRET, (string) json_encode($caught->context()));
        self::assertNotNull($elapsed);
        self::assertLessThan(5.0, $elapsed);
    }

    /**
     * The bounded drain never outlives what is left of a caller deadline:
     * the rejection arrives well before the token expires.
     */
    public function test_the_error_drain_never_outlives_a_caller_deadline(): void
    {
        $caught = null;
        $elapsed = null;

        $this->withServer(
            function (string $request, TestHttpServer $server): array {
                $server->respond(
                    "HTTP/1.1 404 Rejected\r\nContent-Type: application/json\r\nContent-Length: 4096\r\n\r\n{\"error\":{\"type\":\"not_found\"",
                );
                $server->waitForClientClose(10);

                return [];
            },
            function (string $baseUrl) use (&$caught, &$elapsed): void {
                $started = microtime(true);

                try {
                    (new CurlTransport)->open(new StreamRequest(
                        $baseUrl.'/events?after=0',
                        ['Accept' => 'text/event-stream'],
                        cancellationToken: new DeadlineCancellationToken(3),
                    ));
                } catch (TransportException $exception) {
                    $caught = $exception;
                } finally {
                    $elapsed = microtime(true) - $started;
                }
            },
        );

        self::assertInstanceOf(TransportException::class, $caught);
        self::assertSame(['http_status' => 404], $caught->context());
        self::assertNotNull($elapsed);
        self::assertLessThan(2.5, $elapsed);
    }

    public function test_the_pinned_attachments_unavailable_identity_is_kept_on_426(): void
    {
        $body = (string) json_encode(['error' => [
            'type' => 'chat_attachments_unavailable',
            'code' => 'chat_attachments_unavailable',
            'message' => self::SECRET,
        ]]);

        $exception = $this->rejectedStream(426, $body);

        self::assertSame([
            'http_status' => 426,
            'error_code' => 'chat_attachments_unavailable',
            'error_type' => 'chat_attachments_unavailable',
        ], $exception->context());
        self::assertStringNotContainsString(self::SECRET, $exception->getMessage());
    }
}
