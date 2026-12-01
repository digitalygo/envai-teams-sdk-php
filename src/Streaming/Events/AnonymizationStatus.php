<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Streaming\Events;

/**
 * Outcome of the initial privacy preflight of an admitted
 * `anonymize: true` turn (`turn.anonymization.finished`).
 *
 * This is a snapshot at preflight completion: a later provider or tool
 * failure or cancellation does not change it.
 */
enum AnonymizationStatus: string
{
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
}
