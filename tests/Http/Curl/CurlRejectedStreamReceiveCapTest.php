<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Tests\Http\Curl;

use Digitalygo\Envai\Exceptions\TransportException;
use Digitalygo\Envai\Http\Curl\CurlEventStreamConnection;
use Digitalygo\Envai\Http\Curl\CurlOptionsBuilder;
use Digitalygo\Envai\Http\Curl\CurlTransport;
use Digitalygo\Envai\Http\StreamRequest;

/**
 * A rejected stream answer is received under a strict cap.
 *
 * The cap is enforced in the receive callback itself as soon as the response
 * status is an error, so an errored answer can never be buffered beyond it.
 * An answer that crosses the cap is never truncated and classified: the drain
 * yields nothing. A complete answer within the cap is still drained, and a
 * successful stream is never capped.
 */
final class CurlRejectedStreamReceiveCapTest extends CurlFunctionalTestCase
{
    private const CAP = 64 * 1024;

    private const SECRET = 'SECRET-RETURNED-VALUE';

    private function envelope(): string
    {
        return (string) json_encode(['error' => [
            'type' => 'not_found',
            'code' => 'not_found',
            'message' => self::SECRET,
        ]]);
    }

    /** Writes a raw answer in bounded chunks so a large body is never lost. */
    private function respondInChunks(TestHttpServer $server, string $head, string $body): void
    {
        $server->respond($head);
        for ($offset = 0; $offset < strlen($body); $offset += 32 * 1024) {
            $server->respond(substr($body, $offset, 32 * 1024));
        }
    }

    private function connection(string $baseUrl): CurlEventStreamConnection
    {
        $request = new StreamRequest($baseUrl.'/events?after=0', ['Accept' => 'text/event-stream'], streamTimeoutSeconds: 10);
        $easy = curl_init($request->uri);
        self::assertNotFalse($easy);
        $multi = curl_multi_init();
        self::assertNotFalse($multi);
        curl_multi_add_handle($multi, $easy);

        return new CurlEventStreamConnection($easy, $multi, $request, CurlOptionsBuilder::forStream($request));
    }

    public function test_an_errored_answer_is_never_received_beyond_the_cap(): void
    {
        $body = $this->envelope().str_repeat('A', 512 * 1024);

        $this->withServer(
            function (string $request, TestHttpServer $server) use ($body): array {
                $this->respondInChunks($server, sprintf(
                    "HTTP/1.1 404 Rejected\r\nContent-Type: application/json\r\nContent-Length: %d\r\n\r\n",
                    strlen($body),
                ), $body);
                $server->waitForClientClose(10);

                return ['body_bytes' => strlen($body)];
            },
            function (string $baseUrl): void {
                $connection = $this->connection($baseUrl);
                $connection->limitRejectedBody(self::CAP);

                try {
                    $connection->awaitHeaders();
                    $this->assertSame(404, $connection->statusCode());
                    $this->assertNull($connection->drainBody(self::CAP, 1.0), 'An incomplete answer was handed out.');
                    $this->assertLessThanOrEqual(self::CAP, $connection->receivedBytes(), 'The receive buffer crossed the cap.');
                } finally {
                    $connection->close();
                }
            },
        );
    }

    public function test_a_complete_answer_within_the_cap_is_still_drained(): void
    {
        $body = $this->envelope();
        self::assertLessThan(self::CAP, strlen($body));

        $this->withServer(
            function (string $request, TestHttpServer $server) use ($body): array {
                $server->respond(sprintf(
                    "HTTP/1.1 404 Rejected\r\nContent-Type: application/json\r\nContent-Length: %d\r\n\r\n%s",
                    strlen($body),
                    $body,
                ));

                return [];
            },
            function (string $baseUrl) use ($body): void {
                $connection = $this->connection($baseUrl);
                $connection->limitRejectedBody(self::CAP);

                try {
                    $connection->awaitHeaders();
                    $this->assertSame($body, $connection->drainBody(self::CAP, 1.0));
                    $this->assertSame(strlen($body), $connection->receivedBytes());
                } finally {
                    $connection->close();
                }
            },
        );
    }

