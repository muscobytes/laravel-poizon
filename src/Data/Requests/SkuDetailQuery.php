<?php

namespace Muscobytes\Poizon\Data\Requests;

use Muscobytes\Poizon\Internal\InputValidator;

final readonly class SkuDetailQuery extends Query
{
    private const SCHEMA = ['dwSpuId' => 'signed_long', 'distSpuId' => 'string', 'dwSkuId' => 'signed_longs', 'distSkuId' => 'strings', 'distPlatform' => 'string'];

    private array $parameters;

    public int|string|null $dwSpuId;

    // Validate before a weak PHP caller can coerce a float or bool to int.
    public function __construct(#[\SensitiveParameter] mixed $dwSpuId = null, #[\SensitiveParameter] public ?string $distSpuId = null, #[\SensitiveParameter] public ?array $dwSkuId = null, #[\SensitiveParameter] public ?array $distSkuId = null, #[\SensitiveParameter] public ?string $distPlatform = null)
    {
        $this->parameters = InputValidator::parameters(array_filter(get_defined_vars(), static fn ($v) => $v !== null), self::SCHEMA);
        $this->dwSpuId = $dwSpuId;
    }

    public static function fromArray(#[\SensitiveParameter] array $parameters): self
    {
        return new self(...InputValidator::parameters($parameters, self::SCHEMA));
    }

    public function parameters(): array
    {
        return $this->parameters;
    }
}
