<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Http\Client;

use Digitalygo\Envai\Contracts\EventStreamConnection;
use Digitalygo\Envai\Contracts\EventStreamTransport;
use Digitalygo\Envai\Contracts\HttpTransport;
use Digitalygo\Envai\Exceptions\ApiException;
use Digitalygo\Envai\Exceptions\ContractCompatibilityException;
use Digitalygo\Envai\Exceptions\EnvaiException;
use Digitalygo\Envai\Exceptions\NotFoundException;
use Digitalygo\Envai\Exceptions\TransportException;
use Digitalygo\Envai\Exceptions\UnsupportedCapabilityException;
use Digitalygo\Envai\Http\AuthenticationMode;
use Digitalygo\Envai\Http\HttpRequest;
use Digitalygo\Envai\Http\HttpResponse;
use Digitalygo\Envai\Http\JobWaitToken;
use Digitalygo\Envai\Http\MultipartBody;
use Digitalygo\Envai\Http\MultipartField;
use Digitalygo\Envai\Http\StreamRequest;
use Digitalygo\Envai\Models\Common\ApiError;

final class ContractTransport implements EventStreamTransport, HttpTransport
{
    /**
     * Pinned contract identities of a rejected negotiated stream: the
     * server answered that it cannot serve the selected contract.
     *
     * @var list<string>
     */
    private const STREAM_CONTRACT_ERRORS = [
        'unsupported_contract_version',
        'contract_upgrade_required',
    ];

    /**
     * Pinned resource identity of a stream answer: the chat (or task) is
     * not found for this key.
     *
     * @var list<string>
     */
    private const STREAM_NOT_FOUND_ERRORS = [
        'not_found',
        'task_unknown',
    ];

    /** Pinned product identity of a disabled attachment surface (HTTP 426). */
    private const STREAM_ATTACHMENTS_UNAVAILABLE = 'chat_attachments_unavailable';

    /** Operation label of the sanitized capability negotiation diagnostics. */
    private const NEGOTIATION = 'Protected attachment upload capability negotiation';

    private bool $verifiedCapabilities = false;

    /** @var array<mixed> */
    private array $features = [];

    /** @param array<string, string> $defaultHeaders */
    public function __construct(
        private readonly HttpTransport&EventStreamTransport $transport,
        private readonly UriResolver $uris,
        private readonly int $version = 3,
        private readonly int $maxLegacyReplayBytes = 67_108_864,
        private readonly bool $nativeTasks = false,
        private readonly array $defaultHeaders = [],
    ) {
        if ($maxLegacyReplayBytes < 1) {
            throw new \InvalidArgumentException('maxLegacyReplayBytes must be positive.');
        }
        if (! in_array($version, [2, 3], true)) {
            throw new \InvalidArgumentException('Supported contract versions are 2 and 3.');
        }
    }

