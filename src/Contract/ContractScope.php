<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Contract;

enum ContractScope: string
{
    case HumanSession = 'human_session';
    case PublicCallback = 'public_callback';
    case InternalService = 'internal_service';
    case BillingService = 'billing_service';
}
