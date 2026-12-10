<?php

namespace Muscobytes\Poizon\Tests;

use Illuminate\Support\Facades\Http;
use Mockery;
use Muscobytes\Poizon\Data\AuthorizationReference;
use Muscobytes\Poizon\Data\CredentialSnapshot;
use Muscobytes\Poizon\Data\Requests\SkuDetailQuery;
use Muscobytes\Poizon\Data\Requests\SkuListQuery;
use Muscobytes\Poizon\Data\Requests\SkuPriceQuery;
use Muscobytes\Poizon\Data\Requests\SpuListQuery;
use Muscobytes\Poizon\Data\Sku;
use Muscobytes\Poizon\Data\SkuPrice;
use Muscobytes\Poizon\Data\Spu;
use Muscobytes\Poizon\Exceptions\InvalidRequestException;
use Muscobytes\Poizon\Exceptions\ProtocolException;
use Muscobytes\Poizon\PoizonClient;
use Muscobytes\Poizon\Services\AuthorizationManager;
use Muscobytes\Poizon\Services\PoizonOpenPlatformSigner;
use PHPUnit\Framework\Attributes\DataProvider;

class CatalogSyncTest extends TestCase
{
    public static function windows(): array
    {
        return [
            [[]],
            [['modifyStartTime' => null, 'modifyEndTime' => null]],
            [['modifyStartTime' => 0]],
            [['modifyEndTime' => '1787786149000']],
            [['modifyStartTime' => '1787786149000', 'modifyEndTime' => 1787786149000]],
            [['modifyStartTime' => 1787786149001, 'modifyEndTime' => 1787786149000]],
            [['modifyStartTime' => '9223372036854775807']],
        ];
    }

    #[DataProvider('windows')]
    public function test_windows_share_validation_and_omit_null_in_both_creation_paths(array $window): void
    {
        $expected = array_map(static fn ($value) => (int) $value, array_filter($window, static fn ($value) => $value !== null));
        foreach ([SpuListQuery::class, SkuListQuery::class] as $class) {
            $constructed = new $class(...$window);
            $fromArray = $class::fromArray($window);
            $this->assertSame($expected, $constructed->parameters());
            $this->assertSame($expected, $fromArray->parameters());
            $this->assertSame($expected['modifyStartTime'] ?? null, $constructed->modifyStartTime);
            $this->assertSame($expected['modifyEndTime'] ?? null, $fromArray->modifyEndTime);
        }
    }

    public static function invalidWindowValues(): array
    {
        return array_map(static fn ($value) => [$value], [true, false, 1787786149000.0, -1, '-1', '1.5', '1e3', '', [], '9223372036854775808']);
    }

    #[DataProvider('invalidWindowValues')]
    public function test_raw_window_types_are_rejected_before_php_coercion(mixed $value): void
    {
        foreach ([SpuListQuery::class, SkuListQuery::class] as $class) {
            foreach (['modifyStartTime', 'modifyEndTime'] as $field) {
                foreach (['constructor', 'fromArray'] as $path) {
                    try {
                        $path === 'constructor' ? new $class(...[$field => $value]) : $class::fromArray([$field => $value]);
                        $this->fail('Invalid raw timestamp was accepted.');
                    } catch (InvalidRequestException) {
                        $this->addToAssertionCount(1);
                    }
                }
            }
        }
    }

    public static function querySkuValues(): array
    {
        return [[true], [false], [null]];
    }

    #[DataProvider('querySkuValues')]
    public function test_query_sku_preserves_false_and_omits_null(?bool $value): void
    {
        $expected = $value === null ? [] : ['querySku' => $value];
        foreach ([new SpuListQuery(querySku: $value), SpuListQuery::fromArray(['querySku' => $value])] as $query) {
            $this->assertSame($expected, $query->parameters());
            $this->assertSame($value, $query->querySku);
        }
    }

    public static function invalidBooleans(): array
    {
        return [[0], [1], ['false'], ['true'], [''], [0.0], [[]]];
    }