    public function send(HttpRequest $request): HttpResponse
    {
        if ($request->auth === AuthenticationMode::Bearer) {
            foreach ($this->defaultHeaders as $name => $value) {
                if (! isset($request->headers[strtolower($name)])) {
                    $request = $request->withHeader($name, $value);
                }
            }
        }
        if ($this->version === 2 && strtoupper($request->method) !== 'GET') {
            throw new ContractCompatibilityException('Contract 2 read-only mode permits GET requests only.');
        }
        $kind = $this->kind($request->uri);
        if ($kind === null) {
            return $this->transport->send($request);
        }
        $mutation = ! in_array(strtoupper($request->method), ['GET', 'HEAD'], true);
        $dedicatedJobRead = $request->jobRead !== null && ! $mutation;
        if ($this->version === 2 && ($mutation || in_array($kind, ['wiki', 'attachment'], true))) {
            throw new ContractCompatibilityException('Contract 2 supports historical reads only; select contract 3 for this operation.');
        }
        $headers = $this->selectedHeaders($request->headers);
        $uri = $this->selectedUri($request->uri, $kind);
        $attachmentIds = [];
        $anonymizeOptIn = false;
        $protectedUpload = false;
        if ($mutation && is_string($request->body) && preg_match('#/chats/[^/]+/messages$#', $request->uri)) {
            $body = json_decode($request->body, true);
            $attachmentIds = is_array($body) ? ($body['attachment_ids'] ?? []) : [];
            if ($attachmentIds !== [] && ! isset($request->headers['idempotency-key'])) {
                throw new \InvalidArgumentException('Attachment messages require Idempotency-Key.');
            }
        }
        $nativeFeature = null;
        if (preg_match('#/chats/[^/]+/deliveries$#', $uri)) {
            $nativeFeature = 'native_deliveries';
        } elseif (preg_match('#/chats/[^/]+/delegations$#', $uri)) {
            $nativeFeature = 'cross_team_delegation';
        } elseif (preg_match('#/chats/[^/]+/tasks/[^/]+(?:/cancel)?$#', $uri)) {
            // A dedicated job read negotiates its own job capability instead
            // of the generic detached background feature. The server task
            // route performs no capability check of its own.
            $nativeFeature = $dedicatedJobRead ? $request->jobRead->value : 'detached_background';
        } elseif (preg_match('#/chats/[^/]+/classify-phase$#', $uri)) {
            $nativeFeature = 'phase_classification';
        }
        if (preg_match('#/chats/[^/]+/jobs$#', $uri)) {
            $nativeFeature = 'independent_jobs';
        } elseif (preg_match('#/chats/[^/]+/classify-choice$#', $uri)) {
            $nativeFeature = 'finite_choice_classification';
        } elseif (strtoupper($request->method) === 'GET' && preg_match('#/chats/[^/]+/(?:dictionary|protected-context)$#', (string) parse_url($uri, PHP_URL_PATH))) {
            // Dictionary recovery is gated by the contract 3
            // pii_anonymization capability, not by the nativeTasks
            // extension. Assigning the route feature requires the
            // advertised capability before the request is sent and keeps
            // a specified auth-scoped 404 (no dictionary snapshot or
            // unknown chat) on the ordinary NotFound path instead of the
            // generic contract rejection for unknown contract 3 routes.
            // Contract 2 is still rejected below, so no v2 downgrade
            // happens and no fallback request is attempted.
            $nativeFeature = str_ends_with((string) parse_url($uri, PHP_URL_PATH), '/protected-context') ? 'protected_client_context_v1' : 'pii_anonymization';
        }
        if ($nativeFeature !== null && ($this->version !== 3 || (! in_array($nativeFeature, ['pii_anonymization', 'protected_client_context_v1'], true) && ! $this->nativeTasks))) {
            throw new ContractCompatibilityException(in_array($nativeFeature, ['pii_anonymization', 'protected_client_context_v1'], true)
                ? 'Dictionary recovery requires contract 3.'
                : 'Native background operations require contract 3 with nativeTasks enabled.');
        }
        $chatAttachmentUpload = $this->isChatAttachmentUpload($request);
        $protectedUpload = $chatAttachmentUpload && $this->selectsProtectedTextMode($request);
        if ($mutation || $nativeFeature !== null) {
            $diagnostic = null;
            if ($protectedUpload) {
                // The negotiation of an explicit protected upload is not a
                // safe channel for server text: its failures are rebuilt as
                // fixed or status-only local diagnostics. The upload itself
                // keeps the typed semantics of the server answer. The
                // untrusted failure is only read into sanitized scalars
                // here; the diagnostic is raised below, after this catch.
                try {
                    $this->preflight($request);
                } catch (EnvaiException $exception) {
                    $diagnostic = NegotiationErrorSanitizer::describe($exception);
                }
            } else {
                $this->preflight($request);
            }
            if ($diagnostic !== null) {
                NegotiationErrorSanitizer::raise(self::NEGOTIATION, $diagnostic);
            }
            if ($this->nativeTasks && $kind === 'atp' && $nativeFeature !== 'pii_anonymization' && ! $dedicatedJobRead && ! $this->hasFeature('detached_background')) {
                throw new UnsupportedCapabilityException('Server does not advertise detached_background for the native task extension.');
            }
            if ($nativeFeature !== null && ! $this->hasFeature($nativeFeature)) {
                throw new UnsupportedCapabilityException('Server does not advertise '.$nativeFeature.'.');
            }
            $nativeBody = is_string($request->body) ? json_decode($request->body, true) : null;
            if (is_array($nativeBody)) {
                if ($nativeFeature === 'native_deliveries' && ($nativeBody['origin_turn_id'] ?? '') === '' && ! $this->hasFeature('originless_deliveries')) {
                    throw new UnsupportedCapabilityException('Server does not advertise originless_deliveries.');
                }
                $path = parse_url($request->uri, PHP_URL_PATH);
                $ordinaryMessage = strtoupper($request->method) === 'POST'
                    && is_string($path)
                    && preg_match('#^/api/v1/atp/v3/chats/[^/]+/messages$#D', $path) === 1;
                foreach (['strict_model' => 'strict_model', 'notify_origin' => 'delegation_notify_origin'] as $field => $feature) {
                    if ($field === 'strict_model' && $ordinaryMessage) {
                        continue;
                    }
                    if (array_key_exists($field, $nativeBody) && (! $this->nativeTasks || ! $this->hasFeature($feature))) {
                        throw new UnsupportedCapabilityException('Server does not advertise '.$feature.'.');
                    }
                }
                // An opted-in anonymized ordinary message requires the
                // positively advertised pii_anonymization capability on
                // contract 3. The fleet is not homogeneous, so the feature
                // is verified per send instead of assumed. An unprotected
                // message (anonymize absent or false) is unchanged, and
                // contract 2 is rejected here (and for every mutation
                // above) instead of downgrading to an unprotected send.
                if ($ordinaryMessage && ($nativeBody['anonymize'] ?? null) === true) {
                    $anonymizeOptIn = true;
                    if ($this->version !== 3) {
                        throw new ContractCompatibilityException('Anonymized message requires contract 3.');
                    }
                    if (! $this->hasFeature('pii_anonymization')) {
                        throw new UnsupportedCapabilityException('Server does not advertise pii_anonymization.');
                    }
                }
            }
            if ($chatAttachmentUpload) {
                if (! $this->hasFeature('chat_attachments')) {
                    throw new UnsupportedCapabilityException('Server does not advertise chat_attachments.');
                }
                if (! $this->hasFeature('chat_attachment_originals')) {
                    throw new UnsupportedCapabilityException('Server does not advertise chat_attachment_originals.');
                }
                // An explicit protected_text upload is only sent to a server
                // that advertises protected-text handling: the gateway owns
                // discovery and an old control plane would ignore the mode
                // field. The upload is never downgraded to native.
                if ($protectedUpload && ! $this->hasFeature('chat_attachment_protected_text')) {
                    throw new UnsupportedCapabilityException('Server does not advertise chat_attachment_protected_text.');
                }
            } elseif (($kind === 'attachment' || $attachmentIds !== []) && ! $this->hasFeature('chat_attachments')) {
                throw new ContractCompatibilityException('Server does not advertise chat_attachments.');
            }
            if ($kind === 'wiki' && $this->usesOriginalSourceProcessing($request) && ! $this->hasFeature('wiki_original_sources')) {
                throw new UnsupportedCapabilityException('Server does not advertise wiki_original_sources.');
            }
        }
        $response = $this->dispatch(new HttpRequest(
            $request->method, $uri, $headers,
            $request->body, $request->sink, $request->connectTimeoutSeconds,
            $request->requestTimeoutSeconds, $request->auth, $request->retrySafety,
            cancellationToken: $request->cancellationToken,
        ));
        $this->validateResponse($response);
        // Every opted-in successful answer on an ATP or capabilities route
        // must acknowledge the negotiated extension, reads included: the
        // pinned gateway sets the header on every negotiated route, so a
        // missing acknowledgment means the answer did not come from a
        // server that speaks the selected extension.
        if ($this->nativeTasks && in_array($kind, ['atp', 'capabilities'], true) && $response->status >= 200 && $response->status < 300) {
            $this->assertNativeAcknowledgment($response->headers);
        }
        // A 404 on a route with a known feature (including dictionary
        // recovery) is a specified resource 404 and is returned for the
        // ordinary ErrorMapper NotFound handling. A 404 on a route
        // without one is treated as a rejected contract 3 route.
        if ($this->version === 3 && $response->status === 404 && $nativeFeature === null && in_array($kind, ['atp', 'capabilities'], true)) {
            throw new ContractCompatibilityException('The server rejected the contract 3 route; no fallback was attempted.');
        }
        // A dictionary 404 with an explicit contract response version
        // conflict is a compatibility failure, not resource absence: the
        // verified NotFound path requires no conflicting version signal.
        if (in_array($nativeFeature, ['pii_anonymization', 'protected_client_context_v1'], true) && $response->status === 404) {
            $this->assertDictionaryErrorVersion($response);
        }
        if ($response->status >= 200 && $response->status < 300) {
            if ($protectedUpload) {
                $this->assertProtectedUploadMode($response);
            }
            if ($anonymizeOptIn && ($this->json($response)['anonymize'] ?? null) !== true) {
                // Wire correctness for an opted-in POST: the acceptance
                // must confirm literal true. Any other value (including
                // an omitted field) is a fixed protocol diagnostic; the
                // untrusted body is never echoed and this non-transport
                // failure is not retried by the executor. An unprotected
                // POST (anonymize absent or false) is unaffected. The
                // low-level typed ChatMessageAccepted is kept so direct
                // callers can make their own fail-closed decisions when
                // they hydrate it below this wire layer.
                throw new ContractCompatibilityException('Anonymized message acceptance did not confirm anonymize=true.');
            }
            if ($attachmentIds !== [] && ($this->json($response)['attachment_ids'] ?? null) !== $attachmentIds) {
                throw new ContractCompatibilityException('Message acceptance omitted or changed attachment IDs.');
            }
            if ($nativeFeature === 'detached_background' && strtoupper($request->method) === 'GET' && ($this->json($response)['origin_turn_id'] ?? null) === '' && ! $this->hasFeature('independent_jobs')) {
                throw new UnsupportedCapabilityException('Server does not advertise independent_jobs.');
            }
            if ($kind === 'capabilities') {
                $this->validateCapabilities($response);
            } elseif ($kind === 'completion' && $this->version === 2) {
                $this->validateLegacyCompletion($response);
            }
        }

        return $response;
    }

