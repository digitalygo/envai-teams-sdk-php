<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Client;

use Digitalygo\Envai\Client\Internal\Poller;
use Digitalygo\Envai\Client\Internal\TypedRequester;
use Digitalygo\Envai\Contracts\CancellationToken;
use Digitalygo\Envai\Contracts\ResponseBodySink;
use Digitalygo\Envai\Exceptions\ContractCompatibilityException;
use Digitalygo\Envai\Exceptions\EnvaiException;
use Digitalygo\Envai\Exceptions\UnsupportedCapabilityException;
use Digitalygo\Envai\Http\Client\EnvelopeMode;
use Digitalygo\Envai\Http\Client\NegotiationErrorSanitizer;
use Digitalygo\Envai\Http\Client\RequestExecutor;
use Digitalygo\Envai\Http\Client\UriResolver;
use Digitalygo\Envai\Http\DownloadResult;
use Digitalygo\Envai\Http\MultipartBody;
use Digitalygo\Envai\Http\MultipartField;
use Digitalygo\Envai\Http\MultipartFile;
use Digitalygo\Envai\Http\RetrySafety;
use Digitalygo\Envai\Models\Chat\ChatAttachment;
use Digitalygo\Envai\Models\Internal\Wire;
use Digitalygo\Envai\Models\System\Capabilities;

