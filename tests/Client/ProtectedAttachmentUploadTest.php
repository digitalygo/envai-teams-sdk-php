<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Tests\Client;

use Digitalygo\Envai\Client\EnvaiClient;
use Digitalygo\Envai\Configuration\EnvaiConfig;
use Digitalygo\Envai\Configuration\SensitiveString;
use Digitalygo\Envai\Exceptions\AccessDeniedException;
use Digitalygo\Envai\Exceptions\ApiException;
use Digitalygo\Envai\Exceptions\ContractCompatibilityException;
use Digitalygo\Envai\Exceptions\TransportException;
use Digitalygo\Envai\Exceptions\UnsupportedCapabilityException;
use Digitalygo\Envai\Http\Client\ContractTransport;
use Digitalygo\Envai\Http\Client\NegotiationErrorSanitizer;
use Digitalygo\Envai\Http\Client\UriResolver;
use Digitalygo\Envai\Http\HttpRequest;
use Digitalygo\Envai\Http\HttpResponse;
use Digitalygo\Envai\Http\MultipartBody;
use Digitalygo\Envai\Http\MultipartField;
use Digitalygo\Envai\Http\MultipartFile;
use Digitalygo\Envai\Http\RetrySafety;
use Digitalygo\Envai\Models\Chat\ChatAttachment;
use Digitalygo\Envai\Models\Common\ApiError;
use Digitalygo\Envai\Tests\Wiki\ContractTestTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An explicit protected_text upload is only safe against a server that
 * advertises `chat_attachment_protected_text` and that confirms the mode.
 *
 * The pinned guide requires the capability check before sending
 * `mode: protected_text` and an exact `mode` echo in the upload response
 * (docs/guides/chat-attachments.md:81 and :115 at the server pin). A missing
 * capability refuses the upload before it reaches the wire, a missing or
 * inexact echo leaves the outcome unconfirmed, and the upload is never
 * retried, never downgraded to native and never reported as a success.
 * Native uploads (omitted or explicit `native`) are unchanged.
 */
final class ProtectedAttachmentUploadTest extends TestCase
{
    private const WITHOUT_PROTECTED = ['chat_attachments', 'chat_attachment_originals'];

    private const WITH_PROTECTED = ['chat_attachments', 'chat_attachment_originals', 'chat_attachment_protected_text'];

    private const SECRET = 'SECRET-RETURNED-VALUE';

    /** Operation label of the sanitized capability negotiation diagnostics. */
    private const NEGOTIATION = 'Protected attachment upload capability negotiation';

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        $this->files = [];

