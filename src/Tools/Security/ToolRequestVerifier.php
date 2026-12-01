<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Tools\Security;

use Digitalygo\Envai\Exceptions\ProtocolViolationException;
use Digitalygo\Envai\Models\Json\CanonicalJsonSerializer;
use Digitalygo\Envai\Models\Json\JsonObject;
use Digitalygo\Envai\Streaming\Atp\Payload;
use Digitalygo\Envai\Streaming\Events\AgentToolRequestEvent;
use Digitalygo\Envai\Streaming\Events\ScopedToolSignature;

/**
 * Verifies the EdDSA signature of a client tool request before the handler
 * runs (verified before handler execution).
 *
 * Rules:
 *
 * - the signature algorithm must be exactly `EdDSA`;
 * - the public key is resolved from the JWKS by `kid` through the
 *   JwksResolver (one forced refresh per unknown kid);
 * - the resolved key must be an Ed25519 signature key (kty OKP, crv Ed25519,
 *   use sig);
 * - the preimage is exactly
 *   `call_id + "\n" + tool_name + "\n" + canonical_json(args)` where the
 *   args are canonicalized per RFC 8785 over the typed JsonObject itself;
 *   the wrapper carries the object/list semantics at depth 0 and the
 *   decoder types every nested value, so a request without arguments
 *   canonicalizes to `{}`, exactly like the gateway signer;
 * - the signature is base64url (padded or unpadded, both accepted) and is
 *   verified with sodium_crypto_sign_verify_detached.
 *
 * Every failure throws ProtocolViolationException with a reason but NEVER
 * includes signature bytes, the preimage or key material in the message.
 * A valid signature proves origin and integrity, not freshness or
 * exactly-once.
 *
 * `verifyScoped()` is the strict foreground ATP v3 counterpart: it
 * requires the typed `signature.scoped` proof (version integer `1`),
 * binds the authoritative envelope `chat_id`/`turn_id` to the expected
 * local context, resolves the scoped `kid` on its own (rotation may
 * make it differ from the legacy `kid`) and verifies the exact
 * `envai-teams:client-tool:scope:v1\n<chat_id>\n<turn_id>\n<call_id>\n<tool_name>\n<rfc8785_args>`
 * preimage. It never falls back to the legacy signature, even when the
 * legacy proof would verify. Scope is validated before any JWKS
 * resolution, and every strict failure is a neutral
 * ProtocolViolationException with no arguments, proof bytes, key
 * material or chained cause in the message.
 */
final class ToolRequestVerifier
{
    private const ALG_EDDSA = 'EdDSA';

    private const KEY_KTY = 'OKP';

    private const KEY_CRV = 'Ed25519';

    private const KEY_USE = 'sig';

    private const CONTRACT_VERSION = 3;

    private const SCOPED_VERSION = 1;

    private const SCOPED_PREFIX = "envai-teams:client-tool:scope:v1\n";

    public function __construct(
        private readonly JwksResolver $resolver,
    ) {}

    /**
     * @throws ProtocolViolationException when the request cannot be verified.
     */
    public function verify(AgentToolRequestEvent $event): VerifiedToolRequest
    {
        $signature = $event->signature;

        if ($signature->alg !== self::ALG_EDDSA) {
            throw self::failure('the signature algorithm must be EdDSA');
        }

        $entry = $this->resolveKey($signature->kid);
        $this->assertUsableKey($entry);

        $preimage = $this->preimage($event);

        $signatureBytes = self::decodeSignature($signature->sig);
        $publicKey = self::decodePublicKey($entry->x);

        if (! sodium_crypto_sign_verify_detached($signatureBytes, $preimage, $publicKey)) {
            throw self::failure('the signature does not verify against the signing key');
        }

        $canonicalArgs = CanonicalJsonSerializer::serialize($event->args);
        $arguments = Payload::typed(json_decode($canonicalArgs, false, 512, JSON_THROW_ON_ERROR));

        if (! $arguments instanceof JsonObject) {
            throw self::failure('verified arguments must remain a JSON object');
        }

        return new VerifiedToolRequest($event->callId, $event->toolName, $arguments, $signature);
    }