final readonly class ChatAttachmentsService
{
    /** Upload modes accepted by the pinned attachment contract. */
    private const UPLOAD_MODES = ['native', 'protected_text'];

    /** Operation label of the sanitized capability negotiation diagnostics. */
    private const NEGOTIATION = 'Protected attachment upload capability negotiation';

    private TypedRequester $requests;

    public function __construct(private RequestExecutor $executor, private UriResolver $uris, private int $connectTimeoutSeconds = 10, private int $requestTimeoutSeconds = 60)
    {
        $this->requests = new TypedRequester($executor, $uris, $connectTimeoutSeconds, $requestTimeoutSeconds);
    }

    /**
     * Uploads a native original attachment (POST
     * /workspaces/{workspace_id}/chats/{chat_id}/attachments).
     *
     * The optional `$mode` is the contract upload mode: omitting it keeps
     * the server default (`native`) and sends no `mode` part at all, while
     * an explicit `native` or the deprecated `protected_text` is sent as a
     * plain multipart field. The mode participates in upload idempotency,
     * so an upload is never replayed with another mode.
     *
     * An explicit `protected_text` upload is only sent when the server
     * advertises `chat_attachment_protected_text`, and it is only reported
     * as a success when the answer echoes exactly `mode: protected_text`.
     * The gateway owns discovery and an old control plane ignores the mode
     * field, so a missing or inexact echo leaves the outcome unconfirmed:
     * the upload is never retried, never downgraded to native and never
     * returned for use. Native uploads are unchanged.
     */
    public function upload(string $workspaceId, string $chatId, string $path, string $idempotencyKey, string $mimeType = 'application/octet-stream', ?string $mode = null): ChatAttachment
    {
        $size = is_file($path) ? filesize($path) : false;
        if ($size === false || $size > 1_000_000_000) {
            throw new \InvalidArgumentException('Attachment must be a regular file of at most 1,000,000,000 bytes.');
        }
        if ($mode !== null && ! in_array($mode, self::UPLOAD_MODES, true)) {
            throw new \InvalidArgumentException('Upload mode must be native or protected_text.');
        }
        $protected = $mode === 'protected_text';
        if ($protected) {
            $this->requireProtectedTextCapability();
        }
        $parts = [MultipartFile::fromPath('file', $path, mimeType: $mimeType)];
        if ($mode !== null) {
            $parts[] = new MultipartField('mode', $mode);
        }
        $result = $this->requests->multipart('POST', $this->path($workspaceId, $chatId), [], new MultipartBody($parts), ChatAttachment::class, EnvelopeMode::Envelope, retry: RetrySafety::NeverRetry, idempotencyKey: $idempotencyKey);
        assert($result instanceof ChatAttachment);
        if ($protected && $result->mode !== 'protected_text') {
            throw new ContractCompatibilityException('Protected attachment upload did not confirm mode=protected_text; the upload outcome is unconfirmed, do not retry it or use it as native.');
        }

        return $result;
    }

    /**
     * Requires the advertised protected-text capability before an explicit
     * protected_text upload is sent. The advertisement is read once and
     * warms the negotiated transport, so the upload itself performs no
     * second capability request.
     *
     * The negotiation is not a safe channel for server text: a failure is
     * classified from the HTTP status alone with a fixed local diagnostic,
     * exactly like the negotiation of a protected send. No returned code,
     * message, details or header value, no transport context and no
     * previous chain reaches the caller. A missing capability keeps its
     * static diagnostic. The upload itself is unchanged: a server answer
     * to the upload keeps its own typed semantics.
     */
    private function requireProtectedTextCapability(): void
    {
        $diagnostic = null;
        try {
            $capabilities = $this->requests->request('GET', '/atp/v3/capabilities', [], null, Capabilities::class, EnvelopeMode::TopLevel);
        } catch (UnsupportedCapabilityException $exception) {
            // The advertisement decided it: a static diagnostic of the SDK,
            // rethrown without a previous chain.
            throw new UnsupportedCapabilityException($exception->getMessage());
        } catch (EnvaiException $exception) {
            // The untrusted failure is only read into sanitized scalars
            // here; the diagnostic is raised below, after this catch.
            $diagnostic = NegotiationErrorSanitizer::describe($exception);
        }
        if ($diagnostic !== null) {
            NegotiationErrorSanitizer::raise(self::NEGOTIATION, $diagnostic);
        }
        assert($capabilities instanceof Capabilities);

        if (! $capabilities->supports('chat_attachment_protected_text')) {
            throw new UnsupportedCapabilityException('Server does not advertise chat_attachment_protected_text.');
        }
    }

    public function get(string $workspaceId, string $chatId, string $attachmentId): ChatAttachment
    {
        return $this->resource('GET', $workspaceId, $chatId, $attachmentId);
    }

    /** @return list<ChatAttachment> */
    public function all(string $workspaceId, string $chatId): array
    {
        $payload = $this->requests->payload('GET', $this->path($workspaceId, $chatId), [], null);
        $data = Wire::objectArray($payload, 'data', self::class);
        $attachments = $data['attachments'] ?? null;
        if (! is_array($attachments) || ! array_is_list($attachments)) {
            throw new \InvalidArgumentException('Attachment collection must be a list.');
        }

        return array_map(static function (mixed $item): ChatAttachment {
            if (! is_array($item) || count(array_filter(array_keys($item), 'is_string')) !== count($item)) {
                throw new \InvalidArgumentException('Attachment must be an object.');
            }

            /** @var array<string, mixed> $item */
            return ChatAttachment::fromArray($item);
        }, $attachments);
    }

    public function retry(string $workspaceId, string $chatId, string $attachmentId, string $idempotencyKey): ChatAttachment
    {
        return $this->resource('POST', $workspaceId, $chatId, $attachmentId, '/retry', $idempotencyKey);
    }

    public function delete(string $workspaceId, string $chatId, string $attachmentId): ChatAttachment
    {
        return $this->resource('DELETE', $workspaceId, $chatId, $attachmentId);
    }

    public function download(string $workspaceId, string $chatId, string $attachmentId, string $kind, ?ResponseBodySink $sink = null): DownloadResult
    {
        if (! in_array($kind, ['original', 'derived'], true)) {
            throw new \InvalidArgumentException('Download kind must be original or derived.');
        }

        return $this->requests->stream('GET', $this->path($workspaceId, $chatId, '/'.rawurlencode($attachmentId).'/download'), ['kind' => $kind], null, $sink);
    }

    public function wait(string $workspaceId, string $chatId, string $attachmentId, float $timeoutSeconds = 600, int $intervalMilliseconds = 1000, ?CancellationToken $token = null): ChatAttachment
    {
        return Poller::wait(
            fn (int $remaining): ChatAttachment => $this->resource('GET', $workspaceId, $chatId, $attachmentId, requests: new TypedRequester($this->executor->withoutRetries(), $this->uris, min($this->connectTimeoutSeconds, $remaining), min($this->requestTimeoutSeconds, $remaining))),
            static fn (ChatAttachment $value): bool => in_array($value->lifecycle, ['deleting', 'deleted'], true)
                || $value->conversion->status === 'completed'
                || ($value->conversion->status === 'failed' && ! $value->conversion->recoverable)
                || ($value->conversion->status === 'not_required' && $value->lifecycle === 'ready'),
            $timeoutSeconds, $intervalMilliseconds, $token,
        );
    }

    private function resource(string $method, string $workspaceId, string $chatId, string $attachmentId, string $suffix = '', ?string $key = null, ?TypedRequester $requests = null): ChatAttachment
    {
        $result = ($requests ?? $this->requests)->request($method, $this->path($workspaceId, $chatId, '/'.rawurlencode($attachmentId).$suffix), [], null, ChatAttachment::class, EnvelopeMode::Envelope, retry: $method === 'GET' ? RetrySafety::Safe : RetrySafety::NeverRetry, idempotencyKey: $key);
        assert($result instanceof ChatAttachment);

        return $result;
    }

    private function path(string $workspaceId, string $chatId, string $suffix = ''): string
    {
        return '/workspaces/'.rawurlencode($workspaceId).'/chats/'.rawurlencode($chatId).'/attachments'.$suffix;
    }
}
