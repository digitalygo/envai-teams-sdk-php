<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Http\Curl;

use Digitalygo\Envai\Contracts\CancellationToken;
use Digitalygo\Envai\Contracts\EventStreamConnection;
use Digitalygo\Envai\Exceptions\OperationCancelledException;
use Digitalygo\Envai\Exceptions\TransportException;
use Digitalygo\Envai\Http\StreamRequest;

/**
 * Streaming SSE connection backed by an easy handle on a private multi handle.
 *
 * read() pumps the multi handle in bounded 100 ms select intervals so blocking
 * reads observe both new bytes and cooperative cancellation. The transfer is
 * aborted with CURLE_ABORTED_BY_CALLBACK when the progress hook notices a
 * cancelled token; clean EOF (server close) yields null from read().
 *
 * A rejected (errored status) answer may be capped in the receive callback
 * itself through limitRejectedBody(): the transfer is aborted as soon as the
 * cap would be crossed, so an errored answer is never buffered beyond it and
 * an incomplete answer is never handed out for classification. A successful
 * stream is never capped.
 *
 * The connection is not thread-safe and must be consumed from a single
 * execution context. The consumer owns the lifecycle and must call close();
 * the destructor is a fallback only.
 */
final class CurlEventStreamConnection implements EventStreamConnection
{
    private ?\CurlHandle $easy;

    private ?\CurlMultiHandle $multi;

    private CurlHeaderCollector $collector;

    private StreamRequest $request;

    private string $buffer = '';

    private int $statusCode = 0;

    private bool $cancelled = false;

    private bool $closed = false;

    private bool $eof = false;

    /** Strict cap of the bytes accepted for a rejected answer, when armed. */
    private ?int $rejectedBodyCap = null;

    /** True once a rejected answer crossed that cap and was abandoned. */
    private bool $rejectedBodyOverflowed = false;

    /** Bytes accepted by the receive callback so far. */
    private int $receivedBytes = 0;

    /**
     * @param  array<int|string, mixed>  $options  Static options from CurlOptionsBuilder.
     */
    public function __construct(\CurlHandle $easy, \CurlMultiHandle $multi, StreamRequest $request, array $options)
    {
        $this->easy = $easy;
        $this->multi = $multi;
        $this->request = $request;
        $this->collector = new CurlHeaderCollector;

        $options[CURLOPT_HEADERFUNCTION] = function (\CurlHandle $handle, string $line): int {
            $this->collector->feed($line);

            return strlen($line);
        };
        $options[CURLOPT_WRITEFUNCTION] = function (\CurlHandle $handle, string $chunk): int {
            // The rejection is read from the authoritative status of the
            // transfer, which is already known when the first body byte
            // arrives, so the cap is decided before any byte is appended to
            // the buffer and never depends on the state of the header
            // collector.
            if ($this->rejectedBodyCap !== null && $this->isRejected($handle) && $this->receivedBytes + strlen($chunk) > $this->rejectedBodyCap) {
                // The strict cap lives in the receive callback: an errored
                // answer is never buffered beyond it, and the abandoned
                // transfer is never drained as a complete answer.
                $this->rejectedBodyOverflowed = true;

                return 0; // abort the transfer
            }

            $this->buffer .= $chunk;
            $this->receivedBytes += strlen($chunk);

            return strlen($chunk);
        };
        $options[CURLOPT_XFERINFOFUNCTION] = function (\CurlHandle $handle, int $downloadTotal, int $downloadNow, int $uploadTotal, int $uploadNow): int {
            if ($this->token()?->isCancelled() === true) {
                return 1; // abort the transfer, detected as cooperative cancellation
            }

            return 0;
        };

        curl_setopt_array($easy, $options);
    }

    public function read(int $maxBytes = 8192): ?string
    {
        if ($maxBytes < 1) {
            throw new \InvalidArgumentException('maxBytes must be a positive integer.');
        }

        if ($this->closed || $this->cancelled) {
            return null;
        }

        while (true) {
            if ($this->buffer !== '') {
                $chunk = substr($this->buffer, 0, $maxBytes);
                $this->buffer = substr($this->buffer, $maxBytes);

                return $chunk;
            }

            if ($this->eof) {
                return null;
            }

            $this->pumpOnce();

            if ($this->cancelled) {
                return null;
            }

            if ($this->eof && $this->buffer === '') {
                return null;
            }

            if ($this->token()?->isCancelled() === true) {
                $this->cancel();

                return null;
            }

            $this->select();
        }
    }

