<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Tests\Http\Curl;

use Digitalygo\Envai\Http\Curl\CurlHeaderCollector;
use PHPUnit\Framework\TestCase;

final class CurlHeaderCollectorTest extends TestCase
{
    public function test_collects_headers_with_lowercase_names(): void
    {
        $collector = new CurlHeaderCollector;

        $collector->feed('HTTP/1.1 200 OK');
        $collector->feed('Content-Type: application/json');
        $collector->feed('X-Trace: abc');
        $collector->feed('');

        $this->assertSame(['application/json'], $collector->headers()['content-type']);
        $this->assertSame(['abc'], $collector->headers()['x-trace']);
        $this->assertTrue($collector->isComplete());
        $this->assertSame(200, $collector->status());
    }

    public function test_duplicate_headers_are_preserved_as_a_list(): void
    {
        $collector = new CurlHeaderCollector;

        $collector->feed('HTTP/1.1 200 OK');
        $collector->feed('Set-Cookie: a=1; Path=/');
        $collector->feed('Set-Cookie: b=2; Path=/');
        $collector->feed('');

        $this->assertSame(['a=1; Path=/', 'b=2; Path=/'], $collector->headers()['set-cookie']);
    }

    public function test_interim_100_block_is_discarded(): void
    {
        $collector = new CurlHeaderCollector;

        $collector->feed('HTTP/1.1 100 Continue');
        $collector->feed('');
        $this->assertFalse($collector->isComplete());
        $this->assertSame([], $collector->headers());

        $collector->feed('HTTP/1.1 200 OK');
        $collector->feed('Content-Type: text/event-stream');
        $collector->feed('');
        $this->assertTrue($collector->isComplete());
        $this->assertSame(['text/event-stream'], $collector->headers()['content-type']);
    }

    public function test_continuation_line_is_folded_into_the_previous_header(): void
    {
        $collector = new CurlHeaderCollector;

        $collector->feed('HTTP/1.1 200 OK');
        $collector->feed('X-Long: part one');
        $collector->feed("\tpart two");
        $collector->feed('');

        $this->assertSame(['part one part two'], $collector->headers()['x-long']);
    }

    public function test_http_2_status_line_is_parsed(): void
    {
        $collector = new CurlHeaderCollector;

        $collector->feed('HTTP/2 204');
        $collector->feed('');

        $this->assertTrue($collector->isComplete());
        $this->assertSame(204, $collector->status());
    }

    /**
     * A status line is recognized before the colon of a header is looked
     * for: a reason phrase may itself carry a colon. Otherwise the final
     * status line would be read as an ordinary header, the interim status
     * and the interim headers would persist, and a final rejected answer
     * would never be recognized as rejected.
     */
    public function test_a_status_line_with_a_colon_starts_a_new_block(): void
    {
        $collector = new CurlHeaderCollector;

        $collector->feed('HTTP/1.1 100 Continue');
        $collector->feed('X-Interim: interim');
        $collector->feed('');
        $this->assertFalse($collector->isComplete());

        $collector->feed('HTTP/1.1 426 Upgrade Required: chat_attachments_unavailable');
        $collector->feed('Content-Type: application/json');
        $collector->feed('');

        $this->assertSame(426, $collector->status());
        $this->assertTrue($collector->isComplete());
        $this->assertSame(['content-type' => ['application/json']], $collector->headers());
    }

    /**
     * The tokens of a status line are separated by whitespace runs: a tab
     * (or a run of spaces) between the version and the status code is still
     * a status line, so the final block after an interim block is its own
     * block instead of being read as an ordinary header.
     */
    public function test_a_status_line_separated_by_whitespace_runs_starts_a_new_block(): void
    {
        $statusLines = [
            "HTTP/1.1\t426 Upgrade Required: chat_attachments_unavailable",
            "HTTP/1.1\t426\tUpgrade Required",
            'HTTP/1.1  426 Upgrade Required',
            "HTTP/1.1\t426",
        ];

        foreach ($statusLines as $statusLine) {
            $collector = new CurlHeaderCollector;

            $collector->feed('HTTP/1.1 100 Continue');
            $collector->feed('X-Interim: interim');
            $collector->feed('');
            $this->assertFalse($collector->isComplete());

            $collector->feed($statusLine);
            $collector->feed('Content-Type: application/json');
            $collector->feed('');

            $this->assertSame(426, $collector->status(), $statusLine);
            $this->assertTrue($collector->isComplete(), $statusLine);
            $this->assertSame(['content-type' => ['application/json']], $collector->headers(), $statusLine);
        }
    }

    /** Ordinary headers keep their names, duplicates and colon values. */
    public function test_ordinary_headers_are_never_read_as_status_lines(): void
    {
        $collector = new CurlHeaderCollector;

        $collector->feed('HTTP/1.1 200 OK');
        $collector->feed('HTTP-Status: 200');
        $collector->feed('Set-Cookie: a=1; Path=/');
        $collector->feed('Set-Cookie: b=2; Path=/');
        $collector->feed('Location: https://example.test:8443/next');
        $collector->feed('');

        $this->assertSame(200, $collector->status());
        $this->assertTrue($collector->isComplete());
        $this->assertSame(['200'], $collector->headers()['http-status']);
        $this->assertSame(['a=1; Path=/', 'b=2; Path=/'], $collector->headers()['set-cookie']);
        $this->assertSame(['https://example.test:8443/next'], $collector->headers()['location']);
    }

    public function test_is_complete_stays_false_without_the_blank_separator(): void
    {
        $collector = new CurlHeaderCollector;

        $collector->feed('HTTP/1.1 200 OK');
        $collector->feed('Content-Type: application/json');

        $this->assertFalse($collector->isComplete());
    }
}
