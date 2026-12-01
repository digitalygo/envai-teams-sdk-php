<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Streaming\Events;

use Digitalygo\Envai\Models\Usage\BillingState;
use Digitalygo\Envai\Models\Usage\UsageCost;

/**
 * The active turn was cancelled (for example `user_cancelled`). The chat
 * stays idle and accepts new messages.
 *
 * On a protected turn the wire may also carry `anonymize: true`,
 * `dictionaryRevision` and `dictionaryDelta` (the cumulative turn delta).
 * They stay null on unprotected turns. The delta is sensitive and is
 * never included in exception messages or log output by this SDK.
 */
final readonly class TurnCancelledEvent extends AtpEvent
{
    /**
     * @param  array<string, mixed>  $extra
     * @param  array<string, string>|null  $dictionaryDelta
     */
    public function __construct(
        EventEnvelope $envelope,
        public string $turnId,
        public string $reason,
        public Usage $usage,
        public ?float $cost,
        public Usage $chatUsage,
        public ?float $chatCost,
        array $extra = [],
        public ?BillingState $billing = null,
        public ?UsageCost $usageCost = null,
        public ?bool $anonymize = null,
        public ?int $dictionaryRevision = null,
        public ?array $dictionaryDelta = null,
    ) {
        parent::__construct($envelope, $extra);
    }

    public static function type(): string
    {
        return 'turn.cancelled';
    }
}
