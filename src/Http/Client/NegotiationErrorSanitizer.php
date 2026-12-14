<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Http\Client;

use Digitalygo\Envai\Exceptions\AccessDeniedException;
use Digitalygo\Envai\Exceptions\ApiException;
use Digitalygo\Envai\Exceptions\AuthenticationException;
use Digitalygo\Envai\Exceptions\ConflictException;
use Digitalygo\Envai\Exceptions\ContractCompatibilityException;
use Digitalygo\Envai\Exceptions\EnvaiException;
use Digitalygo\Envai\Exceptions\NotFoundException;
use Digitalygo\Envai\Exceptions\OperationCancelledException;
use Digitalygo\Envai\Exceptions\PaymentRequiredException;
use Digitalygo\Envai\Exceptions\ProtocolVersionException;
use Digitalygo\Envai\Exceptions\ProtocolViolationException;
use Digitalygo\Envai\Exceptions\RateLimitException;
use Digitalygo\Envai\Exceptions\ServerException;
use Digitalygo\Envai\Exceptions\TransportException;
use Digitalygo\Envai\Exceptions\ValidationException;
use Digitalygo\Envai\Models\Common\ApiError;

/**
 * Rebuilds a failed capability negotiation as a local diagnostic.
 *
 * The negotiation of a protected operation is not a safe channel for server
 * text: an HTTP failure is re-mapped from the status alone with a fixed
 * message, and every other failure keeps its taxonomy with a fixed
 * diagnostic. No returned code, message, details or header value, no
 * transport context and no previous chain reaches the caller.
 *
 * The rebuild is two steps on purpose. describe() reads the untrusted
 * failure into sanitized scalars only; raise() builds and throws the
 * diagnostic from those scalars alone, after describe() returned and the
 * catch that held the failure was left. The untrusted failure is therefore
 * never an argument of any frame of the raised exception and is never
 * chained, whatever the trace arguments of the runtime carry.
 *
 * The taxonomy mirrors the sanitized negotiation of a protected send.
 */
final class NegotiationErrorSanitizer
{
    /** An HTTP failure, classified from its status alone. */
    public const KIND_HTTP = 'http';

    /** A rejected or incompatible contract answer. */
    public const KIND_CONTRACT = 'contract_incompatibility';

    /** A protocol version mismatch. */
    public const KIND_PROTOCOL_VERSION = 'protocol_version';

    /** A malformed negotiation answer. */
    public const KIND_MALFORMED = 'malformed_response';

    /** A transport failure of the negotiation. */
    public const KIND_TRANSPORT = 'transport';

    /** A cancelled negotiation. */
    public const KIND_CANCELLED = 'cancelled';

    /** Any other failure: a fixed diagnostic. */
    public const KIND_UNKNOWN = 'unknown';

    /**
     * Extracts the sanitized scalars of a failed negotiation.
     *
     * The untrusted failure is read here and never returned: only its HTTP
     * status, the kind of its taxonomy and the retry delay of a rate limit
     * are kept.
     *
     * @return array{status: int, kind: string, retry_after_seconds: ?float}
     */
    public static function describe(EnvaiException $exception): array
    {
        if ($exception instanceof ApiException) {
            return [
                'status' => $exception->httpStatus,
                'kind' => self::KIND_HTTP,
                'retry_after_seconds' => $exception instanceof RateLimitException ? $exception->retryAfterSeconds : null,
            ];
        }

        $kind = match (true) {
            $exception instanceof ContractCompatibilityException => self::KIND_CONTRACT,
            $exception instanceof ProtocolVersionException => self::KIND_PROTOCOL_VERSION,
            $exception instanceof ProtocolViolationException => self::KIND_MALFORMED,
            $exception instanceof TransportException => self::KIND_TRANSPORT,
            $exception instanceof OperationCancelledException => self::KIND_CANCELLED,
            default => self::KIND_UNKNOWN,
        };

        return ['status' => 0, 'kind' => $kind, 'retry_after_seconds' => null];
    }

    /**
     * Raises the fresh diagnostic of a failed negotiation.
     *
     * Call this after describe() returned and outside the catch that held
     * the untrusted failure, so that no frame of the raised exception
     * carries that failure as an argument.
     *
     * @param  array{status: int, kind: string, retry_after_seconds: ?float}  $diagnostic
     */
    public static function raise(string $operation, array $diagnostic): never
    {
        $status = $diagnostic['status'];
        $kind = $diagnostic['kind'];

        if ($kind === self::KIND_HTTP && $status !== 0) {
            $message = sprintf('%s failed with HTTP %d.', $operation, $status);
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
            $retryAfter = $diagnostic['retry_after_seconds'];

            throw match (true) {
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

        throw match ($kind) {
            self::KIND_CONTRACT => new ContractCompatibilityException($operation.' failed due to a contract incompatibility.'),
            self::KIND_PROTOCOL_VERSION => new ProtocolVersionException($operation.' failed due to a protocol version mismatch.'),
            self::KIND_MALFORMED => new ProtocolViolationException($operation.' response is malformed.'),
            self::KIND_TRANSPORT => new TransportException($operation.' transport failed.'),
            self::KIND_CANCELLED => new OperationCancelledException($operation.' was cancelled.'),
            default => new ProtocolViolationException($operation.' failed.'),
        };
    }
}