    /**
     * Arms the strict receive cap of a rejected (errored status) answer.
     *
     * The cap is enforced in the receive callback as soon as the response
     * status is known to be an error, so it also bounds the bytes that
     * arrive while the headers are still being awaited. It never applies to
     * a successful stream.
     */
    public function limitRejectedBody(int $maxBytes): void
    {
        if ($maxBytes < 1) {
            throw new \InvalidArgumentException('maxBytes must be a positive integer.');
        }

        $this->rejectedBodyCap = $maxBytes;
    }

    /** Bytes accepted by the receive callback so far. */
    public function receivedBytes(): int
    {
        return $this->receivedBytes;
    }

    /**
     * Drains the response body for local classification, strictly bounded in
     * both bytes and wall clock.
     *
     * Used by CurlTransport::open() for a rejected stream, where the body
     * may only be used when the answer arrived complete and promptly. The
     * body is returned only when the transfer completed within both bounds;
     * null is returned when the byte cap, the time bound, cancellation or a
     * transfer error ended the drain first, so an incomplete answer is never
     * handed out. The connection is left for the caller to close.
     */
    public function drainBody(int $maxBytes, float $maxSeconds): ?string
    {
        if ($maxBytes < 1) {
            throw new \InvalidArgumentException('maxBytes must be a positive integer.');
        }

        $deadline = microtime(true) + max(0.0, $maxSeconds);
        $body = '';

        while (true) {
            if ($this->token()?->isCancelled() === true || $this->closed || $this->cancelled) {
                return null;
            }

            // An answer that crossed the receive cap was abandoned: its
            // prefix is never truncated into a classification.
            if ($this->rejectedBodyOverflowed) {
                return null;
            }

            if ($this->buffer !== '') {
                $chunk = substr($this->buffer, 0, $maxBytes - strlen($body));
                $this->buffer = substr($this->buffer, strlen($chunk));
                $body .= $chunk;

                if (strlen($body) >= $maxBytes) {
                    return null; // beyond the cap: the answer is not small
                }

                continue;
            }

            if ($this->eof) {
                return $body; // the transfer completed: the body is complete
            }

            if (microtime(true) >= $deadline) {
                return null; // the answer did not arrive promptly
            }

            try {
                $this->pumpOnce();
            } catch (TransportException) {
                return null; // a broken answer is never classified
            }

            if ($this->cancelled || $this->rejectedBodyOverflowed) {
                return null;
            }

            if ($this->eof && $this->buffer === '') {
                return $body;
            }

            if ($this->token()?->isCancelled() === true) {
                $this->cancel();

                return null;
            }

            $this->select();
        }
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }

    /**
     * @return array<string, list<string>>
     */
    public function headers(): array
    {
        return $this->collector->headers();
    }

