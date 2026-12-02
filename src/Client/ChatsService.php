<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Client;

use Digitalygo\Envai\Client\Internal\TypedRequester;
use Digitalygo\Envai\Configuration\SensitiveString;
use Digitalygo\Envai\Contracts\CancellationToken;
use Digitalygo\Envai\Contracts\EventStreamConnection;
use Digitalygo\Envai\Contracts\EventStreamTransport;
use Digitalygo\Envai\Exceptions\AccessDeniedException;
use Digitalygo\Envai\Exceptions\ApiException;
use Digitalygo\Envai\Exceptions\AuthenticationException;
use Digitalygo\Envai\Exceptions\ConflictException;
use Digitalygo\Envai\Exceptions\ContractCompatibilityException;
use Digitalygo\Envai\Exceptions\EnvaiException;
use Digitalygo\Envai\Exceptions\NotFoundException;
use Digitalygo\Envai\Exceptions\PaymentRequiredException;
use Digitalygo\Envai\Exceptions\ProtocolVersionException;
use Digitalygo\Envai\Exceptions\ProtocolViolationException;
use Digitalygo\Envai\Exceptions\RateLimitException;
use Digitalygo\Envai\Exceptions\ServerException;
use Digitalygo\Envai\Exceptions\TransportException;
use Digitalygo\Envai\Exceptions\UnsupportedCapabilityException;
use Digitalygo\Envai\Exceptions\ValidationException;
use Digitalygo\Envai\Http\AuthenticationMode;
use Digitalygo\Envai\Http\Client\EnvelopeMode;
use Digitalygo\Envai\Http\Client\RequestExecutor;
use Digitalygo\Envai\Http\Client\UriResolver;
use Digitalygo\Envai\Http\RetrySafety;
use Digitalygo\Envai\Http\StreamRequest;
use Digitalygo\Envai\Models\Chat\ApprovalDecisionRequest;
use Digitalygo\Envai\Models\Chat\Chat;
use Digitalygo\Envai\Models\Chat\ChatCreateRequest;
use Digitalygo\Envai\Models\Chat\ChatDictionaryResponse;
use Digitalygo\Envai\Models\Chat\ChatForked;
use Digitalygo\Envai\Models\Chat\ChatMessageAccepted;
use Digitalygo\Envai\Models\Chat\ChatMessageRequest;
use Digitalygo\Envai\Models\Chat\ChatUpdateRequest;
use Digitalygo\Envai\Models\Chat\ChoiceClassificationRequest;
use Digitalygo\Envai\Models\Chat\ChoiceClassificationResult;
use Digitalygo\Envai\Models\Chat\DelegationAccepted;
use Digitalygo\Envai\Models\Chat\DelegationRequest;
use Digitalygo\Envai\Models\Chat\DeliveryAccepted;
use Digitalygo\Envai\Models\Chat\DeliveryRequest;
use Digitalygo\Envai\Models\Chat\ForkChatRequest;
use Digitalygo\Envai\Models\Chat\IndependentJobReceipt;
use Digitalygo\Envai\Models\Chat\IndependentJobRequest;
use Digitalygo\Envai\Models\Chat\PhaseClassificationRequest;
use Digitalygo\Envai\Models\Chat\PhaseClassificationResult;
use Digitalygo\Envai\Models\Chat\RestoreChatAccepted;
use Digitalygo\Envai\Models\Chat\RestoreChatRequest;
use Digitalygo\Envai\Models\Chat\SteerRequest;
use Digitalygo\Envai\Models\Chat\TaskCancelled;
use Digitalygo\Envai\Models\Chat\TaskSnapshot;
use Digitalygo\Envai\Models\Chat\ToolOutputRequest;
use Digitalygo\Envai\Models\Chat\TurnAccepted;
use Digitalygo\Envai\Models\Chat\TurnDictionaryResponse;
use Digitalygo\Envai\Models\Common\ApiError;
use Digitalygo\Envai\Models\Common\CleanupResult;
use Digitalygo\Envai\Models\Common\ResourceCollection;
use Digitalygo\Envai\Models\System\Capabilities;