    #[DataProvider('invalidBooleans')]
    public function test_query_sku_does_not_coerce_weak_caller_values(mixed $value): void
    {
        foreach (['constructor', 'fromArray'] as $path) {
            try {
                $path === 'constructor' ? new SpuListQuery(querySku: $value) : SpuListQuery::fromArray(['querySku' => $value]);
                $this->fail('Invalid raw boolean was accepted.');
            } catch (InvalidRequestException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_existing_positional_queries_and_validation_remain_compatible(): void
    {
        $spu = new SpuListQuery('12', 2000, ['10903'], ['opaque'], 'platform');
        $sku = new SkuListQuery('12', 2000, ['10903'], ['65412613'], ['opaque'], ['sku'], false, 'platform');
        $this->assertSame(['startId' => 12, 'pageSize' => 2000, 'dwSpuId' => [10903], 'distSpuId' => ['opaque'], 'distPlatform' => 'platform'], $spu->parameters());
        $this->assertSame(false, $sku->parameters()['hasPrice']);
        $this->assertArrayNotHasKey('modifyStartTime', $sku->parameters());
        $this->assertArrayNotHasKey('querySku', $spu->parameters());
        foreach ([['pageSize' => null], ['querySku' => null, 'access_token' => null], ['distStatus' => 'PRODUCT_OFF']] as $invalid) {
            try {
                SpuListQuery::fromArray($invalid);
                $this->fail('Existing invalid input changed behavior.');
            } catch (InvalidRequestException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_catalog_parameters_reach_the_signed_http_body_without_loss(): void
    {
        $this->mockAuthorization();
        Http::fake(fn () => Http::response(['code' => 200, 'data' => ['spuList' => []]]));
        app(PoizonClient::class)->querySpuList(AuthorizationReference::forConnection('catalog-global'), new SpuListQuery(querySku: false, modifyStartTime: '1787786149000', modifyEndTime: 1787786149000));
        Http::assertSent(function ($request) {
            $body = $request->data();
            $sign = $body['sign'];
            unset($body['sign']);

            return $body['querySku'] === false
                && $body['modifyStartTime'] === 1787786149000
                && $body['modifyEndTime'] === 1787786149000
                && $sign === (new PoizonOpenPlatformSigner)->sign($body, 'test-secret');
        });
        Http::assertSentCount(1);
    }

    public static function signedCatalogFilters(): array
    {
        $input = [-1111, '-1112', 10903, '-9223372036854775808', '9223372036854775807', 0, '00042', '-00042'];
        $integers = [-1111, -1112, 10903, PHP_INT_MIN, PHP_INT_MAX, 0, 42, -42];

        return [
            'SPU list' => ['querySpuList', SpuListQuery::class, 'spuList', ['dwSpuId' => $input], ['dwSpuId' => $integers]],
            'SKU list' => ['querySkuList', SkuListQuery::class, 'skuList', ['dwSpuId' => $input, 'dwSkuId' => $input], ['dwSpuId' => $integers, 'dwSkuId' => $integers]],
            'SKU detail' => ['querySkuDetail', SkuDetailQuery::class, 'skuList', ['dwSpuId' => '-1112', 'dwSkuId' => $input], ['dwSpuId' => -1112, 'dwSkuId' => $integers]],
            'SKU detail minimum' => ['querySkuDetail', SkuDetailQuery::class, 'skuList', ['dwSpuId' => '-9223372036854775808'], ['dwSpuId' => PHP_INT_MIN]],
            'SKU detail maximum' => ['querySkuDetail', SkuDetailQuery::class, 'skuList', ['dwSpuId' => '9223372036854775807'], ['dwSpuId' => PHP_INT_MAX]],
            'SKU prices' => ['querySkuBidPrice', SkuPriceQuery::class, 'items', ['dwSkuIds' => $input], ['dwSkuIds' => $integers]],
        ];
    }

    #[DataProvider('signedCatalogFilters')]
    public function test_signed_catalog_filters_reach_the_http_body_in_both_creation_paths(
        string $method,
        string $queryClass,
        string $responseField,
        array $parameters,
        array $expected,
    ): void {
        $this->mockAuthorization();
        Http::fake(fn () => Http::response(['code' => 200, 'data' => [$responseField => []]]));
        $client = app(PoizonClient::class);
        $reference = AuthorizationReference::forConnection('catalog-global');

        $client->{$method}($reference, new $queryClass(...$parameters));
        $client->{$method}($reference, $queryClass::fromArray($parameters));

        Http::assertSentCount(2);
        foreach (Http::recorded() as [$request]) {
            $raw = $request->body();
            $body = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            foreach ($expected as $field => $value) {
                $this->assertSame($value, $body[$field]);
                $this->assertStringContainsString('"'.$field.'":'.json_encode($value, JSON_THROW_ON_ERROR), $raw);
            }
            $sign = $body['sign'];
            unset($body['sign']);
            $this->assertSame((new PoizonOpenPlatformSigner)->sign($body, 'test-secret'), $sign);
        }
    }

    public static function optionalCatalogFilters(): array
    {
        return [
            [SpuListQuery::class, 'dwSpuId', []],
            [SkuListQuery::class, 'dwSpuId', []],
            [SkuListQuery::class, 'dwSkuId', []],
            [SkuListQuery::class, 'hasPrice', []],
            [SkuDetailQuery::class, 'dwSpuId', []],
            [SkuDetailQuery::class, 'dwSkuId', []],
            [SkuPriceQuery::class, 'hasPrice', ['dwSkuIds' => [-1111]]],
        ];
    }

    #[DataProvider('optionalCatalogFilters')]
    public function test_optional_catalog_filters_preserve_omission_and_reject_array_null(string $queryClass, string $field, array $required): void
    {
        $withNull = $required + [$field => null];
        $this->assertSame($required, (new $queryClass(...$required))->parameters());
        $this->assertSame($required, (new $queryClass(...$withNull))->parameters());
        $this->assertSame($required, $queryClass::fromArray($required)->parameters());

        $this->expectException(InvalidRequestException::class);
        $queryClass::fromArray($withNull);
    }

    public static function invalidCatalogFilters(): array
    {
        $cases = [
            'negative SPU cursor' => ['querySpuList', SpuListQuery::class, ['startId' => -1]],
            'negative SKU cursor' => ['querySkuList', SkuListQuery::class, ['startId' => '-1']],
            'missing SKU price IDs' => ['querySkuBidPrice', SkuPriceQuery::class, []],
            'null SKU price IDs' => ['querySkuBidPrice', SkuPriceQuery::class, ['dwSkuIds' => null]],
            'empty SKU price IDs' => ['querySkuBidPrice', SkuPriceQuery::class, ['dwSkuIds' => []]],
            'empty SPU IDs' => ['querySpuList', SpuListQuery::class, ['dwSpuId' => []]],
            'sparse SKU IDs' => ['querySkuList', SkuListQuery::class, ['dwSkuId' => [1 => -1111]]],
            'associative SKU IDs' => ['querySkuDetail', SkuDetailQuery::class, ['dwSkuId' => ['sku' => -1111]]],
        ];
        foreach ([
            'below Long' => '-9223372036854775809',
            'above Long' => '9223372036854775808',
            'too many digits' => '-00000000000000000001',
            'float' => -1111.0,
            'fraction' => '-1111.5',
            'exponent' => '-1e3',
            'whitespace' => ' -1111',
            'newline' => "-1111\n",
            'leading plus' => '+1111',
            'true' => true,
            'false' => false,
        ] as $name => $id) {
            $cases['scalar '.$name] = ['querySkuDetail', SkuDetailQuery::class, ['dwSpuId' => $id]];
            $cases['list '.$name] = ['querySkuBidPrice', SkuPriceQuery::class, ['dwSkuIds' => [$id]]];
        }

        return $cases;
    }

    #[DataProvider('invalidCatalogFilters')]
    public function test_invalid_catalog_filters_are_rejected_before_http(string $method, string $queryClass, array $parameters): void
    {
        $this->mockAuthorization();
        Http::fake(fn () => Http::response(['code' => 200, 'data' => ['spuList' => [], 'skuList' => [], 'items' => []]]));
        $client = app(PoizonClient::class);
        $reference = AuthorizationReference::forConnection('catalog-global');

        foreach (['constructor', 'fromArray'] as $path) {
            try {
                $query = $path === 'constructor' ? new $queryClass(...$parameters) : $queryClass::fromArray($parameters);
                $client->{$method}($reference, $query);
                $this->fail('Invalid catalog filter was accepted through '.$path.'.');
            } catch (InvalidRequestException) {
                Http::assertNothingSent();
            }
        }
    }

    public function test_spu_fixture_preserves_description_cursor_and_nested_unknown_fields(): void
    {
        $this->mockAuthorization();
        Http::fake(fn () => Http::response(file_get_contents(__DIR__.'/fixtures/catalog/spu-list.json')));
        $result = app(PoizonClient::class)->querySpuList(AuthorizationReference::forConnection('catalog-global'), new SpuListQuery(dwSpuId: [10903], querySku: true));
        $data = $result->data;
        $spu = $data->spuList[0];
        $this->assertSame(1, $data->total);
        $this->assertFalse($data->has('lastId'));
        $this->assertFalse($data->has('hasMore'));
        $this->assertSame('10903', $spu->dwSpuId);
        $this->assertSame(311943, $spu->extraFields['id']);
        $this->assertSame('Control description', $spu->extraFields['productDesc']);
        $this->assertSame('PRODUCT_ON', $spu->extraFields['distStatus']);
        $this->assertSame('65412648', $spu->skuList[0]->dwSkuId);
        $this->assertFalse($spu->skuList[0]->has('dwSpuId'));
        $this->assertFalse($spu->skuList[0]->has('minBidPrice'));
    }

    public function test_spu_page_preserves_negative_product_ids_and_pagination(): void
    {
        $this->mockAuthorization();
        Http::fake(fn () => Http::response([
            'code' => 200,
            'data' => [
                'spuList' => [
                    ['id' => 172698471, 'dwSpuId' => -1111, 'skuList' => [['dwSkuId' => -1111, 'dwSpuId' => -1111]]],
                    ['id' => '172698469', 'dwSpuId' => '-1112', 'skuList' => [['dwSkuId' => '-1112', 'dwSpuId' => '-1112']]],
                    ['id' => 172698470, 'dwSpuId' => 10903, 'skuList' => [
                        ['dwSkuId' => 65412648, 'dwSpuId' => 10903],
                        ['dwSpuId' => null],
                        [],
                    ]],
                ],
                'lastId' => 172698471,
                'hasMore' => true,
                'total' => 100,
            ],
        ]));

        $data = app(PoizonClient::class)->querySpuList(
            AuthorizationReference::forConnection('catalog-global'),
            new SpuListQuery(startId: 172637498, pageSize: 50, querySku: true),
        )->data;

        $this->assertSame([172698471, '172698469', 172698470], array_map(static fn (Spu $spu) => $spu->extraFields['id'], $data->spuList));
        $this->assertSame(['-1111', '-1112', '10903'], array_column($data->spuList, 'dwSpuId'));
        $this->assertSame([['-1111'], ['-1112'], ['65412648', null, null]], array_map(static fn (Spu $spu): array => array_column($spu->skuList, 'dwSkuId'), $data->spuList));
        $this->assertSame([['-1111'], ['-1112'], ['10903', null, null]], array_map(static fn (Spu $spu): array => array_column($spu->skuList, 'dwSpuId'), $data->spuList));
        $this->assertTrue($data->spuList[2]->skuList[1]->has('dwSpuId'));
        $this->assertFalse($data->spuList[2]->skuList[2]->has('dwSpuId'));
        $this->assertSame('172698471', $data->lastId);
        $this->assertTrue($data->hasMore);
        $this->assertSame(100, $data->total);
        foreach (['lastId', 'hasMore', 'total'] as $field) {
            $this->assertTrue($data->has($field));
        }
    }

    public static function catalogPageMethods(): array
    {
        return [
            ['querySpuList', 'spuList'],
            ['querySkuList', 'skuList'],
        ];
    }

    #[DataProvider('catalogPageMethods')]
    public function test_catalog_pages_reject_a_negative_cursor(string $method, string $itemsField): void
    {
        $this->mockAuthorization();
        Http::fake(fn () => Http::response(['code' => 200, 'data' => [$itemsField => [], 'lastId' => -1]]));

        try {
            app(PoizonClient::class)->{$method}(AuthorizationReference::forConnection('catalog-global'));
            $this->fail('A negative cursor was accepted.');
        } catch (ProtocolException $exception) {
            $this->assertSame('lastId', $exception->field);
        }
    }

    #[DataProvider('catalogPageMethods')]
    public function test_catalog_page_metadata_distinguishes_null_from_absence(string $method, string $itemsField): void
    {
        $this->mockAuthorization();
        $metadata = ['lastId' => null, 'hasMore' => null, 'total' => null];
        Http::fakeSequence()
            ->push(['code' => 200, 'data' => [$itemsField => []]])
            ->push(['code' => 200, 'data' => [$itemsField => []] + $metadata]);
        $client = app(PoizonClient::class);
        $reference = AuthorizationReference::forConnection('catalog-global');
        $absent = $client->{$method}($reference)->data;
        $explicitNull = $client->{$method}($reference)->data;

        foreach (array_keys($metadata) as $field) {
            $this->assertNull($absent->{$field});
            $this->assertNull($explicitNull->{$field});
            $this->assertFalse($absent->has($field));
            $this->assertTrue($explicitNull->has($field));
        }
    }

    public static function skuPageMethods(): array
    {
        return [
            ['querySkuList', SkuListQuery::class],
            ['querySkuDetail', SkuDetailQuery::class],
        ];
    }

    #[DataProvider('skuPageMethods')]
    public function test_sku_list_and_details_preserve_signed_ids_and_page_metadata(string $method, string $queryClass): void
    {
        $this->mockAuthorization();
        Http::fake(fn () => Http::response([
            'code' => 200,
            'data' => [
                'skuList' => [
                    ['id' => 103, 'dwSkuId' => -1111, 'dwSpuId' => -1111],
                    ['id' => '101', 'dwSkuId' => '-1112', 'dwSpuId' => '-1112'],
                    ['id' => 102, 'dwSkuId' => 65412648, 'dwSpuId' => 10903],
                    ['id' => 105, 'dwSpuId' => null],
                    ['id' => 104],
                ],
                'lastId' => 105,
                'hasMore' => false,
                'total' => 5,
            ],
        ]));

        $data = app(PoizonClient::class)->{$method}(AuthorizationReference::forConnection('catalog-global'), new $queryClass)->data;

        $this->assertSame([103, '101', 102, 105, 104], array_map(static fn (Sku $sku) => $sku->extraFields['id'], $data->skuList));
        $this->assertSame(['-1111', '-1112', '65412648', null, null], array_column($data->skuList, 'dwSkuId'));
        $this->assertSame(['-1111', '-1112', '10903', null, null], array_column($data->skuList, 'dwSpuId'));
        $this->assertTrue($data->skuList[3]->has('dwSpuId'));
        $this->assertFalse($data->skuList[4]->has('dwSpuId'));
        $this->assertSame('105', $data->lastId);
        $this->assertFalse($data->hasMore);
        $this->assertSame(5, $data->total);
        foreach (['lastId', 'hasMore', 'total'] as $field) {
            $this->assertTrue($data->has($field));
        }
    }

    public function test_sku_price_response_preserves_signed_ids_and_presence(): void
    {
        $this->mockAuthorization();
        Http::fake(fn () => Http::response(<<<'JSON'
            {"code":200,"data":{"items":[
                {"dwSkuId":-1111},
                {"dwSkuId":"-1112"},
                {"dwSkuId":65412648},
                {"dwSkuId":-9223372036854775809},
                {"dwSkuId":null},
                {}
            ]}}
            JSON));
        $prices = app(PoizonClient::class)->querySkuBidPrice(
            AuthorizationReference::forConnection('catalog-global'),
            new SkuPriceQuery(dwSkuIds: [-1111, '-1112', 65412648]),
        )->data->items;

        $this->assertSame(['-1111', '-1112', '65412648', '-9223372036854775809', null, null], array_column($prices, 'dwSkuId'));
        $this->assertTrue($prices[4]->has('dwSkuId'));
        $this->assertFalse($prices[5]->has('dwSkuId'));
    }

    public function test_sku_window_and_price_fixtures_preserve_no_price_without_claiming_delisting(): void
    {
        $this->mockAuthorization();
        Http::fakeSequence()->push(file_get_contents(__DIR__.'/fixtures/catalog/sku-list.json'))
            ->push(file_get_contents(__DIR__.'/fixtures/catalog/prices-all.json'));
        $client = app(PoizonClient::class);
        $sku = $client->querySkuList(AuthorizationReference::forConnection('catalog-global'), SkuListQuery::fromArray(['dwSkuId' => [65412648], 'modifyStartTime' => '1787181701000']))->data->skuList[0];
        $this->assertSame('PRODUCT_ON', $sku->extraFields['distStatus']);
        $this->assertFalse($sku->has('minBidPrice'));
        $prices = $client->querySkuBidPrice(AuthorizationReference::forConnection('catalog-global'), new SkuPriceQuery(dwSkuIds: [65412613, 65412626, 65412648]));
        $this->assertSame('36700', $prices->data->items[0]->minBidPrice);
        $this->assertSame('39400', $prices->data->items[1]->minBidPrice);
        $this->assertSame('65412648', $prices->data->items[2]->dwSkuId);
        $this->assertFalse($prices->data->items[2]->has('minBidPrice'));
        $this->assertNull($prices->data->items[2]->minBidPrice);
        $this->assertSame([], $prices->data->items[2]->extraFields['supplementPrice']);
        Http::assertSent(fn ($request) => ($request->data()['modifyStartTime'] ?? null) === 1787181701000);
        Http::assertSentCount(2);
    }

    public function test_price_batch_accepts_200_ids_through_both_creation_paths(): void
    {
        $this->mockAuthorization();
        Http::fake(fn () => Http::response(['code' => 200, 'data' => ['items' => []]]));
        $ids = range(-200, -1);
        foreach ([new SkuPriceQuery(dwSkuIds: $ids), SkuPriceQuery::fromArray(['dwSkuIds' => $ids])] as $query) {
            app(PoizonClient::class)->querySkuBidPrice(AuthorizationReference::forConnection('catalog-global'), $query);
        }
        Http::assertSentCount(2);
        foreach (Http::recorded() as [$request]) {
            $this->assertSame($ids, $request->data()['dwSkuIds']);
        }
    }

    public static function priceQueryCreationPaths(): array
    {
        return [['constructor'], ['fromArray']];
    }

    #[DataProvider('priceQueryCreationPaths')]
    public function test_price_batch_rejects_201_ids(string $path): void
    {
        $this->expectException(InvalidRequestException::class);
        $path === 'constructor'
            ? new SkuPriceQuery(dwSkuIds: range(1, 201))
            : SkuPriceQuery::fromArray(['dwSkuIds' => range(1, 201)]);
    }

    public static function priceForms(): array
    {
        return [
            'positive' => [['minBidPrice' => '36600'], '36600', true],
            'precision' => [['minBidPrice' => '9007199254740993.00100'], '9007199254740993.00100', true],
            'zero' => [['minBidPrice' => '0'], '0', true],
            'negative' => [['minBidPrice' => '-100'], '-100', true],
            'integer' => [['minBidPrice' => 36600], '36600', true],
            'integer zero' => [['minBidPrice' => 0], '0', true],
            'integer negative' => [['minBidPrice' => -100], '-100', true],
            'null' => [['minBidPrice' => null], null, true],
            'absent' => [[], null, false],
        ];
    }

    #[DataProvider('priceForms')]
    public function test_price_dtos_preserve_exact_value_and_presence(array $fields, ?string $expected, bool $present): void
    {
        foreach ([Sku::class, SkuPrice::class] as $class) {
            $dto = $class::fromArray(['dwSkuId' => '65412648', 'distStatus' => 'PRODUCT_OFF'] + $fields);
            $this->assertSame($expected, $dto->minBidPrice);
            $this->assertSame($present, $dto->has('minBidPrice'));
            $this->assertSame($present, in_array('minBidPrice', $dto->fields(), true));
            $this->assertSame('PRODUCT_OFF', $dto->extraFields['distStatus']);
        }
    }

    #[DataProvider('querySkuValues')]
    public function test_has_price_serialization_preserves_booleans_and_omits_constructor_null(?bool $value): void
    {
        $parameters = ['dwSkuIds' => [65412648]];
        if ($value !== null) {
            $parameters['hasPrice'] = $value;
        }
        foreach ([new SkuPriceQuery(dwSkuIds: [65412648], hasPrice: $value), SkuPriceQuery::fromArray($parameters)] as $query) {
            $this->assertSame($parameters, $query->parameters());
            $this->mockAuthorization();
            Http::fake(fn () => Http::response(['code' => 200, 'data' => ['items' => []]]));
            app(PoizonClient::class)->querySkuBidPrice(AuthorizationReference::forConnection('catalog-global'), $query);
            Http::assertSent(function ($request) use ($value) {
                $body = $request->data();
                $sign = $body['sign'];
                unset($body['sign']);

                return ($value === null ? ! array_key_exists('hasPrice', $body) : $body['hasPrice'] === $value)
                    && $sign === (new PoizonOpenPlatformSigner)->sign($body, 'test-secret');
            });
        }
    }

    public function test_dist_status_is_rejected_by_catalog_and_price_queries(): void
    {
        foreach ([SpuListQuery::class, SkuListQuery::class, SkuPriceQuery::class] as $class) {
            try {
                $class::fromArray(['distStatus' => 'PRODUCT_OFF'] + ($class === SkuPriceQuery::class ? ['dwSkuIds' => [65412648]] : []));
                $this->fail('Deprecated status filter was accepted.');
            } catch (InvalidRequestException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public static function priceFilters(): array
    {
        return [[true, 'prices-present', [65412613, 65412626]], [false, 'prices-missing', [65412648]]];
    }

    #[DataProvider('priceFilters')]
    public function test_price_filter_fixtures_keep_primary_offer_presence_separate_from_catalog_status(bool $hasPrice, string $fixture, array $ids): void
    {
        $this->mockAuthorization();
        Http::fake(fn () => Http::response(file_get_contents(__DIR__.'/fixtures/catalog/'.$fixture.'.json')));
        $response = app(PoizonClient::class)->querySkuBidPrice(AuthorizationReference::forConnection('catalog-global'), new SkuPriceQuery(dwSkuIds: [65412613, 65412626, 65412648], hasPrice: $hasPrice));
        $this->assertSame(array_map('strval', $ids), array_column($response->data->items, 'dwSkuId'));
        foreach ($response->data->items as $item) {
            $this->assertSame($hasPrice, $item->has('minBidPrice'));
        }
        Http::assertSent(fn ($request) => $request->data()['hasPrice'] === $hasPrice);
    }

    public function test_numeric_dist_spu_ids_are_normalized_without_narrowing_existing_strings(): void
    {
        foreach ([0 => '0', 12345 => '12345', PHP_INT_MAX => (string) PHP_INT_MAX] as $input => $expected) {
            $this->assertSame($expected, Spu::fromArray(['distSpuId' => $input])->distSpuId);
        }
        foreach (['', 'opaque-dist-id', '9223372036854775808'] as $value) {
            $this->assertSame($value, Spu::fromArray(['distSpuId' => $value])->distSpuId);
        }
        foreach ([-1, 12345.0, true, false, []] as $value) {
            try {
                Spu::fromArray(['distSpuId' => $value]);
                $this->fail('Invalid numeric dist ID accepted.');
            } catch (ProtocolException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_raw_json_big_ids_and_null_presence_survive_the_http_decoder(): void
    {
        $this->mockAuthorization();
        Http::fake(fn () => Http::response('{"code":200,"data":{"spuList":[{"dwSpuId":9007199254740993,"distSpuId":9223372036854775808,"image":null,"future":{"enabled":false}}]}}'));
        $spu = app(PoizonClient::class)->querySpuList(AuthorizationReference::forConnection('catalog-global'))->data->spuList[0];
        $this->assertSame('9007199254740993', $spu->dwSpuId);
        $this->assertSame('9223372036854775808', $spu->distSpuId);
        $this->assertTrue($spu->has('image'));
        $this->assertNull($spu->image);
        $this->assertFalse($spu->has('dwSpuTitle'));
        $this->assertSame(['enabled' => false], $spu->extraFields['future']);
    }

    private function mockAuthorization(): void
    {
        $credentials = Mockery::mock(AuthorizationManager::class);
        $credentials->shouldReceive('resolve')->andReturn(new CredentialSnapshot(17, 'private-access'));
        $this->app->instance(AuthorizationManager::class, $credentials);
    }
}