    public function open(StreamRequest $request): EventStreamConnection
    {
        $defaults = [];
        foreach ($this->defaultHeaders as $name => $value) {
            $defaults[strtolower($name)] = [$value];
        }
        if ($defaults !== []) {
            $request = new StreamRequest($request->uri, $request->headers + $defaults,
                $request->connectTimeoutSeconds, $request->responseHeaderTimeoutSeconds,
                $request->streamTimeoutSeconds, $request->cancellationToken);
        }
        $kind = $this->kind($request->uri);
        if ($kind !== 'atp') {
            return $this->transport->open($request);
        }
        $headers = $this->selectedHeaders($request->headers);
        if ($this->nativeTasks) {
            $this->preflight(new HttpRequest('GET', $request->uri, $headers, connectTimeoutSeconds: $request->connectTimeoutSeconds));
            if (! $this->hasFeature('detached_background')) {
                throw new UnsupportedCapabilityException('Server does not advertise detached_background for the native task stream.');
            }
        }
        try {
            $connection = $this->transport->open(new StreamRequest(
                $this->selectedUri($request->uri, $kind), $headers,
                $request->connectTimeoutSeconds, $request->responseHeaderTimeoutSeconds,
                $request->streamTimeoutSeconds, $request->cancellationToken,
            ));
        } catch (TransportException $exception) {
            $status = $exception->context()['http_status'] ?? null;
            if (! is_int($status) || ! in_array($status, [400, 404, 426], true)) {
                throw $exception;
            }
            // The classification is local and transient: returned envelope
            // fields (from the sanitized context keys of the transport or,
            // for other transports, a raw body it carried) decide only
            // between the known pinned resource answers and a contract
            // rejection, and are never retained. The surfaced exceptions
            // carry a static sanitized message and ApiError, no returned
            // header values and no previous chain. A bare answer, an
            // unknown identity or a pinned contract code keeps the
            // contract rejection, with no fallback attempted.
            [$code, $type] = self::streamErrorIdentities($exception->context());
            $identities = array_filter([$code, $type]);
            if (array_intersect($identities, self::STREAM_CONTRACT_ERRORS) === []) {
                if ($status === 404 && array_intersect($identities, self::STREAM_NOT_FOUND_ERRORS) !== []) {
                    $message = 'Chat not found.';
                    $knownCode = $code !== null && in_array($code, self::STREAM_NOT_FOUND_ERRORS, true) ? $code : null;

                    throw new NotFoundException($message, $status, new ApiError('not_found', $knownCode, $message));
                }
                if ($status === 426 && in_array(self::STREAM_ATTACHMENTS_UNAVAILABLE, $identities, true)) {
                    $message = 'Chat attachments are unavailable.';
                    $knownCode = $code === self::STREAM_ATTACHMENTS_UNAVAILABLE ? $code : null;

                    throw new ApiException($message, $status, new ApiError(self::STREAM_ATTACHMENTS_UNAVAILABLE, $knownCode, $message));
                }
            }

            throw new ContractCompatibilityException('The server rejected the negotiated stream contract.');
        }
        try {
            $status = $connection->statusCode();
            if ($status < 200 || $status >= 300) {
                throw new ContractCompatibilityException('The negotiated event stream was rejected with HTTP '.$status.'.');
            }
            $this->assertAcknowledgment($connection->headers());
            $this->assertNativeAcknowledgment($connection->headers());
        } catch (\Throwable $exception) {
            $connection->close();
            throw $exception;
        }

        if ($this->version === 2) {
            try {
                $path = (string) parse_url($request->uri, PHP_URL_PATH);
                parse_str((string) parse_url($request->uri, PHP_URL_QUERY), $query);
                $after = $query['after'] ?? '0';
                if (! preg_match('#/chats/([^/]+)/events$#', $path, $matches) || ! is_string($after) || ! preg_match('/^[0-9]+$/D', $after) || filter_var($after, FILTER_VALIDATE_INT) === false) {
                    throw new ContractCompatibilityException('Legacy replay requires a chat events route and a nonnegative integer cursor.');
                }

                return LegacyReplayConnection::capture($connection, $request->cancellationToken, $this->maxLegacyReplayBytes, rawurldecode($matches[1]), (int) $after);
            } catch (\Throwable $exception) {
                $connection->close();
                throw $exception;
            }
        }

        return $connection;
    }

