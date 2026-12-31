<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Tools\Execution;

/** Sender that supports explicit, call-local PII opt-ins. */
interface PiiToolOutputSender extends ToolOutputSender
{
    /** @param list<string> $piiFields */
    public function submitWithPii(string $chatId, string $callId, string $output, bool $isError, array $piiFields): void;
}
