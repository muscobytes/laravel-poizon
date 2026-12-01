<?php

namespace Muscobytes\Poizon\Tests;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Mockery;
use Muscobytes\Poizon\Data\AuthorizationReference;
use Muscobytes\Poizon\Data\CredentialSnapshot;
use Muscobytes\Poizon\Data\ErrorContext;
use Muscobytes\Poizon\Data\Requests\SkuPriceQuery;
use Muscobytes\Poizon\Enums\AuthorizationReason;
use Muscobytes\Poizon\Enums\RequestState;
use Muscobytes\Poizon\Exceptions\ApiException;
use Muscobytes\Poizon\Exceptions\AuthorizationException;
use Muscobytes\Poizon\Exceptions\HttpException;
use Muscobytes\Poizon\Exceptions\PoizonException;
use Muscobytes\Poizon\Exceptions\ProtocolException;
use Muscobytes\Poizon\Exceptions\RateLimitException;
use Muscobytes\Poizon\Exceptions\UnexpectedIntegrationException;
use Muscobytes\Poizon\Internal\Backoff;
use Muscobytes\Poizon\Internal\ResponseDecoder;
use Muscobytes\Poizon\PoizonClient;
use Muscobytes\Poizon\Services\AuthorizationManager;
use Muscobytes\Poizon\Services\PoizonJsonTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;

class RateLimitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(new \DateTimeImmutable('2026-12-01 10:00:00 UTC'));
        Sleep::fake();
    }

    private function key(): string
    {
        return 'poizon-open-backoff:'.hash('sha256', config('poizon.open_platform.app_key'));
    }

    public static function headers(): array
    {
        return [['120', 120], ['0', 0], ['Tue, 01 Dec 2026 10:02:00 GMT', 120], ['Mon, 30 Nov 2026 10:00:00 GMT', 0],
            [null, 60], ['', 60], ['garbage', 60], ['1e3', 60], ['-1', 60], [str_repeat('1', 65), 60],
            ['99999999999999999999', 60], ['2147483647', 60], ['Tue, 31 Feb 2026 10:02:00 GMT', 60],
            ['Wed, 01 Dec 2026 10:02:00 GMT', 60], ['Tue, 01 Dec 9999 10:02:00 GMT', 60]];
    }

    #[DataProvider('headers')]
    public function test_retry_after_and_maximum(?string $header, int $delay): void
    {
        $backoff = new Backoff;
        $this->assertSame($delay, $backoff->remember($header));
        $this->assertSame(max(120, $delay), $backoff->remember('120'));
        $this->assertSame(max(120, $delay), $backoff->remember('30'));
        $this->assertSame(max(120, $delay), $backoff->remember('0'));
        $this->assertSame(now()->timestamp + max(120, $delay), Cache::get($this->key()));
        $this->travel(119)->seconds();
        $this->expectException(RateLimitException::class);
        $backoff->check();
    }

    #[DataProvider('headers')]
    public function test_header_policy_is_shared_by_http_and_business_rate_limits(?string $header, int $delay): void
    {
        $headers = $header === null ? [] : ['Retry-After' => $header];
        Http::fakeSequence()->push(['code' => 400010007], 200, $headers)->push(['code' => 400010007], 429, $headers);
        foreach ([200, 429] as $status) {
            Cache::flush();
            $response = Http::post('https://open.poizon.com/fake');
            try {
                app(ResponseDecoder::class)->envelope($response, new ErrorContext('SkuPrices', attempts: 2));
                $this->fail();
            } catch (RateLimitException $e) {
                $this->assertSame($delay, $e->context->retryAfter);
                $this->assertSame($status, $e->context->httpStatus);
                $this->assertSame(400010007, $e->context->upstreamCode);
                $this->assertSame(2, $e->context->attempts);
            }
        }
    }

    public function test_unsupported_store_cannot_silently_drop_backoff(): void
    {
        config(['cache.default' => 'null', 'cache.stores.null' => ['driver' => 'null']]);
        $this->expectException(UnexpectedIntegrationException::class);
        (new Backoff)->remember('60');
    }

    public static function responses(): array
    {
        return [[200, ['code' => 400010007], RateLimitException::class],
            [200, ['code' => 400010007, 'msg' => 'anything', 'data' => 'ignored'], RateLimitException::class],
            [200, ['code' => '400010007'], ProtocolException::class],
            [200, ['code' => 400010008, 'msg' => '调用频次超限请稍后重试'], ApiException::class],
            [200, ['code' => 400, 'msg' => 'business'], ApiException::class],
            [429, ['code' => 400010007], RateLimitException::class], [429, 'not json', RateLimitException::class],
            [401, ['code' => 400010007], AuthorizationException::class],
            [403, ['code' => 400010007], HttpException::class], [500, ['code' => 400010007], HttpException::class]];
    }

    #[DataProvider('responses')]
    public function test_price_request_classification_and_context(int $status, mixed $body, string $exceptionClass): void
    {
        config(['poizon.http.retry.enabled' => true]);
        $manager = Mockery::mock(AuthorizationManager::class);
        $manager->shouldReceive('resolve')->andReturn(new CredentialSnapshot(7, 'secret-access'));
        $manager->shouldReceive('rejectAccessTokenForAuthorization')->andThrow(new AuthorizationException(AuthorizationReason::Rejected));
        $this->app->instance(AuthorizationManager::class, $manager);
        $logger = new class extends AbstractLogger
        {
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [$message, $context];
            }
        };
        $this->app->instance('poizon.logger', $logger);
        Http::fake(fn () => Http::response($body, $status));
        try {
            app(PoizonClient::class)->querySkuBidPrice(AuthorizationReference::forConnection('global'), new SkuPriceQuery(range(1, 200)));
            $this->fail();
        } catch (PoizonException $e) {
            $this->assertInstanceOf($exceptionClass, $e);
            $this->assertSame(1, $e->context->attempts);
            $this->assertSame(RequestState::ResponseReceived, $e->context->requestState);
            $this->assertSame($status, $e->context->httpStatus);
            $this->assertSame('global', $e->context->connection);
            $this->assertSame(7, $e->context->authorizationId);
            if ($e instanceof RateLimitException) {
                $this->assertSame(60, $e->context->retryAfter);
                $safe = json_encode($e->context->toArray()).(string) $e.json_encode($logger->records);
                foreach (['secret-access', 'test-key', 'test-secret', 'anything', '调用频次', 'ignored'] as $secret) {
                    $this->assertStringNotContainsString($secret, $safe);
                }
            }
        }
        $this->assertCount(1, $logger->records);
        Http::assertSentCount(1);
        Sleep::assertSleptTimes(0);
    }

    public function test_cross_channel_instances_and_independent_app_keys_until_expiry(): void
    {
        $manager = Mockery::mock(AuthorizationManager::class);
        $manager->shouldReceive('resolve')->andReturn(new CredentialSnapshot(7, 'secret-access'));
        $this->app->instance(AuthorizationManager::class, $manager);
        Http::fake(fn () => Http::response(['code' => 200, 'data' => ['skuList' => []]]));
        foreach ([['global', 'fast'], ['fast', 'global']] as [$first, $second]) {
            Cache::flush();
            (new Backoff)->remember('120');
            foreach ([$first, $second] as $channel) {
                try {
                    app(PoizonClient::class)->querySkuList(AuthorizationReference::forConnection($channel));
                    $this->fail();
                } catch (RateLimitException $e) {
                    $this->assertSame(0, $e->context->attempts);
                    $this->assertSame(RequestState::NotSent, $e->context->requestState);
                }
            }
        }
        Http::assertNothingSent();
        config(['poizon.open_platform.app_key' => 'independent-key']);
        app(PoizonClient::class)->querySkuList(AuthorizationReference::forConnection('fast'));
        config(['poizon.open_platform.app_key' => 'test-key']);
        $this->travel(120)->seconds();
        app(PoizonClient::class)->querySkuList(AuthorizationReference::forConnection('global'));
        $this->travel(1)->seconds();
        app(PoizonClient::class)->querySkuList(AuthorizationReference::forConnection('fast'));
        Http::assertSentCount(3);
    }

    public static function storedValues(): array
    {
        return [[1796119260, RateLimitException::class], ['1796119260', RateLimitException::class],
            [1796119260.0, UnexpectedIntegrationException::class], ['1e10', UnexpectedIntegrationException::class],
            ['garbage', UnexpectedIntegrationException::class], ['999999999999999', UnexpectedIntegrationException::class]];
    }

    #[DataProvider('storedValues')]
    public function test_cache_values_are_strict(mixed $value, string $exception): void
    {
        Cache::put($this->key(), $value, 60);
        $this->expectException($exception);
        (new Backoff)->check();
    }

    public function test_gate_created_during_credentials_blocks_before_first_send(): void
    {
        $manager = Mockery::mock(AuthorizationManager::class);
        $manager->shouldReceive('resolve')->once()->andReturnUsing(function () {
            (new Backoff)->remember('60');

            return new CredentialSnapshot(7, 'secret-access');
        });
        $this->app->instance(AuthorizationManager::class, $manager);
        try {
            app(PoizonClient::class)->querySkuList(AuthorizationReference::forConnection('global'));
            $this->fail();
        } catch (RateLimitException $e) {
            $this->assertSame(0, $e->context->attempts);
            $this->assertSame(RequestState::NotSent, $e->context->requestState);
        }
        Http::assertNothingSent();
    }

    public function test_gate_between_network_attempts_preserves_prior_send(): void
    {
        config(['poizon.http.retry.enabled' => true]);
        Http::fake(function () {
            (new Backoff)->remember('60');

            return Http::failedConnection('secret-network-error');
        });
        try {
            app(PoizonJsonTransport::class)->post('https://open.poizon.com/read', fn () => [], true);
            $this->fail();
        } catch (RateLimitException $e) {
            $this->assertSame(1, $e->context->attempts);
            $this->assertSame(RequestState::PossiblySent, $e->context->requestState);
            $this->assertStringNotContainsString('secret-', (string) $e);
        }
        Http::assertSentCount(1);
    }

    public function test_cache_failures_are_safe_and_preserve_response_context(): void
    {
        Cache::shouldReceive('store')->andThrow(new \RuntimeException('secret-cache-error'));
        try {
            app(ResponseDecoder::class)->envelope(new Response(Http::response(['code' => 400010007])->wait()), new ErrorContext('SkuPrices', connection: 'global', authorizationId: 7, operationId: 'safe-id', attempts: 2));
            $this->fail();
        } catch (UnexpectedIntegrationException $e) {
            $this->assertSame(400010007, $e->context->upstreamCode);
            $this->assertSame(200, $e->context->httpStatus);
            $this->assertSame(2, $e->context->attempts);
            $this->assertSame('safe-id', $e->context->operationId);
            $this->assertStringNotContainsString('secret-cache-error', (string) $e);
        }
    }
}