        parent::tearDown();
    }

    private function file(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'envai-protected-');
        self::assertIsString($path);
        file_put_contents($path, 'synthetic');
        $this->files[] = $path;

        return $path;
    }

    /** @param list<string> $features */
    private function advertisement(array $features): HttpResponse
    {
        return new HttpResponse(200, ['X-Envai-Contract-Version' => '3'], (string) json_encode([
            'protocol_version' => 3,
            'contract_version' => 3,
            'supported_contract_versions' => [2, 3],
            'legacy_v2_mode' => 'historical_reads_replay_only',
            'families' => [],
            'event_types' => [],
            'tool_kinds' => [],
            'features' => $features,
        ]));
    }

    /**
     * Builds a 202 upload answer whose attachment object carries the given
     * raw fragment before its closing brace (for example `,"mode":"protected_text"`).
     */
    private function answer(string $rawMode): HttpResponse
    {
        $resource = json_decode((string) file_get_contents(dirname(__DIR__).'/fixtures/chat-attachments/ready.json'), true)['data'];
        $body = (string) json_encode(['data' => $resource]);

        return new HttpResponse(202, ['X-Envai-Contract-Version' => '3'], substr($body, 0, -2).$rawMode.'}}');
    }

    private function client(ContractTestTransport $transport): EnvaiClient
    {
        return new EnvaiClient(new EnvaiConfig(
            baseUrl: 'https://envai.example',
            apiKey: new SensitiveString('synthetic'),
            contractVersion: 3,
        ), $transport);
    }

    /** @param list<string> $features */
    private function upload(array $features, ?string $mode, HttpResponse $answer, ContractTestTransport $transport): ChatAttachment
    {
        $transport->responses = [$this->advertisement($features), $answer];

        return $this->client($transport)->attachments()->upload('wsp_1', 'cht_1', $this->file(), 'idem-protected', 'application/pdf', $mode);
    }

    public function test_an_explicit_protected_upload_requires_the_advertised_capability(): void
    {
        $transport = new ContractTestTransport;

        try {
            $this->upload(self::WITHOUT_PROTECTED, 'protected_text', $this->answer(',"mode":"protected_text"'), $transport);
            self::fail('A protected upload was sent without the advertised capability.');
        } catch (UnsupportedCapabilityException $exception) {
            self::assertStringContainsString('chat_attachment_protected_text', $exception->getMessage());
        }

        // Only the advertisement: no upload reached the wire.
        self::assertCount(1, $transport->requests);
        self::assertSame('GET', $transport->requests[0]->method);
    }

    /**
     * @return list<array{0: string}>
     */
    public static function unconfirmedAnswers(): array
    {
        return [
            'no echo' => [''],
            'native echo' => [',"mode":"native"'],
            'variant key' => [',"Mode":"protected_text"'],
            'variant value' => [',"mode":"Protected_Text"'],
            'non string echo' => [',"mode":true'],
        ];
    }

    #[DataProvider('unconfirmedAnswers')]
    public function test_an_unconfirmed_protected_upload_is_never_reported_as_a_success(string $rawMode): void
    {
        $transport = new ContractTestTransport;

        try {
            $this->upload(self::WITH_PROTECTED, 'protected_text', $this->answer($rawMode), $transport);
            self::fail('An unconfirmed protected upload was reported as a success: '.$rawMode);
        } catch (ContractCompatibilityException $exception) {
            self::assertStringContainsString('mode=protected_text', $exception->getMessage());
        }

        // One advertisement and exactly one upload: no retry and no native downgrade.
        self::assertCount(2, $transport->requests);
        self::assertSame(['GET', 'POST'], array_map(static fn (HttpRequest $request): string => $request->method, $transport->requests));
        self::assertSame(RetrySafety::NeverRetry, $transport->requests[1]->retrySafety);
        self::assertInstanceOf(MultipartBody::class, $transport->requests[1]->body);
        self::assertContains('protected_text', array_map(
            static fn (mixed $part): string => $part instanceof MultipartField ? $part->value : '',
            $transport->requests[1]->body->parts,
        ));
    }

    public function test_an_exact_echoed_mode_confirms_the_protected_upload(): void
    {
        $transport = new ContractTestTransport;

        $attachment = $this->upload(self::WITH_PROTECTED, 'protected_text', $this->answer(',"mode":"protected_text"'), $transport);

        self::assertSame('protected_text', $attachment->mode);
        self::assertCount(2, $transport->requests);
    }

    public function test_native_uploads_keep_their_defaults_without_the_protected_capability(): void
    {
        foreach ([null, 'native'] as $mode) {
            $transport = new ContractTestTransport;

            $attachment = $this->upload(self::WITHOUT_PROTECTED, $mode, $this->answer(''), $transport);

            self::assertNull($attachment->mode, 'A native upload must not report a mode.');
            self::assertCount(2, $transport->requests);
        }
    }

    public function test_the_negotiated_transport_gates_a_protected_upload_on_its_own(): void
    {
        $transport = new ContractTestTransport;
        $transport->responses = [$this->advertisement(self::WITHOUT_PROTECTED)];
        $guard = new ContractTransport($transport, new UriResolver('https://envai.example'), 3);

        try {
            $guard->send(new HttpRequest(
                'POST',
                'https://envai.example/api/v1/workspaces/wsp_1/chats/cht_1/attachments',
                [],
                new MultipartBody([
                    MultipartFile::fromPath('file', $this->file(), mimeType: 'application/pdf'),
                    new MultipartField('mode', 'protected_text'),
                ]),
                retrySafety: RetrySafety::NeverRetry,
            ));
            self::fail('The negotiated transport sent a protected upload without the advertised capability.');
        } catch (UnsupportedCapabilityException $exception) {
            self::assertStringContainsString('chat_attachment_protected_text', $exception->getMessage());
        }

        // Only the capability preflight: no upload reached the wire.
        self::assertCount(1, $transport->requests);
        self::assertSame('GET', $transport->requests[0]->method);
    }

    /**
     * The capability negotiation of an explicit protected upload is not a
     * safe channel for server text either: a failed negotiation is
     * classified from the HTTP status alone and carries a fixed local
     * diagnostic. No returned code, message, details or header value reaches
     * the caller and the untrusted failure is never kept as a previous
     * chain. Only the advertisement reaches the wire.
     *
     * @param  array<string, mixed>  $error
     */
    private function negotiationFailure(int $status, array $error): HttpResponse
    {
        return new HttpResponse($status, [
            'X-Envai-Contract-Version' => '3',
            'X-Request-Id' => self::SECRET.'-request-id',
            'Set-Cookie' => self::SECRET.'-cookie',
        ], (string) json_encode(['error' => $error]));
    }

    private function untrustedError(): array
    {
        return [
            'type' => 'access_denied',
            'code' => self::SECRET.'-code',
            'message' => self::SECRET.'-message',
            'details' => ['leak' => self::SECRET.'-details'],
        ];
    }

    private function assertSanitized(\Throwable $exception): void
    {
        self::assertNull($exception->getPrevious(), 'A sanitized failure must not chain the untrusted failure.');
        self::assertStringNotContainsString(self::SECRET, $exception->getMessage());
        self::assertStringNotContainsString(self::SECRET, (string) json_encode($exception->context()));
        if ($exception instanceof ApiException) {
            self::assertSame([], $exception->headers, 'No returned header may reach the caller.');
            self::assertNull($exception->requestId());
            self::assertNull($exception->apiError?->code);
            self::assertNull($exception->apiError?->details);
            self::assertStringNotContainsString(self::SECRET, (string) $exception->apiError?->message);
        }
    }

    /**
     * A sanitized diagnostic is raised from sanitized scalars after the
     * untrusted failure left the stack: no SDK frame of the raised
     * exception is the helper that read the untrusted failure, no trace
     * argument of an SDK frame holds a throwable or returned text, and
     * nothing chains it.
     */
    private function assertRaisedOutsideTheUntrustedFrame(\Throwable $exception): void
    {
        foreach ($exception->getTrace() as $frame) {
            if (! str_starts_with((string) ($frame['class'] ?? ''), 'Digitalygo\\Envai\\')) {
                continue;
            }
            if (($frame['class'] ?? '') === NegotiationErrorSanitizer::class) {
                self::assertNotContains(
                    $frame['function'] ?? '',
                    ['sanitize', 'describe'],
                    'A frame that reads the untrusted failure is still on the stack of the diagnostic.',
                );
            }
            foreach ($frame['args'] ?? [] as $argument) {
                self::assertNotInstanceOf(\Throwable::class, $argument, 'The untrusted failure is retained as a trace argument.');
                if (is_string($argument)) {
                    self::assertStringNotContainsString(self::SECRET, $argument);
                }
            }
        }
    }

    public function test_a_sanitized_negotiation_of_the_upload_service_carries_no_untrusted_frame(): void
    {
        $transport = new ContractTestTransport;
        $transport->responses = [$this->negotiationFailure(403, $this->untrustedError())];

        try {
            $this->client($transport)->attachments()->upload('wsp_1', 'cht_1', $this->file(), 'idem-protected', 'application/pdf', 'protected_text');
            self::fail('A failed capability negotiation surfaced an unsanitized error.');
        } catch (AccessDeniedException $exception) {
            $this->assertSanitized($exception);
            $this->assertRaisedOutsideTheUntrustedFrame($exception);
        }

        self::assertCount(1, $transport->requests);
    }

    public function test_a_sanitized_preflight_of_the_negotiated_transport_carries_no_untrusted_frame(): void
    {
        $transport = new ContractTestTransport;
        $transport->responses = [new ApiException(
            self::SECRET.'-message',
            403,
            new ApiError('access_denied', self::SECRET.'-code', self::SECRET.'-message', ['leak' => self::SECRET.'-details']),
            ['X-Request-Id' => [self::SECRET.'-request-id']],
        )];
        $guard = new ContractTransport($transport, new UriResolver('https://envai.example'), 3);

        try {
            $guard->send($this->protectedUploadRequest());
            self::fail('A failed capability preflight surfaced an unsanitized error.');
        } catch (AccessDeniedException $exception) {
            $this->assertSanitized($exception);
            $this->assertRaisedOutsideTheUntrustedFrame($exception);
        }

        self::assertCount(1, $transport->requests);
    }

    private function protectedUploadRequest(): HttpRequest
    {
        return new HttpRequest(
            'POST',
            'https://envai.example/api/v1/workspaces/wsp_1/chats/cht_1/attachments',
            [],
            new MultipartBody([
                MultipartFile::fromPath('file', $this->file(), mimeType: 'application/pdf'),
                new MultipartField('mode', 'protected_text'),
            ]),
            retrySafety: RetrySafety::NeverRetry,
        );
    }

    public function test_a_failed_negotiation_of_a_protected_upload_is_classified_from_the_status_alone(): void
    {
        $transport = new ContractTestTransport;
        $transport->responses = [$this->negotiationFailure(403, $this->untrustedError())];

        try {
            $this->client($transport)->attachments()->upload('wsp_1', 'cht_1', $this->file(), 'idem-protected', 'application/pdf', 'protected_text');
            self::fail('A failed capability negotiation surfaced an unsanitized error.');
        } catch (AccessDeniedException $exception) {
            $this->assertSanitized($exception);
            self::assertSame(403, $exception->httpStatus);
            self::assertSame('access_denied', $exception->apiError?->type);
        }

        // Only the advertisement: no protected upload reached the wire.
        self::assertCount(1, $transport->requests);
        self::assertSame('GET', $transport->requests[0]->method);
    }

    public function test_a_transport_failure_of_the_negotiation_carries_no_context(): void
    {
        $transport = new ContractTestTransport;
        $transport->responses = [new TransportException(
            'cURL transport error 7 while requesting https://envai.example',
            ['curl_errno' => 7, 'leak' => self::SECRET],
        )];

        try {
            $this->client($transport)->attachments()->upload('wsp_1', 'cht_1', $this->file(), 'idem-protected', 'application/pdf', 'protected_text');
            self::fail('A failed capability negotiation surfaced an unsanitized error.');
        } catch (TransportException $exception) {
            $this->assertSanitized($exception);
            self::assertSame([], $exception->context());
            self::assertSame(self::NEGOTIATION.' transport failed.', $exception->getMessage());
        }

        self::assertCount(1, $transport->requests);
    }

    public function test_the_negotiated_transport_sanitizes_a_transport_failure_of_its_preflight(): void
    {
        $transport = new ContractTestTransport;
        $transport->responses = [new TransportException(
            'cURL transport error 7 while requesting https://envai.example',
            ['curl_errno' => 7, 'leak' => self::SECRET],
        )];
        $guard = new ContractTransport($transport, new UriResolver('https://envai.example'), 3);

        try {
            $guard->send($this->protectedUploadRequest());
            self::fail('A failed capability preflight surfaced an unsanitized error.');
        } catch (TransportException $exception) {
            $this->assertSanitized($exception);
            self::assertSame([], $exception->context());
            self::assertSame(self::NEGOTIATION.' transport failed.', $exception->getMessage());
        }

        self::assertCount(1, $transport->requests);
        self::assertSame('GET', $transport->requests[0]->method);
    }

    public function test_the_negotiated_transport_sanitizes_an_untrusted_http_failure_of_its_preflight(): void
    {
        $transport = new ContractTestTransport;
        $transport->responses = [new ApiException(
            self::SECRET.'-message',
            403,
            new ApiError('access_denied', self::SECRET.'-code', self::SECRET.'-message', ['leak' => self::SECRET.'-details']),
            ['X-Request-Id' => [self::SECRET.'-request-id']],
        )];
        $guard = new ContractTransport($transport, new UriResolver('https://envai.example'), 3);

        try {
            $guard->send($this->protectedUploadRequest());
            self::fail('A failed capability preflight surfaced an unsanitized error.');
        } catch (AccessDeniedException $exception) {
            $this->assertSanitized($exception);
            self::assertSame(403, $exception->httpStatus);
            self::assertSame('access_denied', $exception->apiError?->type);
        }

        self::assertCount(1, $transport->requests);
    }

    public function test_the_negotiated_transport_keeps_a_fixed_diagnostic_for_a_rejected_preflight(): void
    {
        $transport = new ContractTestTransport;
        $transport->responses = [new HttpResponse(500, [
            'X-Envai-Contract-Version' => '3',
            'X-Request-Id' => self::SECRET.'-request-id',
        ], (string) json_encode(['error' => $this->untrustedError()]))];
        $guard = new ContractTransport($transport, new UriResolver('https://envai.example'), 3);

        try {
            $guard->send($this->protectedUploadRequest());
            self::fail('A rejected capability preflight surfaced an unsanitized error.');
        } catch (ContractCompatibilityException $exception) {
            $this->assertSanitized($exception);
            self::assertSame(self::NEGOTIATION.' failed due to a contract incompatibility.', $exception->getMessage());
        }

        self::assertCount(1, $transport->requests);
    }

    /**
     * The upload itself keeps the server semantics of the frozen corpus: a
     * server 422 or 426 on the upload is a typed API answer of the server,
     * not a negotiation failure, and is never sanitized away.
     */
    public function test_a_server_upload_failure_keeps_its_typed_semantics(): void
    {
        foreach ([422 => 'validation_error', 426 => 'compatibility_error'] as $status => $type) {
            $transport = new ContractTestTransport;
            $transport->responses = [
                $this->advertisement(self::WITH_PROTECTED),
                new HttpResponse($status, ['X-Envai-Contract-Version' => '3'], (string) json_encode(['error' => [
                    'type' => $type,
                    'code' => 'attachment_rejected',
                    'message' => 'The server rejected the upload.',
                ]])),
            ];

            try {
                $this->client($transport)->attachments()->upload('wsp_1', 'cht_1', $this->file(), 'idem-protected', 'application/pdf', 'protected_text');
                self::fail('A rejected upload was reported as a success.');
            } catch (ApiException $exception) {
                self::assertSame($status, $exception->httpStatus);
                self::assertSame('attachment_rejected', $exception->apiError?->code);
                self::assertSame('The server rejected the upload.', $exception->apiError?->message);
            }

            self::assertCount(2, $transport->requests);
            self::assertSame(['GET', 'POST'], array_map(static fn (HttpRequest $request): string => $request->method, $transport->requests));
        }
    }

    public function test_the_negotiated_transport_requires_the_exact_echoed_mode(): void
    {
        $transport = new ContractTestTransport;
        $transport->responses = [$this->advertisement(self::WITH_PROTECTED), $this->answer('')];
        $guard = new ContractTransport($transport, new UriResolver('https://envai.example'), 3);

        try {
            $guard->send(new HttpRequest(
                'POST',
                'https://envai.example/api/v1/workspaces/wsp_1/chats/cht_1/attachments',
                [],
                new MultipartBody([
                    MultipartFile::fromPath('file', $this->file(), mimeType: 'application/pdf'),
                    new MultipartField('mode', 'protected_text'),
                ]),
                retrySafety: RetrySafety::NeverRetry,
            ));
            self::fail('The negotiated transport accepted an unconfirmed protected upload.');
        } catch (ContractCompatibilityException $exception) {
            self::assertStringContainsString('mode=protected_text', $exception->getMessage());
        }

        self::assertCount(2, $transport->requests);
    }
}
