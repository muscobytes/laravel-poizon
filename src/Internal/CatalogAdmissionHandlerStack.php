<?php

namespace Muscobytes\Poizon\Internal;

use GuzzleHttp\HandlerStack;

/** @internal */
final class CatalogAdmissionHandlerStack extends HandlerStack
{
    private array $last = [];

    public function __construct(private readonly HandlerStack $stack) {}

    public function push(callable $middleware, string $name = ''): void
    {
        if ($this->last !== []) {
            $this->stack->push(...$this->last);
        }

        $this->last = [$middleware, $name];
    }

    public function wrapStub(callable $wrap): void
    {
        [$stub, $name] = $this->last;
        $this->stack->push($wrap($stub), $name);
    }
}