    /**
     * The prefix of an oversized answer carries a complete pinned envelope.
     * It must still never be classified: the answer was not complete.
     */
    public function test_an_oversized_answer_is_never_classified_from_its_prefix(): void
    {
        $body = $this->envelope().str_repeat('A', 512 * 1024);
        $caught = null;

        $this->withServer(
            function (string $request, TestHttpServer $server) use ($body): array {
                $this->respondInChunks($server, sprintf(
                    "HTTP/1.1 404 Rejected\r\nContent-Type: application/json\r\nContent-Length: %d\r\n\r\n",
                    strlen($body),
                ), $body);
                $server->waitForClientClose(10);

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
        self::assertSame(['http_status' => 404], $caught->context());
        self::assertStringNotContainsString(self::SECRET, $caught->getMessage());
    }

    public function test_a_successful_stream_is_not_capped(): void
    {
        $frame = 'data: '.str_repeat('x', 1024)."\n\n";
        $frames = str_repeat($frame, 200);
        self::assertGreaterThan(self::CAP, strlen($frames));

        $this->withServer(
            function (string $request, TestHttpServer $server) use ($frames): array {
                $server->respond("HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\n\r\n");
                $this->respondInChunks($server, '', $frames);

                return ['frame_bytes' => strlen($frames)];
            },
            function (string $baseUrl) use ($frames): void {
                $connection = (new CurlTransport)->open(new StreamRequest(
                    $baseUrl.'/events',
                    ['Accept' => 'text/event-stream'],
                    streamTimeoutSeconds: 10,
                ));

                try {
                    $received = '';
                    while (($chunk = $connection->read()) !== null) {
                        $received .= $chunk;
                    }
                    $this->assertSame($frames, $received);
                } finally {
                    $connection->close();
                }
            },
        );
    }

    /**
     * The final status line may carry a colon in its reason phrase and may
     * follow an interim (1xx) block. The interim status must never persist:
     * the final answer is rejected, so the receive cap still applies before
     * a byte is buffered.
     */
    public function test_a_rejected_answer_after_an_interim_block_is_still_capped(): void
    {
        $body = $this->envelope().str_repeat('A', 512 * 1024);

        $this->withServer(
            function (string $request, TestHttpServer $server) use ($body): array {
                $server->respond("HTTP/1.1 100 Continue\r\nX-Interim: interim\r\n\r\n");
                $this->respondInChunks($server, sprintf(
                    "HTTP/1.1 426 Upgrade Required: chat_attachments_unavailable\r\nContent-Type: application/json\r\nContent-Length: %d\r\n\r\n",
                    strlen($body),
                ), $body);
                $server->waitForClientClose(10);

                return ['body_bytes' => strlen($body)];
            },
            function (string $baseUrl): void {
                $connection = $this->connection($baseUrl);
                $connection->limitRejectedBody(self::CAP);

                try {
                    $connection->awaitHeaders();
                    $this->assertSame(426, $connection->statusCode());
                    $this->assertSame(['application/json'], $connection->headers()['content-type']);
                    $this->assertNull($connection->drainBody(self::CAP, 1.0), 'An incomplete answer was handed out.');
                    $this->assertLessThanOrEqual(self::CAP, $connection->receivedBytes(), 'The receive buffer crossed the cap.');
                } finally {
                    $connection->close();
                }
            },
        );
    }

    /**
     * The tokens of the final status line may be separated by a tab. cURL
     * reports the rejected status of the transfer, so the cap follows that
     * authoritative status: it never depends on the collected header block,
     * whose state may still be uncertain while the final block is read.
     */
    public function test_a_rejected_answer_with_a_tab_separated_status_line_is_still_capped(): void
    {
        $body = $this->envelope().str_repeat('A', 512 * 1024);

        $this->withServer(
            function (string $request, TestHttpServer $server) use ($body): array {
                $server->respond("HTTP/1.1 100 Continue\r\nX-Interim: interim\r\n\r\n");
                $this->respondInChunks($server, sprintf(
                    "HTTP/1.1\t426 Upgrade Required\r\nContent-Type: application/json\r\nContent-Length: %d\r\n\r\n",
                    strlen($body),
                ), $body);
                $server->waitForClientClose(10);

                return ['body_bytes' => strlen($body)];
            },
            function (string $baseUrl): void {
                $connection = $this->connection($baseUrl);
                $connection->limitRejectedBody(self::CAP);

                try {
                    $connection->awaitHeaders();
                    $this->assertSame(426, $connection->statusCode());
                    $this->assertNull($connection->drainBody(self::CAP, 1.0), 'An incomplete answer was handed out.');
                    $this->assertLessThanOrEqual(self::CAP, $connection->receivedBytes(), 'The receive buffer crossed the cap.');
                } finally {
                    $connection->close();
                }
            },
        );
    }

    /**
     * The same tab-separated final status line whose reason phrase carries a
     * colon: the final block is its own block, so the interim block never
     * persists and the rejected answer is bounded before a byte is buffered.
     */
    public function test_a_rejected_answer_with_a_tab_separated_status_line_and_a_colon_reason_is_still_capped(): void
    {
        $body = $this->envelope().str_repeat('A', 512 * 1024);

        $this->withServer(
            function (string $request, TestHttpServer $server) use ($body): array {
                $server->respond("HTTP/1.1 100 Continue\r\nX-Interim: interim\r\n\r\n");
                $this->respondInChunks($server, sprintf(
                    "HTTP/1.1\t426 Upgrade Required: chat_attachments_unavailable\r\nContent-Type: application/json\r\nContent-Length: %d\r\n\r\n",
                    strlen($body),
                ), $body);
                $server->waitForClientClose(10);

                return ['body_bytes' => strlen($body)];
            },
            function (string $baseUrl): void {
                $connection = $this->connection($baseUrl);
                $connection->limitRejectedBody(self::CAP);

                try {
                    $connection->awaitHeaders();
                    $this->assertSame(426, $connection->statusCode());
                    $this->assertSame(['application/json'], $connection->headers()['content-type']);
                    $this->assertNull($connection->drainBody(self::CAP, 1.0), 'An incomplete answer was handed out.');
                    $this->assertLessThanOrEqual(self::CAP, $connection->receivedBytes(), 'The receive buffer crossed the cap.');
                } finally {
                    $connection->close();
                }
            },
        );
    }

    /**
     * The cap follows the authoritative status of the transfer: an answer
     * cURL reports as successful is never capped, even when the collected
     * header block holds a line that reads like a rejected status line.
     */
    public function test_an_answer_the_transfer_reports_as_successful_is_never_capped(): void
    {
        $frame = 'data: '.str_repeat('x', 1024)."\n\n";
        $frames = str_repeat($frame, 200);
        self::assertGreaterThan(self::CAP, strlen($frames));

        $this->withServer(
            function (string $request, TestHttpServer $server) use ($frames): array {
                $server->respond("HTTP/1.1 100 Continue\r\nX-Interim: interim\r\n\r\n");
                $this->respondInChunks($server, "http/1.1 426 Upgrade Required\r\nContent-Type: text/event-stream\r\n\r\n", $frames);

                return ['frame_bytes' => strlen($frames)];
            },
            function (string $baseUrl) use ($frames): void {
                $connection = $this->connection($baseUrl);
                $connection->limitRejectedBody(self::CAP);

                try {
                    $connection->awaitHeaders();
                    $this->assertSame(200, $connection->statusCode());

                    $received = '';
                    while (($chunk = $connection->read()) !== null) {
                        $received .= $chunk;
                    }

                    $this->assertSame($frames, $received, 'A successful stream was capped.');
                    $this->assertSame(strlen($frames), $connection->receivedBytes());
                } finally {
                    $connection->close();
                }
            },
        );
    }

    public function test_a_rejected_cap_must_be_positive(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->connection('http://127.0.0.1:1/events')->limitRejectedBody(0);
    }
}
