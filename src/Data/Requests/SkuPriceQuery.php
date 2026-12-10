<?php

namespace Muscobytes\Poizon\Data\Requests;

use Muscobytes\Poizon\Internal\InputValidator;

final readonly class SkuPriceQuery extends Query
{
    private const SCHEMA = ['dwSkuIds' => 'signed_longs', 'hasPrice' => 'bool'];

    private array $parameters;

    public function __construct(#[\SensitiveParameter] public ?array $dwSkuIds = null, #[\SensitiveParameter] public ?bool $hasPrice = null)
    {
        $this->parameters = InputValidator::parameters(array_filter(get_defined_vars(), static fn ($v) => $v !== null), self::SCHEMA, ['dwSkuIds']);
    }

    public static function fromArray(#[\SensitiveParameter] array $parameters): self
    {
        return new self(...InputValidator::parameters($parameters, self::SCHEMA, ['dwSkuIds']));
    }

    public function parameters(): array
    {
        return $this->parameters;
    }
}
