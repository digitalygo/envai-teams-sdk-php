<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Exceptions;

/**
 * A waiter deadline expired before a terminal outcome was observed.
 *
 * The remote outcome remains unknown: the waiter never reports a terminal
 * status after its deadline and never sends a remote cancellation.
 */
final class WaitTimeoutException extends EnvaiException {}
