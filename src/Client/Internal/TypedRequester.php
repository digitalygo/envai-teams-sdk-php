<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Client\Internal;

use Digitalygo\Envai\Contracts\CancellationToken;
use Digitalygo\Envai\Contracts\ResponseBodySink;
use Digitalygo\Envai\Exceptions\AccessDeniedException;
use Digitalygo\Envai\Exceptions\ApiException;
use Digitalygo\Envai\Exceptions\AuthenticationException;
use Digitalygo\Envai\Exceptions\ConflictException;
use Digitalygo\Envai\Exceptions\EnvaiException;
use Digitalygo\Envai\Exceptions\NotFoundException;
use Digitalygo\Envai\Exceptions\PaymentRequiredException;
use Digitalygo\Envai\Exceptions\ProtocolViolationException;
use Digitalygo\Envai\Exceptions\RateLimitException;
use Digitalygo\Envai\Exceptions\ServerException;
use Digitalygo\Envai\Exceptions\ValidationException;
use Digitalygo\Envai\Http\AuthenticationMode;
use Digitalygo\Envai\Http\Client\EnvelopeMode;
use Digitalygo\Envai\Http\Client\ErrorMapper;
use Digitalygo\Envai\Http\Client\JsonCodec;
use Digitalygo\Envai\Http\Client\RequestExecutor;
use Digitalygo\Envai\Http\Client\UriResolver;
use Digitalygo\Envai\Http\DownloadResult;
use Digitalygo\Envai\Http\HttpRequest;
use Digitalygo\Envai\Http\HttpResponse;
use Digitalygo\Envai\Http\JobReadMode;
use Digitalygo\Envai\Http\MultipartBody;
use Digitalygo\Envai\Http\RetrySafety;
use Digitalygo\Envai\Models\Common\ApiError;
use Digitalygo\Envai\Models\Common\ArrayHydratable;

/**
 * Typed request helper shared by every service.
 *
 * The RequestExecutor::apiRequest() shorthand cannot express
 * AuthenticationMode::None (public endpoints), RetrySafety::NeverRetry
 * (mutations and streams) or sinks, so services build requests explicitly
 * through this helper instead. It mirrors the executor's decoding contract
 * (envelope, collection, top-level) and maps error statuses through the
 * ErrorMapper, applying the configured timeouts to every request.
 */