    private function dispatch(HttpRequest $request): HttpResponse
    {
        $wait = $request->cancellationToken;
        if (! $wait instanceof JobWaitToken) {
            return $this->transport->send($request);
        }

        // Custom transports may ignore the token. Check both boundaries
        // before any further dispatch, validation or capability caching.
        $wait->throwIfCancelled();
        try {
            $response = $this->transport->send($request);
        } catch (\Throwable $exception) {
            $wait->throwIfCancelled();
            throw $exception;
        }
        $wait->throwIfCancelled();

        return $response;
    }

    private function preflight(HttpRequest $request): void
    {
        if ($this->verifiedCapabilities) {
            return;
        }
        $headers = $this->selectedHeaders($request->headers);
        $headers['accept'] = ['application/json'];
        if (isset($request->headers['authorization'])) {
            $headers['authorization'] = $request->headers['authorization'];
        }
        $response = $this->dispatch(new HttpRequest(
            'GET', $this->uris->api('/atp/v3/capabilities'), $headers,
            connectTimeoutSeconds: $request->connectTimeoutSeconds,
            requestTimeoutSeconds: $request->requestTimeoutSeconds,
            cancellationToken: $request->cancellationToken,
        ));
        $this->validateResponse($response);
        if ($response->status !== 200) {
            throw new ContractCompatibilityException('Contract 3 capabilities preflight failed with HTTP '.$response->status.'.');
        }
        $this->assertNativeAcknowledgment($response->headers);
        $this->validateCapabilities($response);
    }

