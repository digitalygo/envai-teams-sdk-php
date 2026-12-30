<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Http\Curl;

use Digitalygo\Envai\Contracts\EventStreamConnection;
use Digitalygo\Envai\Contracts\EventStreamTransport;
use Digitalygo\Envai\Contracts\HttpTransport;
use Digitalygo\Envai\Contracts\ResponseBodySink;
use Digitalygo\Envai\Exceptions\TransportException;
use Digitalygo\Envai\Http\DeadlineCancellationToken;
use Digitalygo\Envai\Http\HttpRequest;
use Digitalygo\Envai\Http\HttpResponse;
use Digitalygo\Envai\Http\JobWaitToken;
use Digitalygo\Envai\Http\StreamRequest;

/**
 * cURL backed transport for one-shot requests and SSE streams.
 *
 * Authentication is not this layer's concern: headers are honored verbatim.
 * Transport level failures (DNS, connect, TLS, timeouts) surface as
 * TransportException whose message includes the cURL error code but never the
 * request headers. Responses are buffered in memory up to a hard cap unless
 * the request carries a ResponseBodySink, in which case body chunks stream
 * straight into the sink.
 */
final class CurlTransport implements EventStreamTransport, HttpTransport
{
    public function __construct(private readonly bool $allowProxy = true) {}

    private const MAX_BUFFERED_RESPONSE_BYTES = 64 * 1024 * 1024;

    /**
     * Bounded prefix of a streaming error body drained for classification.
     * Pinned error envelopes carry their type and code at the start, so a
     * small cap suffices and a hostile or broken endpoint cannot make the
     * transport buffer an unbounded error answer.
     */
    private const MAX_STREAM_ERROR_BODY_BYTES = 64 * 1024;

    /**
     * Wall clock bound of that drain. A pinned envelope that arrives
     * promptly is still classified; a stalled or endless error answer is
     * discarded after this bound, so a broken endpoint can never delay the
     * rejection of a stream. This is an internal bound, not configuration,
     * and never applies to a successful stream.
     */
    private const MAX_STREAM_ERROR_DRAIN_SECONDS = 1.0;

    /**
     * Error identities of the pinned contract that may be retained, as
     * static values, to classify a streaming HTTP failure. Anything else
     * in a returned envelope is dropped and never reaches the caller.
     *
     * @var list<string>
     */
    private const STREAM_ERROR_IDENTITIES = [
        'unsupported_contract_version',
        'contract_upgrade_required',
        'not_found',
        'task_unknown',
        'chat_attachments_unavailable',
    ];

    public function send(HttpRequest $request): HttpResponse
    {
        $easy = curl_init($request->uri);

        if ($easy === false) {
            throw new TransportException('Unable to initialize cURL for "'.CurlOptionsBuilder::sanitizeUri($request->uri).'".');
        }

        $collector = new CurlHeaderCollector;
        $sink = $request->sink;
        $buffer = '';

        $options = CurlOptionsBuilder::forRequest($request);
        if (! $this->allowProxy) {
            $options[CURLOPT_PROXY] = '';
        }
        $options[CURLOPT_HEADERFUNCTION] = function (\CurlHandle $handle, string $line) use ($collector): int {
            $collector->feed($line);

            return strlen($line);
        };

        // A request may carry a cancellation token: the transfer is aborted
        // as soon as the token is cancelled, so a caller deadline never
        // waits for a stalled response. A deadline token also bounds the
        // total transfer time to what is left of the deadline.
        $token = $request->cancellationToken;
        if ($token !== null) {
            $options[CURLOPT_NOPROGRESS] = false;
            $options[CURLOPT_XFERINFOFUNCTION] = static function (\CurlHandle $handle, int $downloadTotal, int $downloaded, int $uploadTotal, int $uploaded) use ($token): int {
                return $token->isCancelled() ? 1 : 0;
            };
            if ($token instanceof DeadlineCancellationToken || $token instanceof JobWaitToken) {
                $timeoutMilliseconds = min($request->requestTimeoutSeconds * 1000, $token->remainingMilliseconds());
                $options[CURLOPT_TIMEOUT_MS] = $timeoutMilliseconds;
            }
        }

        if ($sink !== null) {
            $options[CURLOPT_WRITEFUNCTION] = function (\CurlHandle $handle, string $chunk) use ($sink): int {
                $sink->write($chunk);

                return strlen($chunk);
            };
        } else {
            $options[CURLOPT_WRITEFUNCTION] = function (\CurlHandle $handle, string $chunk) use (&$buffer): int {
                if (strlen($buffer) + strlen($chunk) > self::MAX_BUFFERED_RESPONSE_BYTES) {
                    throw new TransportException(sprintf(
                        'Response body exceeds the %d MiB in-memory limit; provide a ResponseBodySink for large downloads.',
                        self::MAX_BUFFERED_RESPONSE_BYTES / (1024 * 1024),
                    ));
                }

                $buffer .= $chunk;

                return strlen($chunk);
            };
        }

        curl_setopt_array($easy, $options);

        curl_exec($easy);
        if ($token instanceof JobWaitToken) {
            $token->throwIfCancelled();
        }

        $errno = curl_errno($easy);
        $status = curl_getinfo($easy, CURLINFO_RESPONSE_CODE);

        if ($errno !== CURLE_OK) {
            if ($errno === CURLE_ABORTED_BY_CALLBACK && $token !== null && $token->isCancelled()) {
                // The token owns the reason: a caller cancellation surfaces
                // as its own exception and a deadline as the deadline
                // failure, never as a generic cURL error.
                $token->throwIfCancelled();
            }

            throw $this->sendError($errno, $request);
        }

        if ($status === 0) {
            throw new TransportException('The server did not return an HTTP status code.');
        }

        if ($sink !== null) {
            $sink->complete();
        }

        return new HttpResponse($status, $collector->headers(), $sink === null ? $buffer : null);
    }