final readonly class TypedRequester
{
    private JsonCodec $codec;

    public function __construct(
        private RequestExecutor $executor,
        private UriResolver $uris,
        private int $connectTimeoutSeconds = 10,
        private int $requestTimeoutSeconds = 60,
    ) {
        $this->codec = new JsonCodec;
    }

    /**
     * Substitutes the `{placeholder}` segments of an OpenAPI path template
     * with their concrete values (RFC 3986 encoded).
     *
     * @param  array<string, string>  $params
     */
    public function resolve(string $template, array $params): string
    {
        $path = $template;

        foreach ($params as $name => $value) {
            $path = str_replace('{'.$name.'}', rawurlencode($value), $path);
        }

        return $path;
    }

    /**
     * Builds the absolute URL for a resolved API path, appending the
     * canonical /api/v1 prefix exactly once and encoding the query with RFC
     * 3986.
     *
     * @param  array<string, mixed>  $query
     */
    public function url(string $path, array $query = []): string
    {
        return $this->uris->api($path, $query);
    }

    /**
     * Returns the JWKS URL: the explicitly configured one when provided,
     * otherwise the well-known endpoint derived from the base URL origin.
     */
    public function urlForJwks(): string
    {
        return $this->uris->jwksUrl();
    }

    public function urlForWikiWebhookJwks(): string
    {
        return $this->uris->wikiWebhookJwksUrl();
    }

    /**
     * Sends a JSON request and decodes the success body according to the
     * envelope mode.
     *
     * @param  array<string, mixed>  $query
     * @param  class-string<ArrayHydratable>  $class
     * @param  array<string, string>  $headers
     */
    public function request(
        string $method,
        string $path,
        array $query,
        mixed $body,
        string $class,
        EnvelopeMode $mode,
        AuthenticationMode $auth = AuthenticationMode::Bearer,
        RetrySafety $retry = RetrySafety::Safe,
        ?string $idempotencyKey = null,
        ?int $expectedStatus = null,
        array $headers = [],
        ?JobReadMode $jobRead = null,
        ?CancellationToken $cancellationToken = null,
    ): object {
        $response = $this->execute($this->build($method, $this->uris->api($path, $query), $body, $auth, $retry, idempotencyKey: $idempotencyKey, headers: $headers, jobRead: $jobRead, cancellationToken: $cancellationToken), $expectedStatus);

        return match ($mode) {
            EnvelopeMode::Envelope => $this->codec->decodeEnvelopeInto((string) $response->body, $class),
            EnvelopeMode::Collection => $this->codec->decodeCollectionInto((string) $response->body, $class),
            EnvelopeMode::TopLevel => $this->codec->decodeTopLevelInto((string) $response->body, $class),
        };
    }

    /**
     * Sends a JSON request against an absolute URL (not routed through the
     * canonical /api/v1 prefix, for example the JWKS well-known endpoint)
     * and decodes the success body according to the envelope mode.
     *
     * @param  array<string, mixed>  $query
     * @param  class-string<ArrayHydratable>  $class
     */
    public function absolute(
        string $method,
        string $url,
        array $query,
        mixed $body,
        string $class,
        EnvelopeMode $mode,
        AuthenticationMode $auth = AuthenticationMode::None,
        RetrySafety $retry = RetrySafety::Safe,
    ): object {
        if ($query !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?').http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        $response = $this->execute($this->build($method, $url, $body, $auth, $retry));

        return match ($mode) {
            EnvelopeMode::Envelope => $this->codec->decodeEnvelopeInto((string) $response->body, $class),
            EnvelopeMode::Collection => $this->codec->decodeCollectionInto((string) $response->body, $class),
            EnvelopeMode::TopLevel => $this->codec->decodeTopLevelInto((string) $response->body, $class),
        };
    }

    /**
     * Sends a request expecting a body-less success (HTTP 204). Error
     * statuses are still mapped through the ErrorMapper.
     *
     * @param  array<string, mixed>  $query
     */
    public function noContent(
        string $method,
        string $path,
        array $query,
        mixed $body,
        AuthenticationMode $auth = AuthenticationMode::Bearer,
        RetrySafety $retry = RetrySafety::NeverRetry,
    ): void {
        $this->execute($this->build($method, $this->uris->api($path, $query), $body, $auth, $retry));
    }

    /**
     * Sends a JSON request and returns the decoded top-level JSON object as
     * an array, without hydrating a DTO. Used for payloads whose shape is
     * not a single-resource envelope, for example the Laravel paginator
     * wire shape of the completions listing.
     *
     * Status-first: an expected status is validated inside execute()
     * before any body is parsed. The narrow opt-in `$objectFields`
     * allowlist preserves the wire `object vs array` distinction for the
     * named top-level fields only: the body is decoded once as a
     * `stdClass` tree, a present listed field must be a JSON object
     * (`{}`), not a JSON array (`[]`), and only then is the tree
     * converted to the associative shape (single decode, shape check
     * before associative conversion, no double decode). Wire `{}`
     * still decodes to `[]` at the DTO level; wire `[]` is a protocol
     * violation. Callers that do not opt in keep the legacy associative
     * decode, so unrelated payload consumers are unchanged and no other
     * field gains a parser-wide shape check.
     *
     * @param  array<string, mixed>  $query
     * @param  list<string>  $objectFields
     * @param  array<string, string>  $headers
     * @return array<string, mixed>
     */
    public function payload(
        string $method,
        string $path,
        array $query,
        mixed $body,
        AuthenticationMode $auth = AuthenticationMode::Bearer,
        RetrySafety $retry = RetrySafety::Safe,
        ?int $expectedStatus = null,
        array $objectFields = [],
        array $headers = [],
        ?JobReadMode $jobRead = null,
        ?CancellationToken $cancellationToken = null,
    ): array {
        $response = $this->execute($this->build($method, $this->uris->api($path, $query), $body, $auth, $retry, headers: $headers, jobRead: $jobRead, cancellationToken: $cancellationToken), $expectedStatus);

        if ($objectFields === []) {
            try {
                $decoded = json_decode((string) $response->body, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new ProtocolViolationException('Malformed JSON in the response body.', previous: $e);
            }

            if (! is_array($decoded)) {
                throw new ProtocolViolationException('Expected a JSON object response body.');
            }

            return self::stringKeyed($decoded);
        }

        try {
            $tree = json_decode((string) $response->body, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new ProtocolViolationException('Malformed JSON in the response body.', previous: $e);
        }

        if (! $tree instanceof \stdClass) {
            throw new ProtocolViolationException('Expected a JSON object response body.');
        }

        $fields = get_object_vars($tree);
        foreach ($objectFields as $key) {
            if (array_key_exists($key, $fields) && ! $fields[$key] instanceof \stdClass) {
                throw new ProtocolViolationException(sprintf('Payload field "%s" must be a JSON object.', $key));
            }
        }

        $decoded = self::assoc($tree);

        if (! is_array($decoded)) {
            throw new ProtocolViolationException('Expected a JSON object response body.');
        }

        return self::stringKeyed($decoded);
    }

    /**
     * Sends a multipart request and decodes the success body according to
     * the envelope mode.
     *
     * @param  array<string, mixed>  $query
     * @param  class-string<ArrayHydratable>  $class
     */
    public function multipart(
        string $method,
        string $path,
        array $query,
        MultipartBody $body,
        string $class,
        EnvelopeMode $mode,
        AuthenticationMode $auth = AuthenticationMode::Bearer,
        RetrySafety $retry = RetrySafety::NeverRetry,
        ?string $idempotencyKey = null,
    ): object {
        $request = new HttpRequest(
            $method,
            $this->uris->api($path, $query),
            array_merge(['content-type' => $body->contentType()], self::idempotencyHeaders($idempotencyKey)),
            $body,
            auth: $auth,
            retrySafety: $retry,
            connectTimeoutSeconds: $this->connectTimeoutSeconds,
            requestTimeoutSeconds: $this->requestTimeoutSeconds,
        );

        $response = $this->execute($request);

        return match ($mode) {
            EnvelopeMode::Envelope => $this->codec->decodeEnvelopeInto((string) $response->body, $class),
            EnvelopeMode::Collection => $this->codec->decodeCollectionInto((string) $response->body, $class),
            EnvelopeMode::TopLevel => $this->codec->decodeTopLevelInto((string) $response->body, $class),
        };
    }

    /**
     * Streams a download (optionally into a sink) through the executor.
     * Streaming requests are never retried: bytes may already have been
     * written to the sink, so replaying the request would duplicate data.
     *
     * @param  array<string, mixed>  $query
     *
     * @throws EnvaiException on error statuses.
     */
    public function stream(
        string $method,
        string $path,
        array $query,
        mixed $body,
        ?ResponseBodySink $sink,
        AuthenticationMode $auth = AuthenticationMode::Bearer,
        RetrySafety $retry = RetrySafety::NeverRetry,
    ): DownloadResult {
        return $this->executor->sendStreaming($this->build($method, $this->uris->api($path, $query), $body, $auth, $retry, $sink));
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function build(
        string $method,
        string $url,
        mixed $body,
        AuthenticationMode $auth,
        RetrySafety $retry,
        ?ResponseBodySink $sink = null,
        ?string $idempotencyKey = null,
        array $headers = [],
        ?JobReadMode $jobRead = null,
        ?CancellationToken $cancellationToken = null,
    ): HttpRequest {
        $encoded = $this->codec->encodeRequestBody($body);
        $merged = array_merge($encoded !== null ? ['content-type' => 'application/json'] : [], self::idempotencyHeaders($idempotencyKey), self::validatedHeaders($headers));

        return new HttpRequest(
            $method,
            $url,
            $merged,
            $encoded,
            $sink,
            $this->connectTimeoutSeconds,
            $this->requestTimeoutSeconds,
            $auth,
            $retry,
            $jobRead,
            $cancellationToken,
        );
    }

    /**
     * Validates explicitly requested headers: a name must be an HTTP token
     * and a value must be a single-line string, so a caller can never
     * inject a header or smuggle a second request line.
     *
     * @param  array<string, string>  $headers
     * @return array<string, string>
     */
    private static function validatedHeaders(array $headers): array
    {
        foreach ($headers as $name => $value) {
            if (preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/D', $name) !== 1) {
                throw new \InvalidArgumentException('Request header names must be HTTP tokens.');
            }
            if (str_contains($value, "\r") || str_contains($value, "\n")) {
                throw new \InvalidArgumentException('Request header values must be single-line strings.');
            }
        }

        return $headers;
    }

    /** @return array<string, string> */
    private static function idempotencyHeaders(?string $key): array
    {
        if ($key === null) {
            return [];
        }
        if (preg_match('/^[\x21-\x7e]{1,255}$/D', $key) !== 1) {
            throw new \InvalidArgumentException('Idempotency key must contain 1 to 255 printable non-space ASCII bytes.');
        }

        return ['idempotency-key' => $key];
    }

    private function execute(HttpRequest $request, ?int $expectedStatus = null): HttpResponse
    {
        $response = $this->executor->send($request);

        if ($expectedStatus !== null) {
            // Exact-status calls (opt-in protected sends, dictionary
            // recovery) are status-first: any non-matching status is
            // mapped from the status alone, before the legacy
            // ErrorMapper can embed the untrusted body or headers in
            // the exception. A non-matching body (for example a 3xx
            // redirect body or another 2xx acceptance) is never parsed
            // as the payload; only the safe status is carried forward.
            if ($response->status !== $expectedStatus) {
                throw self::exactStatusException($response->status, self::protectedContextErrorCode($request, $response));
            }

            return $response;
        }

        if ($response->status >= 400) {
            throw ErrorMapper::fromStatusAndBody($response->status, $response->body, $response->headers);
        }

        return $response;
    }

    /** Reads only the exact static recovery code appropriate to this HTTP route and status. */
    private static function protectedContextErrorCode(HttpRequest $request, HttpResponse $response): ?string
    {
        $path = parse_url($request->uri, PHP_URL_PATH);
        if (! is_string($path)) {
            return null;
        }
        $expected = match (true) {
            $request->method === 'GET' && preg_match('~/api/v1/atp/v3/chats/[^/]+/protected-context$~D', $path) === 1 && in_array($response->status, [409, 503], true) => 'protected_context_unavailable',
            $request->method === 'POST' && preg_match('~/api/v1/atp/v3/chats/[^/]+/messages$~D', $path) === 1 && $response->status === 422 => 'invalid_protected_context',
            $request->method === 'POST' && preg_match('~/api/v1/atp/v3/chats/[^/]+/messages$~D', $path) === 1 && $response->status === 409 => 'protected_context_conflict',
            default => null,
        };
        if ($expected === null || $response->body === null || strlen($response->body) > 65536) {
            return null;
        }
        try {
            $decoded = json_decode($response->body, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return is_array($decoded) && is_array($decoded['error'] ?? null) && ($decoded['error']['code'] ?? null) === $expected ? $expected : null;
    }

    /**
     * Builds a sanitized exception from the HTTP status and an optional static recovery code for an
     * exact-status call. The typed subclass mirrors the status-only
     * ErrorMapper mapping (and the dictionary sanitizer taxonomy, so
     * 404 stays NotFound, 410 stays a plain ApiException and 429
     * stays RateLimit) without the envelope type, body, headers,
     * details or a previous exception. Non-error mismatches (an
     * unexpected 2xx/3xx) keep the plain sanitized ApiException.
     */
    private static function exactStatusException(int $status, ?string $code = null): ApiException
    {
        $message = sprintf('Envai API responded with HTTP %d.', $status);
        $type = match (true) {
            $status === 401 => 'unauthenticated',
            $status === 403 => 'access_denied',
            $status === 404 => 'not_found',
            $status === 409 => 'conflict',
            $status === 422 => 'validation_error',
            $status === 429 => 'too_many_requests',
            $status >= 500 => 'server_error',
            default => 'invalid_request',
        };
        $apiError = new ApiError($type, $code, $message, null, null);

        return match (true) {
            $status === 402 => new PaymentRequiredException($message, $status, $apiError),
            $status === 401 => new AuthenticationException($message, $status, $apiError),
            $status === 403 => new AccessDeniedException($message, $status, $apiError),
            $status === 404 => new NotFoundException($message, $status, $apiError),
            $status === 409 => new ConflictException($message, $status, $apiError),
            $status === 422 => new ValidationException($message, $status, $apiError),
            $status === 429 => new RateLimitException($message, $status, $apiError),
            $status >= 500 => new ServerException($message, $status, $apiError),
            default => new ApiException($message, $status, $apiError),
        };
    }

    /**
     * Keeps only string keys, matching the shape json_decode produces for a
     * JSON object.
     *
     * @param  array<mixed, mixed>  $data
     * @return array<string, mixed>
     */
    private static function stringKeyed(array $data): array
    {
        $result = [];

        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /**
     * Converts the decoded JSON object tree to the associative shape
     * json_decode(..., true) produces, so the allowlisted payload
     * path keeps the same return shape as the legacy associative
     * decode without decoding the body twice.
     */
    private static function assoc(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $result = [];

            foreach (get_object_vars($value) as $key => $item) {
                $result[$key] = self::assoc($item);
            }

            return $result;
        }

        if (is_array($value)) {
            $items = [];

            foreach ($value as $item) {
                $items[] = self::assoc($item);
            }

            return $items;
        }

        return $value;
    }
}