    private function validateCapabilities(HttpResponse $response): void
    {
        $data = $this->json($response);
        if (($data['protocol_version'] ?? null) !== $this->version) {
            throw new ContractCompatibilityException('Capabilities protocol version does not match the selected contract.');
        }
        $supported = $data['supported_contract_versions'] ?? null;
        if ($this->version === 3 && (($data['contract_version'] ?? null) !== 3 || ! is_array($supported) || ! array_is_list($supported) || count(array_filter($supported, 'is_int')) !== count($supported) || ! in_array(3, $supported, true))) {
            throw new ContractCompatibilityException('Server does not advertise contract 3 support.');
        }
        $this->features = is_array($data['features'] ?? null) ? $data['features'] : [];
        $this->verifiedCapabilities = true;
    }

    private function hasFeature(string $name): bool
    {
        if (array_is_list($this->features)) {
            foreach ($this->features as $feature) {
                if (! is_string($feature)) {
                    return false;
                }
            }

            return in_array($name, $this->features, true);
        }

        foreach ($this->features as $feature => $enabled) {
            if (! is_string($feature) || ! is_bool($enabled)) {
                return false;
            }
        }

        return ($this->features[$name] ?? null) === true;
    }

    private function isChatAttachmentUpload(HttpRequest $request): bool
    {
        return strtoupper($request->method) === 'POST'
            && preg_match('#/workspaces/[^/]+/chats/[^/]+/attachments$#', (string) parse_url($request->uri, PHP_URL_PATH)) === 1;
    }