/**
 * Execution plane chat operations plus the chat control plane surface.
 *
 * Every chat mutation is ambiguous and never retried automatically; the
 * multiplexed event stream is opened through the injected
 * EventStreamTransport and carries the caller's credentials in the
 * Authorization header (StreamRequest has no auth mode of its own).
 *
 * submitApproval() maps the alpha stub behavior: the endpoint answers 409
 * until approval resolution is supported, which surfaces as a
 * ConflictException.
 */
final readonly class ChatsService
{
    /**
     * Exact ATP v3 turn id shape for the opt-in acceptance: `^cmpl_[0-7][0-9a-hjkmnp-tv-zA-HJKMNP-TV-Z]{25}$`
     * from Teams commit 6b5c4f7 packages/contracts/openapi.yaml ChatMessageAccepted, with strict `/D`
     * end anchoring and a case-sensitive `cmpl_` prefix. No existing helper is semantically identical
     * (ReportQuery allows case-insensitive prefixes, ToolRequestVerifier allows arbitrary suffixes),
     * so the literal contract pattern is kept here.
     */
    private const TURN_ID_PATTERN = '/^cmpl_[0-7][0-9a-hjkmnp-tv-zA-HJKMNP-TV-Z]{25}$/D';

    private TypedRequester $requests;

    public function __construct(
        private RequestExecutor $executor,
        private UriResolver $uris,
        private EventStreamTransport $streams,
        private SensitiveString $apiKey,
        private int $connectTimeoutSeconds = 10,
        private int $requestTimeoutSeconds = 60,
        private ?int $streamTimeoutSeconds = null,
        private int $contractVersion = 3,
    ) {
        $this->requests = new TypedRequester($executor, $uris, $connectTimeoutSeconds, $requestTimeoutSeconds);
    }

    /** A helper-local bounded service; never mutates the client's configuration. */
    public function withTimeout(int $seconds): self
    {
        if ($seconds < 1) {
            throw new \InvalidArgumentException('Timeout must be positive.');
        }

        return new self($this->executor->withoutRetries(), $this->uris, $this->streams, $this->apiKey,
            min($seconds, $this->connectTimeoutSeconds), min($seconds, $this->requestTimeoutSeconds),
            min($seconds, $this->streamTimeoutSeconds ?? $seconds), $this->contractVersion);
    }

    public function requireCapability(string $feature): void
    {
        $capabilities = $this->requests->request('GET', '/atp/v3/capabilities', [], null, Capabilities::class, EnvelopeMode::TopLevel);
        assert($capabilities instanceof Capabilities);
        if ($this->contractVersion !== 3 || ! $capabilities->supports($feature)) {
            throw new UnsupportedCapabilityException('Server does not advertise '.$feature.'.');
        }
    }

    /**
     * Recovers the persisted PII dictionary for a chat, or the cumulative
     * delta allocated during one turn, without relying on in-RAM SSE replay
     * (GET /atp/v3/chats/{chat_id}/dictionary, optionally ?turn_id=...).
     *
     * Requires contract 3 and the advertised `pii_anonymization` capability
     * (checked through the existing /capabilities accessor). The response
     * chat (and turn, when scoped) must match the request; a foreign or
     * malformed response raises ContractCompatibilityException with a
     * generic message that never embeds dictionary values.
     *
     * A specified auth-scoped 404 (no dictionary snapshot, or an unknown
     * chat or turn) surfaces as NotFoundException through sanitized error
     * mapping: the dictionary route carries the `pii_anonymization` route
     * feature in ContractTransport, so it is not rewritten to a contract
     * rejection, and only a verified 404 (positive capability, contract 3,
     * no explicit version conflict) maps to NotFoundException. No fallback
     * or contract downgrade is attempted. Untrusted error bodies and
     * contexts (including transport and wrong-version failures) are never
     * surfaced: the exception class needed for a verified 404 is preserved
     * with a fixed message and a sanitized ApiError. A missing capability,
     * a wrong-contract response, or a 404 on a route without a known feature
     * remains a capability or contract failure.
     */
    public function recoverDictionary(string $chatId, ?string $turnId = null): ChatDictionaryResponse|TurnDictionaryResponse
    {
        if ($chatId === '') {
            throw new \InvalidArgumentException('Chat id must not be empty.');
        }
        if ($turnId !== null && $turnId === '') {
            throw new \InvalidArgumentException('Turn id must not be empty.');
        }

        try {
            $this->requireCapability('pii_anonymization');

            $query = $turnId === null ? [] : ['turn_id' => $turnId];
            $payload = $this->requests->payload(
                'GET',
                $this->requests->resolve('/atp/v3/chats/{chat_id}/dictionary', ['chat_id' => $chatId]),
                $query,
                null,
                expectedStatus: 200,
                objectFields: ['dictionary', 'dictionary_delta'],
            );
        } catch (EnvaiException $exception) {
            throw $this->sanitizeDictionaryError($exception);
        }

        try {
            if ($turnId === null) {
                if (array_key_exists('turn_id', $payload) || array_key_exists('dictionary_delta', $payload)) {
                    throw new ContractCompatibilityException('Dictionary recovery response does not match the requested chat scope.');
                }
                $result = ChatDictionaryResponse::fromArray($payload);
                if ($result->chatId !== $chatId) {
                    throw new ContractCompatibilityException('Dictionary recovery response does not match the requested chat scope.');
                }

                return $result;
            }

            if (array_key_exists('dictionary', $payload)) {
                throw new ContractCompatibilityException('Dictionary recovery response does not match the requested turn scope.');
            }
            $result = TurnDictionaryResponse::fromArray($payload);
            if ($result->chatId !== $chatId || $result->turnId !== $turnId) {
                throw new ContractCompatibilityException('Dictionary recovery response does not match the requested chat scope.');
            }

            return $result;
        } catch (ContractCompatibilityException $exception) {
            throw $exception;
        } catch (\InvalidArgumentException) {
            throw new ContractCompatibilityException('Dictionary recovery response is malformed.');
        }
    }

    /**
     * Sanitizes a dictionary recovery failure: the untrusted error body and
     * context (including transport and wrong-version failures) are dropped
     * while the exception taxonomy needed for a verified 404 is preserved.
     * HTTP failures are re-mapped from the status alone with a fixed
     * message; transport, capability and contract failures keep their class
     * with a fixed message and no previous chain.
     */
    private function sanitizeDictionaryError(EnvaiException $exception, bool $isSend = false): EnvaiException
    {
        $operation = $isSend ? 'Protected send' : 'Dictionary recovery';
        if ($exception instanceof ApiException) {
            $status = $exception->httpStatus;
            if ($status === 0) {
                return new ProtocolViolationException($operation.' failed.');
            }
            $message = $status === 404 && ! $isSend ? 'Dictionary not found.' : sprintf('%s failed with HTTP %d.', $operation, $status);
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
            $apiError = new ApiError($type, null, $message, null, null);
            $retryAfter = $exception instanceof RateLimitException ? $exception->retryAfterSeconds : null;

            return match (true) {
                $status === 402 => new PaymentRequiredException($message, $status, $apiError),
                $status === 401 => new AuthenticationException($message, $status, $apiError),
                $status === 403 => new AccessDeniedException($message, $status, $apiError),
                $status === 404 => new NotFoundException($message, $status, $apiError),
                $status === 409 => new ConflictException($message, $status, $apiError),
                $status === 422 => new ValidationException($message, $status, $apiError),
                $status === 429 => new RateLimitException($message, $status, $apiError, [], $retryAfter),
                $status >= 500 => new ServerException($message, $status, $apiError),
                default => new ApiException($message, $status, $apiError),
            };
        }
        if ($exception instanceof ContractCompatibilityException) {
            return new ContractCompatibilityException($operation.' failed due to a contract incompatibility.');
        }
        if ($exception instanceof ProtocolVersionException) {
            return new ProtocolVersionException($operation.' failed due to a protocol version mismatch.');
        }
        if ($exception instanceof ProtocolViolationException) {
            return new ProtocolViolationException($operation.' response is malformed.');
        }
        if ($exception instanceof UnsupportedCapabilityException) {
            return new UnsupportedCapabilityException('Server does not advertise pii_anonymization.');
        }
        if ($exception instanceof TransportException) {
            return new TransportException($isSend ? 'Protected send transport failed.' : 'Dictionary transport failed.');
        }

        return new ProtocolViolationException($operation.' failed.');
    }

    public function startJob(string $chatId, IndependentJobRequest $request): IndependentJobReceipt
    {
        $result = $this->requests->request(
            'POST',
            $this->requests->resolve('/atp/v3/chats/{chat_id}/jobs', ['chat_id' => $chatId]),
            [], $request->toArray(), IndependentJobReceipt::class,
            EnvelopeMode::TopLevel, AuthenticationMode::Bearer, RetrySafety::NeverRetry,
        );
        assert($result instanceof IndependentJobReceipt);
        if ($result->taskId === '' || $result->turnId === '') {
            throw new ContractCompatibilityException('Job acceptance omitted task or turn identity.');
        }

        return $result;
    }

    public function classifyChoice(string $chatId, ChoiceClassificationRequest $request): ChoiceClassificationResult
    {
        $result = $this->requests->request(
            'POST',
            $this->requests->resolve('/atp/v3/chats/{chat_id}/classify-choice', ['chat_id' => $chatId]),
            [], $request->toArray(), ChoiceClassificationResult::class,
            EnvelopeMode::TopLevel, AuthenticationMode::Bearer, RetrySafety::NeverRetry,
        );
        assert($result instanceof ChoiceClassificationResult);

        if ($result->model === '' || $result->invocationId === '' || $result->requestId !== $request->requestId || ! in_array($result->choice, array_column($request->choices, 'label'), true)) {
            throw new ContractCompatibilityException('Choice result does not match the submitted request.');
        }

        return $result;
    }

    public function deliver(string $chatId, DeliveryRequest $request): DeliveryAccepted
    {
        $result = $this->requests->request(
            'POST',
            $this->requests->resolve('/atp/v3/chats/{chat_id}/deliveries', ['chat_id' => $chatId]),
            [],
            $request->toArray(),
            DeliveryAccepted::class,
            EnvelopeMode::TopLevel,
            AuthenticationMode::Bearer,
            RetrySafety::NeverRetry,
        );

        /** @var DeliveryAccepted $result */
        return $result;
    }

    public function delegate(string $chatId, DelegationRequest $request): DelegationAccepted
    {
        $result = $this->requests->request(
            'POST',
            $this->requests->resolve('/atp/v3/chats/{chat_id}/delegations', ['chat_id' => $chatId]),
            [],
            $request->toArray(),
            DelegationAccepted::class,
            EnvelopeMode::TopLevel,
            AuthenticationMode::Bearer,
            RetrySafety::NeverRetry,
        );

        /** @var DelegationAccepted $result */
        return $result;
    }

    public function getTask(string $chatId, string $taskId): TaskSnapshot
    {
        $result = $this->requests->request(
            'GET',
            $this->requests->resolve('/atp/v3/chats/{chat_id}/tasks/{task_id}', ['chat_id' => $chatId, 'task_id' => $taskId]),
            [],
            null,
            TaskSnapshot::class,
            EnvelopeMode::TopLevel,
            AuthenticationMode::Bearer,
            RetrySafety::NeverRetry,
        );

        /** @var TaskSnapshot $result */
        return $result;
    }

    public function cancelTask(string $chatId, string $taskId, bool $subtree = false): TaskCancelled
    {
        $result = $this->requests->request(
            'POST',
            $this->requests->resolve('/atp/v3/chats/{chat_id}/tasks/{task_id}/cancel', ['chat_id' => $chatId, 'task_id' => $taskId]),
            [],
            ['subtree' => $subtree],
            TaskCancelled::class,
            EnvelopeMode::TopLevel,
            AuthenticationMode::Bearer,
            RetrySafety::NeverRetry,
        );

        /** @var TaskCancelled $result */
        return $result;
    }

    public function classifyPhase(string $chatId, PhaseClassificationRequest $request): PhaseClassificationResult
    {
        $result = $this->requests->request(
            'POST',
            $this->requests->resolve('/atp/v3/chats/{chat_id}/classify-phase', ['chat_id' => $chatId]),
            [],
            $request->toArray(),
            PhaseClassificationResult::class,
            EnvelopeMode::TopLevel,
            AuthenticationMode::Bearer,
            RetrySafety::NeverRetry,
        );

        /** @var PhaseClassificationResult $result */
        return $result;
    }

    /**
     * Sends a user message and starts a turn (POST
     * /chats/{chat_id}/messages, HTTP 202).
     *
     * An opted-in anonymized send (`anonymize: true`) requires contract 3
     * and a positively advertised `pii_anonymization` capability. The fleet
     * is not homogeneous, so the capability is verified per server and per
     * send instead of being assumed. An unprotected send
     * (`anonymize: false`, the default) is unchanged and performs no
     * capability lookup. Contract 2 never receives an anonymized send and
     * is never downgraded to an unprotected send.
     *
     * The opt-in protection is enforced here, not only in the transport:
     * the transport classifier can miss a path-prefixed base URL. An
     * opted-in send therefore requires exactly HTTP 202 before the
     * acceptance is decoded, and the typed acknowledgment must confirm
     * literal `anonymize: true`, exact `status: accepted` and the ATP v3
     * `cmpl_` ULID `turn_id`. Any other status or acknowledgment is
     * refused; a legacy `false` send is unchanged. The gate lives here
     * (not only in the transport) so direct and path-prefixed base URLs
     * share it; correctly typed but wrong `status`/`turn_id` values keep
     * their precise diagnostics, while malformed types, missing fields
     * and codec errors normalize to a fixed diagnostic without values
     * or a previous chain.
     */
    public function sendMessage(string $chatId, ChatMessageRequest $request, ?string $idempotencyKey = null): ChatMessageAccepted
    {
        $optIn = $request->anonymize === true;
        if ($optIn) {
            $this->requireCapability('pii_anonymization');
        }
        try {
            $result = $this->requests->request(
                'POST',
                $this->requests->resolve('/atp/v3/chats/{chat_id}/messages', ['chat_id' => $chatId]),
                [],
                $request->toArray(),
                ChatMessageAccepted::class,
                EnvelopeMode::TopLevel,
                AuthenticationMode::Bearer,
                RetrySafety::NeverRetry,
                idempotencyKey: $idempotencyKey,
                expectedStatus: $optIn ? 202 : null,
            );
        } catch (\InvalidArgumentException $exception) {
            if ($optIn && str_contains($exception->getMessage(), 'ChatMessageAccepted')) {
                if (str_contains($exception->getMessage(), '"anonymize"')) {
                    throw new ContractCompatibilityException('Anonymized message acceptance did not confirm anonymize=true.');
                }
                throw new ContractCompatibilityException('Anonymized message acceptance is malformed.');
            }
            throw $exception;
        } catch (ProtocolViolationException $exception) {
            if ($optIn) {
                if (str_contains($exception->getMessage(), 'anonymize=true')) {
                    throw new ContractCompatibilityException('Anonymized message acceptance did not confirm anonymize=true.');
                }
                throw new ContractCompatibilityException('Anonymized message acceptance is malformed.');
            }
            throw $exception;
        } catch (EnvaiException $exception) {
            if ($request->dictionary !== null && $request->dictionary !== []) {
                throw $this->sanitizeDictionaryError($exception, isSend: true);
            }
            throw $exception;
        }

        /** @var ChatMessageAccepted $result */
        if ($optIn) {
            if ($result->anonymize !== true) {
                throw new ContractCompatibilityException('Anonymized message acceptance did not confirm anonymize=true.');
            }
            if ($result->status !== 'accepted') {
                throw new ContractCompatibilityException('Anonymized message acceptance did not confirm status=accepted.');
            }
            if (preg_match(self::TURN_ID_PATTERN, $result->turnId) !== 1) {
                throw new ContractCompatibilityException('Anonymized message acceptance did not confirm a valid turn id.');
            }
        }

        return $result;
    }

    /**
     * Opens the multiplexed SSE event stream of a chat, replaying every
     * retained event strictly after the given sequence number (GET
     * /chats/{chat_id}/events?after=...). The connection is owned by the
     * caller, who must close() it when done.
     */
    public function openLegacyEventStream(string $chatId, int $after = 0, ?CancellationToken $token = null): EventStreamConnection
    {
        if ($this->contractVersion !== 2) {
            throw new ContractCompatibilityException('Legacy replay requires explicit contract 2 read-only mode.');
        }

        return $this->openEventStream($chatId, $after, $token);
    }

    public function openEventStream(string $chatId, int $after = 0, ?CancellationToken $token = null): EventStreamConnection
    {
        $path = $this->requests->resolve('/atp/v3/chats/{chat_id}/events', ['chat_id' => $chatId]);

        $streamRequest = new StreamRequest(
            uri: $this->requests->url($path, ['after' => $after]),
            headers: [
                'accept' => 'text/event-stream',
                'authorization' => 'Bearer '.$this->apiKey->reveal(),
            ],
            connectTimeoutSeconds: $this->connectTimeoutSeconds,
            responseHeaderTimeoutSeconds: $this->requestTimeoutSeconds,
            streamTimeoutSeconds: $this->streamTimeoutSeconds,
            cancellationToken: $token,
        );

        return $this->streams->open($streamRequest);
    }

    /**
     * Cancels the active turn (POST /chats/{chat_id}/cancel, HTTP 202).
     */
    public function cancel(string $chatId): TurnAccepted
    {
        $result = $this->requests->request(
            'POST',
            $this->requests->resolve('/atp/v3/chats/{chat_id}/cancel', ['chat_id' => $chatId]),
            [],
            null,
            TurnAccepted::class,
            EnvelopeMode::TopLevel,
            AuthenticationMode::Bearer,
            RetrySafety::NeverRetry,
        );

        /** @var TurnAccepted $result */
        return $result;
    }

    /**
     * Records guidance for the active turn (POST /chats/{chat_id}/steer,
     * HTTP 202).
     */
    public function steer(string $chatId, SteerRequest $request): TurnAccepted
    {
        $result = $this->requests->request(
            'POST',
            $this->requests->resolve('/atp/v3/chats/{chat_id}/steer', ['chat_id' => $chatId]),
            [],
            $request->toArray(),
            TurnAccepted::class,
            EnvelopeMode::TopLevel,
            AuthenticationMode::Bearer,
            RetrySafety::NeverRetry,
        );

        /** @var TurnAccepted $result */
        return $result;
    }

    /**
     * Resolves a pending client tool call with the client output (POST
     * /chats/{chat_id}/tool-output, HTTP 204).
     */
    public function resolveToolOutput(string $chatId, ToolOutputRequest $request): void
    {
        $this->requests->noContent(
            'POST',
            $this->requests->resolve('/atp/v3/chats/{chat_id}/tool-output', ['chat_id' => $chatId]),
            [],
            $request->toArray(),
        );
    }

    /**
     * Resolves a pending approval with the user's decision (POST
     * /chats/{chat_id}/approval). The alpha server answers 409 because the
     * endpoint is a stub, mapped to ConflictException.
     */
    public function submitApproval(string $chatId, ApprovalDecisionRequest $request): void
    {
        $this->requests->noContent(
            'POST',
            $this->requests->resolve('/atp/v3/chats/{chat_id}/approval', ['chat_id' => $chatId]),
            [],
            $request->toArray(),
        );
    }

    /**
     * Branches the source chat into an empty destination chat (POST
     * /chats/{chat_id}/fork).
     */
    public function fork(string $chatId, ForkChatRequest $request): ChatForked
    {
        $result = $this->requests->request(
            'POST',
            $this->requests->resolve('/atp/v3/chats/{chat_id}/fork', ['chat_id' => $chatId]),
            [],
            $request->toArray(),
            ChatForked::class,
            EnvelopeMode::TopLevel,
            AuthenticationMode::Bearer,
            RetrySafety::NeverRetry,
        );

        /** @var ChatForked $result */
        return $result;
    }

    /**
     * Restores a chat from client held orchestrator context (POST
     * /chats/{chat_id}/restore). Does not open a turn, so turn_id is null.
     */
    public function restore(string $chatId, RestoreChatRequest $request): RestoreChatAccepted
    {
        $result = $this->requests->request(
            'POST',
            $this->requests->resolve('/atp/v3/chats/{chat_id}/restore', ['chat_id' => $chatId]),
            [],
            $request->toArray(),
            RestoreChatAccepted::class,
            EnvelopeMode::TopLevel,
            AuthenticationMode::Bearer,
            RetrySafety::NeverRetry,
        );

        /** @var RestoreChatAccepted $result */
        return $result;
    }

    /**
     * Creates a chat inside a workspace (POST
     * /workspaces/{workspace_id}/chats).
     */
    public function createChat(string $workspaceId, ChatCreateRequest $request): Chat
    {
        $result = $this->requests->request(
            'POST',
            $this->requests->resolve('/workspaces/{workspace_id}/chats', ['workspace_id' => $workspaceId]),
            [],
            $request->toArray(),
            Chat::class,
            EnvelopeMode::Envelope,
            AuthenticationMode::Bearer,
            RetrySafety::NeverRetry,
        );

        /** @var Chat $result */
        return $result;
    }

    /**
     * Lists the chats of a workspace (GET /workspaces/{workspace_id}/chats).
     *
     * @return ResourceCollection<Chat>
     */
    public function listChats(string $workspaceId): ResourceCollection
    {
        $result = $this->requests->request(
            'GET',
            $this->requests->resolve('/workspaces/{workspace_id}/chats', ['workspace_id' => $workspaceId]),
            [],
            null,
            Chat::class,
            EnvelopeMode::Collection,
        );

        /** @var ResourceCollection<Chat> $result */
        return $result;
    }

    public function updateChat(string $workspaceId, string $chatId, ChatUpdateRequest $request): Chat
    {
        $result = $this->requests->request(
            'PUT',
            $this->requests->resolve('/workspaces/{workspace_id}/chats/{chat_id}', ['workspace_id' => $workspaceId, 'chat_id' => $chatId]),
            [], $request->toArray(), Chat::class, EnvelopeMode::Envelope, AuthenticationMode::Bearer, RetrySafety::NeverRetry,
        );
        assert($result instanceof Chat);

        return $result;
    }

    public function deleteChat(string $workspaceId, string $chatId): CleanupResult
    {
        $result = $this->requests->request(
            'DELETE',
            $this->requests->resolve('/workspaces/{workspace_id}/chats/{chat_id}', ['workspace_id' => $workspaceId, 'chat_id' => $chatId]),
            [], null, CleanupResult::class, EnvelopeMode::Envelope, AuthenticationMode::Bearer, RetrySafety::NeverRetry,
        );
        assert($result instanceof CleanupResult);

        return $result;
    }

    /**
     * Gets a chat (GET /workspaces/{workspace_id}/chats/{chat_id}).
     */
    public function getChat(string $workspaceId, string $chatId): Chat
    {
        $result = $this->requests->request(
            'GET',
            $this->requests->resolve(
                '/workspaces/{workspace_id}/chats/{chat_id}',
                ['workspace_id' => $workspaceId, 'chat_id' => $chatId],
            ),
            [],
            null,
            Chat::class,
            EnvelopeMode::Envelope,
        );

        /** @var Chat $result */
        return $result;
    }
}
