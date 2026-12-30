<?php

declare(strict_types=1);

namespace Digitalygo\Envai\Contract;

/** @internal */
final readonly class OperationDefinition
{
    /** @param list<ContractScope> $scopes */
    public function __construct(public ContractOperation $operation, public string $method, public string $path, public array $scopes, public \stdClass $schema, public string $pointer, public bool $guest) {}
}