    /**
     * Whether an attachment upload explicitly selects the protected_text
     * mode in its serialized multipart parts. An omitted or explicit native
     * mode keeps the native defaults and is never gated here.
     */
    private function selectsProtectedTextMode(HttpRequest $request): bool
    {
        if (! $request->body instanceof MultipartBody) {
            return false;
        }

        foreach ($request->body->parts as $part) {
            if ($part instanceof MultipartField && $part->name === 'mode' && $part->value === 'protected_text') {
                return true;
            }
        }

        return false;
    }

    /**
     * An explicit protected_text upload must be confirmed by the exact mode
     * echo of the answer. Without it the outcome is unconfirmed: an old
     * control plane ignores the mode field, so the answer may describe a
     * native upload. The caller receives no attachment to use, as protected
     * or as native, and the mutation is never replayed.
     */
    private function assertProtectedUploadMode(HttpResponse $response): void
    {
        $data = $this->json($response, false)['data'] ?? null;
        $mode = is_array($data) ? ($data['mode'] ?? null) : null;

        if ($mode !== 'protected_text') {
            throw new ContractCompatibilityException('Protected attachment upload did not confirm mode=protected_text; the upload outcome is unconfirmed, do not retry it or use it as native.');
        }
    }

    private function usesOriginalSourceProcessing(HttpRequest $request): bool
    {
        if (strtoupper($request->method) !== 'POST' || ! $request->body instanceof MultipartBody) {
            return false;
        }
        if (preg_match('#/workspaces/[^/]+/files/sources$#', (string) parse_url($request->uri, PHP_URL_PATH)) !== 1) {
            return false;
        }

        foreach ($request->body->parts as $part) {
            if ($part instanceof MultipartField && $part->name === 'processing' && $part->value === 'original') {
                return true;
            }
        }

        return false;
    }

    private function validateResponse(HttpResponse $response): void
    {
        if ($response->status >= 200 && $response->status < 300) {
            $this->assertAcknowledgment($response->headers);

            return;
        }
        if (! in_array($response->status, [400, 404, 426], true)) {
            return;
        }
        $error = $this->json($response, false)['error'] ?? null;
        $code = is_array($error) ? ($error['code'] ?? $error['type'] ?? null) : null;
        if (in_array($code, ['unsupported_contract_version', 'contract_upgrade_required'], true)) {
            throw new ContractCompatibilityException('The server cannot serve the selected contract (HTTP '.$response->status.').');
        }
        // A 426 that carries an explicit product error code (for example
        // chat_attachments_unavailable) is a server answer, not a contract
        // rejection, and must surface as an API error. A 426 without a
        // readable error envelope stays the upgrade-required signal.
        if ($response->status === 426 && ! is_array($error)) {
            throw new ContractCompatibilityException('The server cannot serve the selected contract (HTTP '.$response->status.').');
        }
    }

