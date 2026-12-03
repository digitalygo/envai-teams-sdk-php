<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Client;

use Digitalygo\Envai\Client\Internal\Poller;
use Digitalygo\Envai\Client\Internal\TypedRequester;
use Digitalygo\Envai\Contracts\CancellationToken;
use Digitalygo\Envai\Contracts\ResponseBodySink;
use Digitalygo\Envai\Exceptions\ContractCompatibilityException;
use Digitalygo\Envai\Http\Client\EnvelopeMode;
use Digitalygo\Envai\Http\Client\RequestExecutor;
use Digitalygo\Envai\Http\Client\UriResolver;
use Digitalygo\Envai\Http\DownloadResult;
use Digitalygo\Envai\Http\MultipartBody;
use Digitalygo\Envai\Http\MultipartField;
use Digitalygo\Envai\Http\MultipartFile;
use Digitalygo\Envai\Http\RetrySafety;
use Digitalygo\Envai\Models\Chat\ChatAttachment;
use Digitalygo\Envai\Models\Internal\Wire;

final readonly class ChatAttachmentsService
{
    private TypedRequester $requests;

    public function __construct(private RequestExecutor $executor, private UriResolver $uris, private int $connectTimeoutSeconds = 10, private int $requestTimeoutSeconds = 60)
    {
        $this->requests = new TypedRequester($executor, $uris, $connectTimeoutSeconds, $requestTimeoutSeconds);
    }

    /**
     * Uploads a chat attachment (POST .../attachments, multipart `file`).
     *
     * The default upload is unchanged: no `mode` field is sent and the
     * gateway native default applies. An opted-in protected text upload
     * (`$protectedText: true`) additionally sends the exact multipart
     * field `mode=protected_text`, requires the positively advertised
     * `chat_attachment_protected_text` capability (enforced in
     * ContractTransport before the POST, with no fallback to a native
     * upload) and requires the acceptance to confirm
     * `mode: protected_text`. A protected upload also requires
     * exactly HTTP 202 before the body is parsed, as with other
     * opt-in protected operations; the legacy upload keeps its
     * existing acceptance for any successful status. The acceptance
     * confirms only the mode and its lifecycle; it does not require
     * the ready/completed state, which is the wait() success
     * condition. Any other acceptance, including an omitted field
     * from a server that ignores the request, raises
     * ContractCompatibilityException.
     * The mutation is never retried. That failure is ambiguous,
     * because the upload may already have executed, so do not retry
     * automatically; reconcile the attachment first. A protected
     * upload to an endpoint that ContractTransport does not
     * recognize as a chat attachment upload is refused before any
     * multipart bytes are dispatched.
     */
    public function upload(string $workspaceId, string $chatId, string $path, string $idempotencyKey, string $mimeType = 'application/octet-stream', bool $protectedText = false): ChatAttachment
    {
        $size = is_file($path) ? filesize($path) : false;
        if ($size === false || $size > 1_000_000_000) {
            throw new \InvalidArgumentException('Attachment must be a regular file of at most 1,000,000,000 bytes.');
        }
        $parts = $protectedText ? [new MultipartField('mode', 'protected_text')] : [];
        $parts[] = MultipartFile::fromPath('file', $path, mimeType: $mimeType);
        $result = $this->requests->multipart('POST', $this->path($workspaceId, $chatId), [], new MultipartBody($parts), ChatAttachment::class, EnvelopeMode::Envelope, retry: RetrySafety::NeverRetry, idempotencyKey: $idempotencyKey, expectedStatus: $protectedText ? 202 : null);
        assert($result instanceof ChatAttachment);
        if ($protectedText) {
            $this->assertProtectedText($result);
        }

        return $result;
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

    /**
     * Polls an attachment until it is ready (or terminal). When
     * `$protectedText` is true, every polled record must confirm
     * `mode: protected_text`; any wrong-mode record fails early
     * with ContractCompatibilityException instead of being polled
     * further or accepted. Success then requires lifecycle `ready`
     * with conversion status `completed`: for a protected record the
     * companion changes the status to `completed` only after a
     * locally validated PDF, so that state means the PDF is ready to
     * analyze, not that it has been analyzed or converted yet.
     * Terminal failure records (a non-recoverable `failed` conversion
     * or a deleting/deleted lifecycle) are still returned so the
     * caller can see them; they are not ready. The native default
     * is unchanged: a default wait still treats `not_required` with
     * lifecycle `ready` as ready, and a protected wait does not.
     */
    public function wait(string $workspaceId, string $chatId, string $attachmentId, float $timeoutSeconds = 600, int $intervalMilliseconds = 1000, ?CancellationToken $token = null, bool $protectedText = false): ChatAttachment
    {
        $result = Poller::wait(
            function (int $remaining) use ($workspaceId, $chatId, $attachmentId, $protectedText): ChatAttachment {
                $value = $this->resource('GET', $workspaceId, $chatId, $attachmentId, requests: new TypedRequester($this->executor->withoutRetries(), $this->uris, min($this->connectTimeoutSeconds, $remaining), min($this->requestTimeoutSeconds, $remaining)));
                if ($protectedText) {
                    $this->assertProtectedText($value);
                }

                return $value;
            },
            $protectedText
                ? static fn (ChatAttachment $value): bool => ($value->lifecycle === 'ready' && $value->conversion->status === 'completed')
                    || in_array($value->lifecycle, ['deleting', 'deleted'], true)
                    || ($value->conversion->status === 'failed' && ! $value->conversion->recoverable)
                : static fn (ChatAttachment $value): bool => in_array($value->lifecycle, ['deleting', 'deleted'], true)
                    || $value->conversion->status === 'completed'
                    || ($value->conversion->status === 'failed' && ! $value->conversion->recoverable)
                    || ($value->conversion->status === 'not_required' && $value->lifecycle === 'ready'),
            $timeoutSeconds, $intervalMilliseconds, $token,
        );
        if ($protectedText) {
            $this->assertProtectedText($result);
        }

        return $result;
    }

    private function assertProtectedText(ChatAttachment $attachment): void
    {
        if ($attachment->mode !== 'protected_text') {
            throw new ContractCompatibilityException('Protected text attachment acceptance did not confirm mode=protected_text.');
        }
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