    public function cancel(): void
    {
        if ($this->cancelled || $this->closed) {
            return;
        }

        $this->cancelled = true;
        $this->close();
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;

        if ($this->easy !== null && $this->multi !== null) {
            @curl_multi_remove_handle($this->multi, $this->easy);
        }

        if ($this->easy !== null) {
            $this->easy = null; // freed by reference counting
        }

        if ($this->multi !== null) {
            curl_multi_close($this->multi);
            $this->multi = null;
        }
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function isCancelled(): bool
    {
        return $this->cancelled;
    }

    public function __destruct()
    {
        $this->close();
    }

    /**
     * Pumps the multi handle until the response headers are complete.
     *
     * Called by CurlTransport::open() before the connection is returned to the
     * caller. The header deadline from StreamRequest is enforced here as a
     * wall clock bound because CURLOPT_TIMEOUT_MS would kill the whole stream.
     *
     * @throws OperationCancelledException when cancellation is requested first.
     * @throws TransportException on transfer errors or header deadline expiry.
     */
    public function awaitHeaders(): void
    {
        if ($this->token()?->isCancelled() === true) {
            $this->cancelled = true;

            throw new OperationCancelledException('The stream was cancelled while waiting for response headers.');
        }

        $deadline = microtime(true) + $this->request->responseHeaderTimeoutSeconds;

        while (true) {
            $this->pumpOnce();

            if ($this->collector->isComplete()) {
                break;
            }

            if ($this->cancelled) {
                throw new OperationCancelledException('The stream was cancelled while waiting for response headers.');
            }

            if ($this->eof) {
                throw new TransportException(sprintf(
                    'The connection to %s closed before response headers were received.',
                    CurlOptionsBuilder::sanitizeUri($this->request->uri),
                ));
            }

            if ($this->token()?->isCancelled() === true) {
                $this->cancelled = true;

                throw new OperationCancelledException('The stream was cancelled while waiting for response headers.');
            }

            if (microtime(true) >= $deadline) {
                throw new TransportException(sprintf(
                    'Timed out after %d seconds waiting for response headers from %s.',
                    $this->request->responseHeaderTimeoutSeconds,
                    CurlOptionsBuilder::sanitizeUri($this->request->uri),
                ));
            }

            $this->select();
        }

        if ($this->easy !== null) {
            $this->statusCode = curl_getinfo($this->easy, CURLINFO_RESPONSE_CODE);
        }
        if ($this->statusCode === 0) {
            // An answer abandoned by the receive cap may not report a
            // response code through cURL any more: the header block does.
            $this->statusCode = $this->collector->status() ?? 0;
        }
    }

    /**
     * Returns whether the response claims to be a text/event-stream body.
     */
    public function hasEventStreamContentType(): bool
    {
        $values = $this->collector->headers()['content-type'] ?? [];

        return $values !== [] && self::isEventStreamContentType($values[0]);
    }

    /**
     * Returns whether a Content-Type value is text/event-stream, ignoring any
     * charset parameter.
     */
    public static function isEventStreamContentType(string $contentType): bool
    {
        $mediaType = strtolower(trim(explode(';', $contentType, 2)[0]));

        return $mediaType === 'text/event-stream';
    }

    private function pumpOnce(): void
    {
        if ($this->multi === null || $this->easy === null) {
            $this->eof = true;

            return;
        }

        $running = 0;
        $code = curl_multi_exec($this->multi, $running);

        if ($code !== CURLM_OK) {
            throw new TransportException('The cURL multi handle failed with code '.$code.'.');
        }

        while (($info = curl_multi_info_read($this->multi)) !== false) {
            if ($info['msg'] !== CURLMSG_DONE) {
                continue;
            }

            $result = $info['result'];
            $errno = is_int($result) ? $result : 0;

            if ($errno === CURLE_OK) {
                $this->eof = true;

                continue;
            }

            if ($errno === CURLE_ABORTED_BY_CALLBACK) {
                // Only the progress hook aborts transfers, always as
                // cooperative cancellation.
                $this->cancelled = true;
                $this->eof = true;

                continue;
            }

            if ($errno === CURLE_WRITE_ERROR && $this->rejectedBodyOverflowed) {
                // The receive callback refused an errored answer beyond its
                // cap: the transfer ends without an error so the rejection
                // stays a status-only classification.
                $this->eof = true;

                continue;
            }

            throw $this->transferError($errno);
        }
    }

    /**
     * Whether the answer of the transfer was rejected.
     *
     * The status cURL reports for the transfer is authoritative: it is the
     * status the transport classifies the answer with, so the cap never
     * depends on the intermediate state of the header collector, whose block
     * may still be uncertain while a final status line is read. The
     * collected block is consulted only while cURL reports no status at all.
     */
    private function isRejected(\CurlHandle $handle): bool
    {
        $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);

        if ($status === 0) {
            $status = $this->collector->status() ?? 0;
        }

        return $status >= 400;
    }

    private function select(): void
    {
        if ($this->multi === null) {
            return;
        }

        $result = curl_multi_select($this->multi, 0.1);

        if ($result === -1) {
            usleep(100_000);
        }
    }

    private function token(): ?CancellationToken
    {
        return $this->request->cancellationToken;
    }

    private function transferError(int $errno): TransportException
    {
        $uri = CurlOptionsBuilder::sanitizeUri($this->request->uri);
        $detail = curl_strerror($errno) ?: 'unknown cURL error';

        if ($errno === CURLE_OPERATION_TIMEDOUT) {
            $message = sprintf(
                'cURL stream error %d (%s) while reading from %s (stream deadline %s).',
                $errno,
                $detail,
                $uri,
                $this->request->streamTimeoutSeconds !== null ? $this->request->streamTimeoutSeconds.' seconds' : 'none',
            );
        } else {
            $message = sprintf('cURL stream error %d (%s) while reading from %s.', $errno, $detail, $uri);
        }

        return new TransportException($message, ['curl_errno' => $errno]);
    }
}
