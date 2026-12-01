<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Streaming\Events;

/**
 * A valid envelope with a known `type` whose payload does not validate
 * against the strict event schema.
 *
 * The current Envai alpha can violate the normative schema (for example an
 * interrupted `turn.failed` with an empty usage object). Instead of dropping
 * the event or fabricating values, the decoder delivers this event with the
 * complete list of payload violations and the original payload array.
 * The violated wire type is `envelope->type`.
 *
 * Rejected potential PII family or dictionary-bearing events are the
 * exception: any `turn.anonymization.*` / `turn.dictionary.*` event or any
 * event carrying dictionary/anonymization metadata or placeholder keys
 * returns only a neutral fixed diagnostic and minimal strictly validated
 * event identity, with no untrusted `raw`, `data`, `agent`, or `extra`.
 */
final readonly class ProtocolViolationEvent extends AtpEvent
{
    public const REDACTED_DIAGNOSTIC = 'Rejected potential PII or dictionary-bearing event failed protocol validation.';

    /** @var list<string> */
    private const KNOWN_TYPES = [
        'ping',
        'chat.title.updated',
        'chat.cron.wakeup',
        'chat.delivery.queued',
        'chat.delivery.delivered',
        'billing.limit_reached',
        'billing.credit_exhausted',
        'task.event',
        'task.started',
        'task.completed',
        'task.failed',
        'task.cancelled',
        'turn.started',
        'turn.completed',
        'turn.cancelled',
        'turn.failed',
        'turn.steered',
        'turn.anonymization.started',
        'turn.anonymization.finished',
        'turn.dictionary.delta',
        'agent.started',
        'agent.plan',
        'agent.text.delta',
        'agent.text.done',
        'agent.reasoning.delta',
        'agent.reasoning.done',
        'agent.delegated',
        'agent.tool.start',
        'agent.tool.delta',
        'agent.tool.complete',
        'agent.tool.request',
        'agent.tool.result',
        'agent.escalate',
        'agent.escalation.result',
        'agent.artifact',
        'agent.context.compacting',
        'agent.context.compacted',
        'agent.done',
        'agent.failed',
        'approval.request',
        'approval.response',
        'approval.expire',
    ];

    /** @var list<string> */
    public array $violations;

    /** @var array<string, mixed> */
    public array $data;

    /**
     * @param  list<string>  $violations  Every payload violation found, not just the first.
     * @param  array<string, mixed>  $data  The original payload array, untouched unless it is a potential PII/dictionary-bearing event.
     */
    public function __construct(
        EventEnvelope $envelope,
        array $violations,
        array $data,
    ) {
        $sanitized = self::sanitize($envelope, $violations, $data);
        parent::__construct($sanitized['envelope']);
        $this->violations = $sanitized['violations'];
        $this->data = $sanitized['data'];
    }

    public static function type(): string
    {
        return 'protocol.violation';
    }

    /**
     * @param  list<string>  $violations
     * @param  array<string, mixed>  $data
     * @return array{envelope: EventEnvelope, violations: list<string>, data: array<string, mixed>}
     */
    private static function sanitize(EventEnvelope $envelope, array $violations, array $data): array
    {
        if (! self::isPiiEvent($envelope, $data)) {
            return ['envelope' => $envelope, 'violations' => $violations, 'data' => $data];
        }

        $cleanEnvelope = new EventEnvelope(
            v: in_array($envelope->v, [2, 3], true) ? $envelope->v : 0,
            id: self::validatedId($envelope->id, 'evt_'),
            seq: $envelope->seq >= 0 ? $envelope->seq : 0,
            ts: self::validatedTimestamp($envelope->ts),
            chatId: self::validatedId($envelope->chatId, 'cht_'),
            turnId: $envelope->turnId !== null ? self::validatedNullableId($envelope->turnId, 'cmpl_') : null,
            agent: null,
            type: in_array($envelope->type, self::KNOWN_TYPES, true) ? $envelope->type : self::type(),
            extra: [],
            raw: [],
        );

        return [
            'envelope' => $cleanEnvelope,
            'violations' => [self::REDACTED_DIAGNOSTIC],
            'data' => [],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function isPiiEvent(EventEnvelope $envelope, array $data): bool
    {
        $type = $envelope->type;
        if (str_starts_with($type, 'turn.anonymization.') || str_starts_with($type, 'turn.dictionary.')) {
            return true;
        }

        return self::containsSensitiveField($data)
            || self::containsSensitiveField($envelope->raw)
            || self::containsSensitiveField($envelope->extra)
            || ($envelope->agent !== null && self::containsSensitiveField($envelope->agent->extra));
    }

    private static function isSensitiveKey(string $key): bool
    {
        if (in_array($key, ['dictionary', 'dictionary_delta', 'dictionary_revision', 'anonymize'], true)) {
            return true;
        }

        if (str_starts_with($key, 'dictionary_') || str_starts_with($key, 'anonymiz')) {
            return true;
        }

        return preg_match('/^\[[A-Z][A-Z0-9_]*_[0-9]+\]$/D', $key) === 1;
    }

    /**
     * @param  array<mixed, mixed>  $value
     */
    private static function containsSensitiveField(array $value): bool
    {
        foreach ($value as $key => $item) {
            if (is_string($key) && self::isSensitiveKey($key)) {
                return true;
            }
            if (is_array($item) && self::containsSensitiveField($item)) {
                return true;
            }
        }

        return false;
    }

    private static function validatedId(string $value, string $prefix): string
    {
        return preg_match('/^'.preg_quote($prefix, '/').'[0-7][0-9a-hjkmnp-tv-zA-HJKMNP-TV-Z]{25}$/D', $value) === 1 ? $value : '';
    }

    private static function validatedNullableId(string $value, string $prefix): ?string
    {
        return preg_match('/^'.preg_quote($prefix, '/').'[0-7][0-9a-hjkmnp-tv-zA-HJKMNP-TV-Z]{25}$/D', $value) === 1 ? $value : null;
    }

    private static function validatedTimestamp(string $value): string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,9})?(?:Z|[+-]\d{2}:\d{2})$/D', $value) === 1 ? $value : '';
    }
}
