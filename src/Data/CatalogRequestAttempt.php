<?php

namespace Muscobytes\Poizon\Data;

use Closure;
use Muscobytes\Poizon\Enums\Operation;

final readonly class CatalogRequestAttempt
{
    public function __construct(
        public Operation $operation,
        public ?string $connection,
        public ?int $authorizationId,
        public int $attempt,
        public ?string $operationId,
        private Closure $checkBackoff,
    ) {}

    public function checkBackoff(): bool
    {
        return ($this->checkBackoff)();
    }
}