    /**
     * Rejects a dictionary 404 that carries an explicit contract response
     * version conflict. Only a verified 404 (no conflicting header or
     * body version signal) may surface as resource absence; any explicit
     * conflict is a compatibility failure.
     */
    private function assertDictionaryErrorVersion(HttpResponse $response): void
    {
        $headerValues = $response->headers['x-envai-contract-version'] ?? [];
        if ($headerValues !== [] && $headerValues !== [(string) $this->version]) {
            throw new ContractCompatibilityException('Dictionary recovery response has an incompatible contract version.');
        }
        if ($response->body === null || $response->body === '') {
            return;
        }
        $decoded = json_decode($response->body, true);
        if (! is_array($decoded)) {
            return;
        }
        foreach (['contract_version', 'protocol_version'] as $key) {
            if ($this->conflictingVersion($decoded[$key] ?? null)) {
                throw new ContractCompatibilityException('Dictionary recovery response has an incompatible contract version.');
            }
        }
        $error = $decoded['error'] ?? null;
        if (! is_array($error)) {
            return;
        }
        foreach (['contract_version', 'protocol_version'] as $key) {
            if ($this->conflictingVersion($error[$key] ?? null)) {
                throw new ContractCompatibilityException('Dictionary recovery response has an incompatible contract version.');
            }
        }
        $type = $error['type'] ?? null;
        if (is_string($type) && in_array($type, ['unsupported_contract_version', 'contract_upgrade_required'], true)) {
            throw new ContractCompatibilityException('Dictionary recovery response has an incompatible contract version.');
        }
    }

    private function conflictingVersion(mixed $value): bool
    {
        if ($value === null) {
            return false;
        }
        if (is_int($value)) {
            return $value !== $this->version;
        }
        if (is_string($value) && preg_match('/^-?[0-9]+$/D', $value) === 1) {
            return (int) $value !== $this->version;
        }

        // Any other explicit version (numeric float, bool, collection,
        // object or non-numeric string) is malformed, not absent: it
        // must be rejected rather than treated as a verified 404.
        return true;
    }

    /** @param array<string, list<string>> $headers */
    private function assertNativeAcknowledgment(array $headers): void
    {
        if (! $this->nativeTasks) {
            return;
        }
        $tokens = [];
        foreach ($headers['x-envai-extensions'] ?? [] as $value) {
            foreach (explode(',', $value) as $token) {
                $tokens[] = trim($token);
            }
        }
        if (! in_array('native-tasks-v1', $tokens, true)) {
            throw new ContractCompatibilityException('Server did not acknowledge native-tasks-v1. A submitted mutation may have executed; do not retry automatically.');
        }
    }

    /**
     * Every successful answer must carry the exact contract acknowledgment
     * of the selected version, attachment routes included: the pinned
     * control plane echoes the negotiated version on every successful
     * response, so a missing or mismatched acknowledgment means the answer
     * was not produced under the selected contract.
     *
     * @param  array<string, list<string>>  $headers
     */
    private function assertAcknowledgment(array $headers): void
    {
        if (($headers['x-envai-contract-version'] ?? []) !== [(string) $this->version]) {
            throw new ContractCompatibilityException('Missing or mismatched X-Envai-Contract-Version acknowledgment.');
        }
    }

    /** @param array<string, list<string>> $headers
     * @return array<string, list<string>>
     */
    private function selectedHeaders(array $headers): array
    {
        if (isset($headers['x-envai-contract-version']) && $headers['x-envai-contract-version'] !== [(string) $this->version]) {
            throw new ContractCompatibilityException('Conflicting contract selector.');
        }
        $headers['x-envai-contract-version'] = [(string) $this->version];
        $extensions = $this->nativeTasks ? ['native-tasks-v1'] : null;
        if (isset($headers['x-envai-extensions']) && $headers['x-envai-extensions'] !== $extensions) {
            throw new ContractCompatibilityException('Conflicting native task extension selector. Use nativeTasks configuration.');
        }
        if ($extensions !== null) {
            $headers['x-envai-extensions'] = $extensions;
        }

        return $headers;
    }

