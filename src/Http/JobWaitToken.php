<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Http;

use Digitalygo\Envai\Contracts\CancellationToken;
use Digitalygo\Envai\Exceptions\OperationCancelledException;
use Digitalygo\Envai\Exceptions\WaitTimeoutException;

/** @internal One observation history for a complete polling wait, including negotiation. */
final class JobWaitToken implements CancellationToken
{
    private readonly float $deadline;

    /** @var OperationCancelledException::class|WaitTimeoutException::class|null */
    private ?string $stop = null;

    public function __construct(float $timeoutSeconds, private readonly ?CancellationToken $caller)
    {
        $this->deadline = hrtime(true) / 1e9 + $timeoutSeconds;
    }

    public function isCancelled(): bool
    {
        $this->inspect();

        return $this->stop !== null;
    }

    public function throwIfCancelled(): void
    {
        $this->remaining();
    }

    public function remaining(): float
    {
        $remaining = $this->inspect();
        if ($this->stop === OperationCancelledException::class) {
            throw new OperationCancelledException('The operation was cancelled.');
        }
        if ($this->stop === WaitTimeoutException::class) {
            throw new WaitTimeoutException('The job wait timed out; the remote outcome remains unknown.');
        }

        return $remaining;
    }

    public function remainingMilliseconds(): int
    {
        return max(1, (int) ceil($this->remaining() * 1000));
    }

    private function inspect(): float
    {
        if ($this->stop !== null) {
            return 0;
        }
        // A boolean token carries no timestamp. Cancellation wins only when
        // first seen before expiry or in the same sample, never retrospectively.
        $cancelled = $this->caller?->isCancelled() ?? false;
        $remaining = $this->deadline - hrtime(true) / 1e9;
        if ($cancelled) {
            $this->stop = OperationCancelledException::class;
        } elseif ($remaining <= 0) {
            $this->stop = WaitTimeoutException::class;
        }

        return $remaining;
    }
}
