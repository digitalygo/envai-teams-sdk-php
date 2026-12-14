<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Http;

/**
 * The dedicated job read a task snapshot request negotiates.
 *
 * The generic detached task read negotiates `detached_background`. A waiter
 * that owns a specific job lifecycle negotiates its own capability instead,
 * so a dedicated independent job read requires only `independent_jobs` and a
 * dedicated delegated job read requires only `delegated_job_lifecycle`.
 */
enum JobReadMode: string
{
    case Independent = 'independent_jobs';
    case Delegated = 'delegated_job_lifecycle';
}