    /**
     * Strictly verifies a foreground ATP v3 scoped tool request against
     * the expected local chat and turn context. The legacy `verify()`
     * path is unchanged and is never used as a fallback here.
     *
     * @throws ProtocolViolationException when the request cannot be verified.
     */
    public function verifyScoped(AgentToolRequestEvent $event, string $expectedChatId, string $expectedTurnId): VerifiedToolRequest
    {
        $envelope = $event->envelope;

        if ($envelope->v !== self::CONTRACT_VERSION || $envelope->turnId === null) {
            throw self::failure('the scoped proof requires an ATP v3 foreground event');
        }

        if (! self::isScopedId($expectedChatId, 'cht_')
            || ! self::isScopedId($envelope->chatId, 'cht_')
            || ! self::isScopedId($expectedTurnId, 'cmpl_')
            || ! self::isScopedId($envelope->turnId, 'cmpl_')
            || ! self::isScopedId($event->callId, 'tc_')
            || ! self::isScopedToolName($event->toolName)
        ) {
            throw self::failure('the scoped tool request coordinates are invalid');
        }

        if (! hash_equals($expectedChatId, $envelope->chatId) || ! hash_equals($expectedTurnId, $envelope->turnId)) {
            throw self::failure('the scoped tool request does not match the expected chat or turn');
        }

        $scoped = self::scopedProof($event);

        try {
            $canonicalArgs = CanonicalJsonSerializer::serialize($event->args);
        } catch (\InvalidArgumentException) {
            throw self::failure('the tool arguments cannot be canonicalized');
        }

        $signatureBytes = self::decodeScopedBase64Url($scoped->sig, SODIUM_CRYPTO_SIGN_BYTES);

        try {
            $entry = $this->resolver->get($scoped->kid);
        } catch (\Throwable) {
            throw self::failure('the scoped signing key cannot be resolved');
        }

        self::assertUsableScopedKey($entry);

        $publicKey = self::decodeScopedBase64Url($entry->x, SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES);

        $preimage = self::SCOPED_PREFIX.$envelope->chatId."\n".$envelope->turnId."\n".$event->callId."\n".$event->toolName."\n".$canonicalArgs;

        if (! sodium_crypto_sign_verify_detached($signatureBytes, $preimage, $publicKey)) {
            throw self::failure('the scoped signature does not verify against the signing key');
        }

        $arguments = Payload::typed(json_decode($canonicalArgs, false, 512, JSON_THROW_ON_ERROR));

        if (! $arguments instanceof JsonObject) {
            throw self::failure('verified arguments must remain a JSON object');
        }

        return new VerifiedToolRequest($event->callId, $event->toolName, $arguments, $event->signature, $scoped);
    }

    private function resolveKey(string $kid): JwkEntry
    {
        try {
            return $this->resolver->get($kid);
        } catch (\Throwable $exception) {
            $reason = $exception->getMessage() !== '' ? $exception->getMessage() : 'cannot resolve the signing key';

            throw new ProtocolViolationException(
                'client tool signature verification failed: '.$reason,
                [],
                $exception,
            );
        }
    }

    private function assertUsableKey(JwkEntry $entry): void
    {
        if (
            $entry->kty !== self::KEY_KTY
            || $entry->crv !== self::KEY_CRV
            || $entry->use !== self::KEY_USE
            || $entry->alg !== self::ALG_EDDSA
        ) {
            throw self::failure('the resolved signing key is not an Ed25519 signature key');
        }
    }

    private function preimage(AgentToolRequestEvent $event): string
    {
        try {
            $canonicalArgs = CanonicalJsonSerializer::serialize($event->args);
        } catch (\InvalidArgumentException) {
            throw self::failure('the tool arguments cannot be canonicalized');
        }

        return $event->callId."\n".$event->toolName."\n".$canonicalArgs;
    }

    /**
     * @return non-empty-string
     */
    private static function decodeSignature(string $sig): string
    {
        $bytes = self::decodeBase64Url($sig);

        if ($bytes === null) {
            throw self::failure('the signature is not valid base64url');
        }

        if (strlen($bytes) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw self::failure('the signature has an invalid length');
        }

        return $bytes;
    }

    /**
     * @return non-empty-string
     */
    private static function decodePublicKey(string $x): string
    {
        $bytes = self::decodeBase64Url($x);

        if ($bytes === null) {
            throw self::failure('the signing key is not valid base64url');
        }

        if (strlen($bytes) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw self::failure('the signing key has an invalid length');
        }

        return $bytes;
    }