    private function selectedUri(string $uri, string $kind): string
    {
        if (! in_array($kind, ['atp', 'capabilities'], true)) {
            return $uri;
        }
        if ($this->version === 3) {
            if (! str_contains((string) parse_url($uri, PHP_URL_PATH), '/api/v1/atp/v3/')) {
                throw new ContractCompatibilityException('Legacy ATP routes require explicit contract 2 read-only mode.');
            }

            return $uri;
        }

        return str_replace('/api/v1/atp/v3/', '/api/v1/', $uri);
    }

    private function kind(string $uri): ?string
    {
        $path = parse_url($uri, PHP_URL_PATH);
        if (! is_string($path)) {
            return null;
        }
        if (preg_match('#/api/v1/(?:atp/v3/)?capabilities$#', $path)) {
            return 'capabilities';
        }
        if (preg_match('#/api/v1/(?:atp/v3/)?chats/[^/]+(?:/|$)#', $path)) {
            return 'atp';
        }
        if (preg_match('#/api/v1/workspaces/[^/]+/chats/[^/]+/attachments(?:/|$)#', $path)) {
            return 'attachment';
        }
        if (preg_match('#/api/v1/workspaces/[^/]+/chats/[^/]+/completions(?:/|$)#', $path)) {
            return 'completion';
        }
        if (preg_match('#/api/v1/workspaces/[^/]+/(?:wiki(?:/|$)|files/sources(?:/|$))#', $path)) {
            return 'wiki';
        }

        return null;
    }

    private function validateLegacyCompletion(HttpResponse $response): void
    {
        $data = $this->json($response)['data'] ?? null;
        if (! is_array($data)) {
            throw new ContractCompatibilityException('Invalid legacy completion response.');
        }
        $rows = array_is_list($data) ? $data : [$data];
        foreach ($rows as $row) {
            if (! is_array($row) || ! isset($row['cost_usd']) || ! $this->validLegacyCost($row['cost_usd'])) {
                throw new ContractCompatibilityException('Contract 2 completion costs must be finite nonnegative numbers.');
            }
            $this->assertLegacyNestedCosts($row['usage'] ?? []);
        }
    }

    private function validLegacyCost(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value) && $value >= 0;
    }

    private function assertLegacyNestedCosts(mixed $node): void
    {
        if (! is_array($node)) {
            return;
        }
        foreach ($node as $key => $value) {
            if (in_array($key, ['cost', 'cost_usd', 'chat_cost'], true) && ! $this->validLegacyCost($value)) {
                throw new ContractCompatibilityException('Nested contract 2 usage costs must be finite nonnegative numbers.');
            }
            $this->assertLegacyNestedCosts($value);
        }
    }

    /**
     * Reads the error code and type used to classify a streaming HTTP
     * failure, from the sanitized `error_code`/`error_type` context keys
     * when present or, for transports that still carry a raw error body
     * in their context, from that body. The values are consumed locally
     * by the caller and never copied into a surfaced exception unless
     * they match a pinned identity.
     *
     * @param  array<string, mixed>  $context
     * @return array{0: ?string, 1: ?string}
     */
    private static function streamErrorIdentities(array $context): array
    {
        $code = $context['error_code'] ?? null;
        $type = $context['error_type'] ?? null;
        if (is_string($code) || is_string($type)) {
            return [is_string($code) ? $code : null, is_string($type) ? $type : null];
        }
        $body = $context['body'] ?? null;
        if (! is_string($body)) {
            return [null, null];
        }
        $decoded = json_decode($body, true);
        if (! is_array($decoded) || ! is_array($decoded['error'] ?? null)) {
            return [null, null];
        }
        $code = $decoded['error']['code'] ?? null;
        $type = $decoded['error']['type'] ?? null;

        return [is_string($code) ? $code : null, is_string($type) ? $type : null];
    }

    /** @return array<string, mixed> */
    private function json(HttpResponse $response, bool $required = true): array
    {
        $data = json_decode((string) $response->body, true);
        if (! is_array($data) || array_is_list($data)) {
            if ($required) {
                throw new ContractCompatibilityException('Invalid negotiated JSON response.');
            }

            return [];
        }

        $result = [];
        foreach ($data as $key => $value) {
            if (! is_string($key)) {
                throw new ContractCompatibilityException('Negotiated response must be a JSON object.');
            }
            $result[$key] = $value;
        }

        return $result;
    }
}