    public function open(StreamRequest $request): EventStreamConnection
    {
        $easy = curl_init($request->uri);

        if ($easy === false) {
            throw new TransportException('Unable to initialize cURL for "'.CurlOptionsBuilder::sanitizeUri($request->uri).'".');
        }

        $multi = curl_multi_init();

        curl_multi_add_handle($multi, $easy);

        $options = CurlOptionsBuilder::forStream($request);
        if (! $this->allowProxy) {
            $options[CURLOPT_PROXY] = '';
        }
        $connection = new CurlEventStreamConnection($easy, $multi, $request, $options);
        // A rejected answer is received under a strict cap that is enforced
        // in the receive callback itself, so an errored answer can never be
        // buffered beyond it while the headers are awaited or the drain
        // runs. A successful stream is never capped.
        $connection->limitRejectedBody(self::MAX_STREAM_ERROR_BODY_BYTES);

        try {
            $connection->awaitHeaders();
        } catch (\Throwable $e) {
            $connection->close();

            throw $e;
        }

        $status = $connection->statusCode();

        if ($status >= 400) {
            // Drain a bounded prefix of the error body before closing so
            // the negotiated transport can classify a pinned server answer
            // (a known resource error) against a contract rejection. The
            // drain is bounded in bytes and in time and yields a body only
            // when the answer arrived complete: a stalled, incomplete,
            // oversized or failed answer is discarded and the rejection
            // stays status only. An answer that crosses the receive cap is
            // abandoned rather than truncated, so its prefix is never
            // classified. The body and the returned headers are used
            // only for that local classification: neither is retained in
            // the thrown exception, whose context carries the status and at
            // most the known pinned identities allowlisted above.
            $body = $connection->drainBody(self::MAX_STREAM_ERROR_BODY_BYTES, self::streamErrorDrainSeconds($request));
            $connection->close();

            throw new TransportException(sprintf(
                'The SSE endpoint %s returned HTTP %d.',
                CurlOptionsBuilder::sanitizeUri($request->uri),
                $status,
            ), ['http_status' => $status, ...($body === null ? [] : self::streamErrorIdentities($body))]);
        }

        if (! $connection->hasEventStreamContentType()) {
            $contentType = $connection->headers()['content-type'][0] ?? '(missing)';
            $connection->close();

            throw new TransportException(sprintf(
                'The SSE endpoint %s returned Content-Type "%s"; expected "text/event-stream".',
                CurlOptionsBuilder::sanitizeUri($request->uri),
                $contentType,
            ));
        }

        return $connection;
    }

    /**
     * Wall clock bound of the error body drain: the short internal constant,
     * never more than what is left of a caller deadline.
     */
    private static function streamErrorDrainSeconds(StreamRequest $request): float
    {
        $token = $request->cancellationToken;

        if ($token instanceof DeadlineCancellationToken) {
            return min(self::MAX_STREAM_ERROR_DRAIN_SECONDS, $token->remainingMilliseconds() / 1000);
        }

        return self::MAX_STREAM_ERROR_DRAIN_SECONDS;
    }

    /**
     * Extracts the pinned error identities of a streaming error envelope.
     *
     * Only values from the static allowlist are returned, under the
     * `error_code` and `error_type` context keys; arbitrary returned
     * values, the message, the details and any malformed or truncated
     * envelope yield no identity at all.
     *
     * @return array<string, string>
     */
    private static function streamErrorIdentities(string $body): array
    {
        $decoded = json_decode($body, true);
        if (! is_array($decoded) || ! is_array($decoded['error'] ?? null)) {
            return [];
        }
        $identities = [];
        foreach (['code', 'type'] as $field) {
            $value = $decoded['error'][$field] ?? null;
            if (is_string($value) && in_array($value, self::STREAM_ERROR_IDENTITIES, true)) {
                $identities['error_'.$field] = $value;
            }
        }

        return $identities;
    }

    private function sendError(int $errno, HttpRequest $request): TransportException
    {
        $uri = CurlOptionsBuilder::sanitizeUri($request->uri);
        $detail = curl_strerror($errno) ?: 'unknown cURL error';

        if ($errno === CURLE_OPERATION_TIMEDOUT) {
            $message = sprintf(
                'cURL transport error %d (%s) while requesting %s (connect timeout %d seconds, request timeout %d seconds).',
                $errno,
                $detail,
                $uri,
                $request->connectTimeoutSeconds,
                $request->requestTimeoutSeconds,
            );
        } else {
            $message = sprintf('cURL transport error %d (%s) while requesting %s.', $errno, $detail, $uri);
        }

        return new TransportException($message, ['curl_errno' => $errno]);
    }
}