    /**
     * Decodes base64url with padding tolerance: both the unpadded form the
     * wire carries and a padded form are accepted and normalized. Returns
     * null when the value is not valid base64.
     */
    private static function decodeBase64Url(string $value): ?string
    {
        $normalized = strtr($value, '-_', '+/');
        $remainder = strlen($normalized) % 4;

        if ($remainder === 1) {
            return null;
        }

        if ($remainder > 0) {
            $normalized .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode($normalized, true);

        return $decoded === false ? null : $decoded;
    }

    /**
     * Returns the normalized typed scoped proof of the event: the typed
     * `ToolSignature::$scoped` when present, otherwise the raw decoded
     * `extra['scoped']` array normalized here. A missing proof, a
     * non-integer or unsupported version, or a missing kid/sig is a
     * strict failure without fallback to the legacy signature.
     */
    private static function scopedProof(AgentToolRequestEvent $event): ScopedToolSignature
    {
        $signature = $event->signature;
        $scoped = $signature->scoped;

        if ($scoped !== null) {
            if ($scoped->version !== self::SCOPED_VERSION || $scoped->kid === '' || $scoped->sig === '') {
                throw self::failure('the scoped proof is malformed or has an unsupported version');
            }

            return $scoped;
        }

        if (! array_key_exists('scoped', $signature->extra)) {
            throw self::failure('the scoped proof is missing');
        }

        $raw = $signature->extra['scoped'];

        if (! is_array($raw)) {
            throw self::failure('the scoped proof is malformed or has an unsupported version');
        }

        $version = $raw['version'] ?? null;
        $kid = $raw['kid'] ?? null;
        $sig = $raw['sig'] ?? null;

        if (! is_int($version) || $version !== self::SCOPED_VERSION || ! is_string($kid) || $kid === '' || ! is_string($sig) || $sig === '') {
            throw self::failure('the scoped proof is malformed or has an unsupported version');
        }

        $extra = [];

        foreach (array_diff_key($raw, array_flip(['version', 'kid', 'sig'])) as $extraKey => $extraValue) {
            if (is_string($extraKey)) {
                $extra[$extraKey] = $extraValue;
            }
        }

        return new ScopedToolSignature(
            version: $version,
            kid: $kid,
            sig: $sig,
            extra: $extra,
        );
    }

    private static function assertUsableScopedKey(JwkEntry $entry): void
    {
        if (
            $entry->kty !== self::KEY_KTY
            || $entry->crv !== self::KEY_CRV
            || $entry->use !== self::KEY_USE
            || $entry->alg !== self::ALG_EDDSA
        ) {
            throw self::failure('the scoped signing key is not an Ed25519 signature key');
        }
    }

    /**
     * Decodes canonical unpadded base64url as carried on the wire: no
     * padding, no whitespace and no non-canonical trailing bits, with
     * the decoded length pinned to the sodium constant.
     *
     * @param  positive-int  $expectedLength
     * @return non-empty-string
     */
    private static function decodeScopedBase64Url(string $value, int $expectedLength): string
    {
        if ($value === '' || preg_match('/\A[A-Za-z0-9_-]+\z/', $value) !== 1) {
            throw self::failure('the scoped proof is not canonical unpadded base64url');
        }

        $normalized = strtr($value, '-_', '+/');
        $remainder = strlen($normalized) % 4;

        if ($remainder === 1) {
            throw self::failure('the scoped proof is not canonical unpadded base64url');
        }

        if ($remainder > 0) {
            $normalized .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode($normalized, true);

        if ($decoded === false || strlen($decoded) !== $expectedLength) {
            throw self::failure('the scoped proof has an invalid length');
        }

        if (rtrim(strtr(base64_encode($decoded), '+/', '-_'), '=') !== $value) {
            throw self::failure('the scoped proof is not canonical unpadded base64url');
        }

        return $decoded;
    }

    private static function isScopedId(string $value, string $prefix): bool
    {
        $suffixLength = strlen($value) - strlen($prefix);

        if ($suffixLength < 1 || $suffixLength > 64 || ! str_starts_with($value, $prefix)) {
            return false;
        }

        return preg_match('/\A[A-Za-z0-9_-]+\z/', substr($value, strlen($prefix))) === 1;
    }

    private static function isScopedToolName(string $value): bool
    {
        return strlen($value) >= 1 && strlen($value) <= 255 && preg_match('/\A[a-z][a-z0-9_]{0,254}\z/', $value) === 1;
    }

    private static function failure(string $reason): ProtocolViolationException
    {
        return new ProtocolViolationException('client tool signature verification failed: '.$reason);
    }
}
