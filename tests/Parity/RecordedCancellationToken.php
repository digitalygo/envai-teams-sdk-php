<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Tests\Parity;

use Digitalygo\Envai\Contracts\CancellationToken;
use Digitalygo\Envai\Exceptions\OperationCancelledException;

/**
 * Cancels the caller-owned wait once the loopback server has recorded the
 * requested number of task reads.
 *
 * The server records a request before it answers, so the token observes the
 * cancellation right after the corresponding read returns. This models a
 * caller that stops waiting locally; it never sends a remote cancellation.
 */
final class RecordedCancellationToken implements CancellationToken
{
    public function __construct(
        private readonly string $recordFile,
        private readonly int $cancelAfterTaskReads,
    ) {}

    public function isCancelled(): bool
    {
        $reads = 0;
        foreach (explode("\n", (string) @file_get_contents($this->recordFile)) as $line) {
            if (trim($line) === '') {
                continue;
            }
            $decoded = json_decode($line, true);
            if (! is_array($decoded)) {
                continue;
            }
            $path = (string) ($decoded['request']['path'] ?? '');
            if (str_contains($path, '/tasks/') && ! str_ends_with($path, '/cancel')) {
                $reads++;
            }
        }

        return $reads >= $this->cancelAfterTaskReads;
    }

    public function throwIfCancelled(): void
    {
        if ($this->isCancelled()) {
            throw new OperationCancelledException('The operation was cancelled.');
        }
    }
}
