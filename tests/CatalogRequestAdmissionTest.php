<?php

namespace Muscobytes\Poizon\Tests;

use GuzzleHttp\Promise\Utils;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Mockery;
use Muscobytes\Poizon\Contracts\CatalogRequestAdmission;
use Muscobytes\Poizon\Data\AuthorizationReference;
use Muscobytes\Poizon\Data\CatalogRequestAttempt;
use Muscobytes\Poizon\Data\CredentialSnapshot;
use Muscobytes\Poizon\Data\Requests\SkuDetailQuery;
use Muscobytes\Poizon\Data\Requests\SkuPriceQuery;
use Muscobytes\Poizon\Enums\Operation;
use Muscobytes\Poizon\Enums\RequestState;
use Muscobytes\Poizon\Exceptions\ConfigurationException;
use Muscobytes\Poizon\Exceptions\RateLimitException;
use Muscobytes\Poizon\Exceptions\RequestAdmissionException;
use Muscobytes\Poizon\Exceptions\UnexpectedIntegrationException;
use Muscobytes\Poizon\PoizonClient;
use Muscobytes\Poizon\Services\AuthorizationManager;
use Muscobytes\Poizon\Services\OAuthClient;
use Psr\Log\AbstractLogger;

class CatalogRequestAdmissionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(new \DateTimeImmutable('2026-12-01 10:00:00 UTC'));
        Sleep::fake();
        $manager = Mockery::mock(AuthorizationManager::class);
        $manager->shouldReceive('resolve')->andReturn(new CredentialSnapshot(7, 'private-access-token'));
        $this->app->instance(AuthorizationManager::class, $manager);
    }

    public function test_catalog_fakes_use_public_context_and_laravel_events(): void
    {
        $sending = $received = 0;
        Http::getDispatcher()->listen(RequestSending::class, function () use (&$sending): void {
            $sending++;
        });
        Http::getDispatcher()->listen(ResponseReceived::class, function () use (&$received): void {
            $received++;
        });
        $attempts = [];
        $this->registerAdmission(function (CatalogRequestAttempt $attempt) use (&$attempts): bool {
            $attempts[] = $attempt;

            return $attempt->checkBackoff();
        });
        Http::fake([
            '*'.Operation::SpuList->value => Http::response(['code' => 200, 'data' => ['spuList' => []]]),
            '*'.Operation::SkuList->value => Http::response(['code' => 200, 'data' => ['skuList' => []]]),
            '*'.Operation::SkuPrices->value => Http::response(['code' => 200, 'data' => ['items' => []]]),
            '*'.Operation::SkuDetail->value => Http::response(['code' => 200, 'data' => ['skuList' => []]]),
            '*'.Operation::OAuthExchange->value => Http::response(['code' => 200, 'data' => [
                'open_id' => 'fake-open-id', 'access_token' => 'fake-access-token', 'refresh_token' => 'fake-refresh-token',
                'scope' => 'all', 'access_token_expires_in' => 60, 'refresh_token_expires_in' => 120,
            ]]),
        ]);

        $client = app(PoizonClient::class);
        $reference = AuthorizationReference::forConnection('global');
        $client->querySpuList($reference);
        $client->querySkuList($reference);
        $client->querySkuBidPrice(AuthorizationReference::forAuthorization(7), new SkuPriceQuery([123]));
        $client->querySkuDetail($reference, new SkuDetailQuery(dwSpuId: 123));
        app(OAuthClient::class)->exchange('fake-oauth-code');

        $this->assertSame([Operation::SpuList, Operation::SkuList, Operation::SkuPrices], array_column($attempts, 'operation'));
        $this->assertSame(['global', 'global', null], array_column($attempts, 'connection'));
        foreach ($attempts as $attempt) {
            $this->assertSame(7, $attempt->authorizationId);
            $this->assertSame(1, $attempt->attempt);
        }
        Http::assertSentCount(5);
        $this->assertSame(5, $sending);
        $this->assertSame(5, $received);
    }

    public function test_disabled_admission_keeps_catalog_fakes_working(): void
    {
        Http::fake(['*'.Operation::SkuList->value => Http::response(['code' => 200, 'data' => ['skuList' => []]])]);
        app(PoizonClient::class)->querySkuList(AuthorizationReference::forConnection('global'));

        Http::assertSentCount(1);
    }

    public function test_first_rejection_is_not_recorded_or_retried(): void
    {
        config(['poizon.http.retry.enabled' => true]);
        $attempts = [];
        $this->registerAdmission(function (CatalogRequestAttempt $attempt) use (&$attempts): bool {
            $attempts[] = $attempt->attempt;

            return false;
        });
        Http::fake(['*'.Operation::SkuList->value => Http::response(['code' => 200, 'data' => ['skuList' => []]])]);
        try {
            app(PoizonClient::class)->querySkuList(AuthorizationReference::forConnection('global'));
            $this->fail('The limiter rejected the request.');
        } catch (RequestAdmissionException $exception) {
            $this->assertSame(RequestState::NotSent, $exception->context->requestState);
            $this->assertSame(0, $exception->context->attempts);
        }

        $this->assertSame([1], $attempts);
        Http::assertNothingSent();
        Sleep::assertSleptTimes(0);
    }

    public function test_array_fakes_run_admission_before_the_response_is_recorded(): void
    {
        $this->registerAdmission(fn () => false);
        Http::fake(fn () => ['code' => 200, 'data' => ['skuList' => []]]);

        try {
            app(PoizonClient::class)->querySkuList(AuthorizationReference::forConnection('global'));
            $this->fail('The limiter rejected the array-based fake.');
        } catch (RequestAdmissionException $exception) {
            $this->assertSame(0, $exception->context->attempts);
        }

        Http::assertNothingSent();
    }

    public function test_admission_controls_fake_sink_writes_and_transfer_stats(): void
    {
        $sink = fopen('php://temp', 'w+b');
        $allow = false;
        $stats = 0;
        $this->registerAdmission(function () use (&$allow): bool {
            return $allow;
        });
        $body = ['code' => 200, 'data' => ['skuList' => []]];
        Http::globalOptions(['sink' => $sink, 'on_stats' => function () use (&$stats): void {
            $stats++;
        }]);
        Http::fake(['*'.Operation::SkuList->value => Http::response($body)]);
        $client = app(PoizonClient::class);
        $reference = AuthorizationReference::forConnection('global');

        try {
            try {
                $client->querySkuList($reference);
                $this->fail('The limiter rejected the fake response.');
            } catch (RequestAdmissionException) {
                Utils::queue()->run();
                $this->assertSame('', stream_get_contents($sink));
                $this->assertSame(0, $stats);
                Http::assertNothingSent();
            }

            $allow = true;
            $client->querySkuList($reference);
            $this->assertSame($body, json_decode(stream_get_contents($sink), true, flags: JSON_THROW_ON_ERROR));
            $this->assertSame(1, $stats);
            Http::assertSentCount(1);
        } finally {
            fclose($sink);
        }
    }

    public function test_rejection_after_a_network_failure_preserves_the_previous_attempt_count(): void
    {
        config(['poizon.http.retry.enabled' => true]);
        $attempts = [];
        $this->registerAdmission(function (CatalogRequestAttempt $attempt) use (&$attempts): bool {
            $attempts[] = $attempt->attempt;

            return false;
        });
        $fakeCalls = 0;
        Http::fake(function () use (&$fakeCalls) {
            return ++$fakeCalls === 1 ? Http::failedConnection('private-network-error') : Http::response(['code' => 200, 'data' => ['skuList' => []]]);
        });
        try {
            app(PoizonClient::class)->querySkuList(AuthorizationReference::forConnection('global'));
            $this->fail('The limiter rejected the retry.');
        } catch (RequestAdmissionException $exception) {
            $this->assertSame(RequestState::PossiblySent, $exception->context->requestState);
            $this->assertSame(1, $exception->context->attempts);
        }

        $this->assertSame([2], $attempts);
        $this->assertSame(2, $fakeCalls);
        Http::assertSentCount(1);
        $this->assertNull(Http::recorded()->first()[1]);
        Sleep::assertSleptTimes(1);
    }

    public function test_cross_channel_backoff_blocks_before_the_limiter_confirms(): void
    {
        $confirmed = [];
        $this->registerAdmission(function (CatalogRequestAttempt $attempt) use (&$confirmed): bool {
            if ($attempt->connection === 'global') {
                try {
                    app(PoizonClient::class)->querySkuList(AuthorizationReference::forConnection('fast'));
                    $this->fail('The Fast channel should activate shared backoff.');
                } catch (RateLimitException) {
                    // A concurrent channel can receive 429 while Global waits for a slot.
                }
            }
            if (! $attempt->checkBackoff()) {
                return false;
            }
            $confirmed[] = $attempt->connection;

            return true;
        });
        Http::fakeSequence('*'.Operation::SkuList->value)
            ->push(['code' => 200, 'data' => ['skuList' => []]])
            ->push(['code' => 400010007], 429, ['Retry-After' => '60']);
        try {
            app(PoizonClient::class)->querySkuList(AuthorizationReference::forConnection('global'));
            $this->fail('Shared backoff blocked Global.');
        } catch (RateLimitException $exception) {
            $this->assertSame('global', $exception->context->connection);
            $this->assertSame(60, $exception->context->retryAfter);
            $this->assertSame(RequestState::NotSent, $exception->context->requestState);
            $this->assertSame(0, $exception->context->attempts);
        }

        $this->assertSame(['fast'], $confirmed);
        Http::assertSentCount(1);
        Sleep::assertSleptTimes(0);
    }

    public function test_consumer_failure_is_sanitized_and_unmatched_fakes_remain_blocked(): void
    {
        $logger = new class extends AbstractLogger
        {
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [$message, $context];
            }
        };
        $this->app->instance('poizon.logger', $logger);
        $calls = 0;
        $this->registerAdmission(function () use (&$calls): bool {
            $calls++;

            throw new \RuntimeException('private-limiter-exception');
        });
        Http::fake(['*'.Operation::SkuList->value => Http::response(['code' => 200, 'data' => ['skuList' => []]])]);
        $client = app(PoizonClient::class);
        $reference = AuthorizationReference::forConnection('global');
        foreach (['querySkuList', 'querySpuList'] as $method) {
            try {
                $client->{$method}($reference);
                $this->fail('The request must be blocked.');
            } catch (UnexpectedIntegrationException $exception) {
                for ($failure = $exception; $failure !== null; $failure = $failure->getPrevious()) {
                    $this->assertStringNotContainsString('private-limiter-exception', (string) $failure);
                    $this->assertStringNotContainsString('private-access-token', (string) $failure);
                }
            }
        }

        $this->assertSame(1, $calls);
        $this->assertSame('admission', $logger->records[0][1]['stage']);
        $this->assertSame(0, $logger->records[0][1]['attempts']);
        $diagnostics = json_encode($logger->records, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('private-limiter-exception', $diagnostics);
        $this->assertStringNotContainsString('private-access-token', $diagnostics);
        Http::assertNothingSent();
    }

    public function test_request_level_handler_cannot_bypass_admission_or_stray_request_checks(): void
    {
        $calls = 0;
        Http::globalOptions(['handler' => function () use (&$calls): never {
            $calls++;

            throw new \RuntimeException('The custom handler would bypass the guarded transport.');
        }]);
        $this->registerAdmission(fn () => true);

        try {
            app(PoizonClient::class)->querySkuList(AuthorizationReference::forConnection('global'));
            $this->fail('The custom handler must be blocked before it can dispatch the request.');
        } catch (ConfigurationException $exception) {
            $this->assertSame(RequestState::NotSent, $exception->context->requestState);
            $this->assertSame(0, $exception->context->attempts);
        }

        $this->assertSame(0, $calls);
    }

    public function test_broken_admission_binding_only_affects_catalog_operations(): void
    {
        $this->app->bind(CatalogRequestAdmission::class, fn () => throw new \RuntimeException('private-binding-exception'));
        Http::fake(['*'.Operation::SkuDetail->value => Http::response(['code' => 200, 'data' => ['skuList' => []]])]);
        $client = app(PoizonClient::class);
        $reference = AuthorizationReference::forConnection('global');
        $client->querySkuDetail($reference, new SkuDetailQuery(dwSpuId: 123));

        try {
            $client->querySkuList($reference);
            $this->fail('The unavailable limiter must block the catalog request.');
        } catch (UnexpectedIntegrationException $exception) {
            $this->assertSame(RequestState::NotSent, $exception->context->requestState);
            $this->assertSame(0, $exception->context->attempts);
            $this->assertStringNotContainsString('private-binding-exception', (string) $exception);
        }

        Http::assertSentCount(1);
    }

    public function test_admission_exception_redacts_query_arguments_when_php_includes_them_in_traces(): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');
        $this->registerAdmission(fn () => false);
        Http::fake(['*'.Operation::SkuPrices->value => Http::response(['code' => 200, 'data' => ['items' => []]])]);

        try {
            app(PoizonClient::class)->querySkuBidPrice(AuthorizationReference::forConnection('global'), new SkuPriceQuery([123]));
            $this->fail('The limiter rejected the catalog query.');
        } catch (RequestAdmissionException $exception) {
            for ($failure = $exception; $failure !== null; $failure = $failure->getPrevious()) {
                $frames = array_column($failure->getTrace(), null, 'function');
                $this->assertInstanceOf(\SensitiveParameterValue::class, $frames['querySkuBidPrice']['args'][1]);
            }
        } finally {
            if ($previous !== false) {
                ini_set('zend.exception_ignore_args', $previous);
            }
        }
    }

    private function registerAdmission(\Closure $callback): void
    {
        $this->app->instance(CatalogRequestAdmission::class, new class($callback) implements CatalogRequestAdmission
        {
            public function __construct(private \Closure $callback) {}

            public function admit(CatalogRequestAttempt $attempt): bool
            {
                return ($this->callback)($attempt);
            }
        });
    }
}
