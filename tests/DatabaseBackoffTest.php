<?php

namespace Muscobytes\Poizon\Tests;

use Illuminate\Cache\DatabaseLock;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Muscobytes\Poizon\Exceptions\UnexpectedIntegrationException;
use Muscobytes\Poizon\Internal\Backoff;
use PHPUnit\Framework\Attributes\DataProvider;

class DatabaseBackoffTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        config(['cache.default' => 'database']);
        Schema::create('cache', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->text('value');
            $table->integer('expiration');
        });
        Schema::create('cache_locks', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->string('owner');
            $table->integer('expiration');
        });
    }

    private function key(): string
    {
        return 'poizon-open-backoff:'.hash('sha256', config('poizon.open_platform.app_key'));
    }

    public function test_database_preserves_maximum_and_ttl_in_both_orders(): void
    {
        foreach ([[120, 30], [30, 120]] as [$first, $second]) {
            Cache::flush();
            $backoff = new Backoff;
            $this->assertSame($first, $backoff->remember((string) $first));
            $this->assertSame(120, $backoff->remember((string) $second));
            $this->assertSame(now()->timestamp + 120, Cache::get($this->key()));
            $this->assertSame(now()->timestamp + 120, DB::table('cache')->sole()->expiration);
            $this->assertSame(0, DB::table('cache_locks')->count());
        }
    }

    public function test_lease_expiring_during_update_rolls_back_deadline_and_ttl(): void
    {
        $cache = Cache::store();
        $repository = Mockery::mock(Repository::class);
        $repository->shouldReceive('getStore')->andReturn($cache->getStore());
        $repository->shouldReceive('lock')->andReturnUsing(fn ($name, $lease) => $cache->lock($name, $lease));
        $repository->shouldReceive('get')->andReturn(null);
        $repository->shouldReceive('put')->once()->andReturnUsing(function ($key, $until, $remaining) use ($cache) {
            $result = $cache->put($key, $until, $remaining);
            $this->travel(6)->seconds();

            return $result;
        });
        Cache::shouldReceive('store')->andReturn($repository);
        try {
            (new Backoff)->remember('30');
            $this->fail();
        } catch (UnexpectedIntegrationException $e) {
            $this->assertNull($e->getPrevious());
        }
        $this->assertSame(0, DB::table('cache')->count());
        $this->assertSame(0, DB::table('cache_locks')->count());
    }

    public static function failures(): array
    {
        return [['put'], ['read'], ['timeout'], ['expired'], ['replaced'], ['release'], ['release-false']];
    }

    #[DataProvider('failures')]
    public function test_storage_and_lease_failures_are_safe(string $failure): void
    {
        $cache = Cache::store();
        $store = $cache->getStore();
        $key = $store->getPrefix().$this->key().':mutex';
        DB::table('cache_locks')->insert(['key' => $key, 'owner' => 'old-owner', 'expiration' => now()->timestamp + 5]);
        $lock = Mockery::mock(DatabaseLock::class);
        $lock->shouldReceive('owner')->andReturn('old-owner');
        $lock->shouldReceive('block')->once()->andReturnUsing(function ($seconds) use ($failure, $key, $cache) {
            if ($failure === 'timeout') {
                throw new LockTimeoutException('secret-lock-timeout');
            }
            if ($failure === 'expired') {
                DB::table('cache_locks')->where('key', $key)->update(['expiration' => now()->timestamp]);
            }
            if ($failure === 'replaced') {
                DB::table('cache_locks')->where('key', $key)->update(['owner' => 'new-owner']);
                $cache->put($this->key(), now()->timestamp + 120, 120);
            }

            return true;
        });
        $lock->shouldReceive('release')->andReturnUsing(function () use ($failure) {
            if ($failure === 'release') {
                throw new \RuntimeException('secret-release-error');
            }

            return $failure !== 'release-false';
        });
        $repository = Mockery::mock(Repository::class);
        $repository->shouldReceive('getStore')->andReturn($store);
        $repository->shouldReceive('lock')->with($this->key().':mutex', 5)->andReturn($lock);
        if ($failure === 'put') {
            $repository->shouldReceive('get')->andReturn(null);
            $repository->shouldReceive('put')->andReturn(false);
        } elseif ($failure === 'read') {
            $repository->shouldReceive('get')->andThrow(new \RuntimeException('secret-read-error'));
        } elseif (in_array($failure, ['release', 'release-false'], true)) {
            $repository->shouldReceive('get')->andReturn(null);
            $repository->shouldReceive('put')->andReturn(true);
        }
        Cache::shouldReceive('store')->andReturn($repository);
        try {
            (new Backoff)->remember('30');
            $this->fail();
        } catch (UnexpectedIntegrationException $e) {
            $this->assertNull($e->getPrevious());
            $this->assertStringNotContainsString('secret-', (string) $e);
        }
        if ($failure === 'replaced') {
            $this->assertSame(now()->timestamp + 120, $cache->get($this->key()));
            $this->assertSame(now()->timestamp + 120, DB::table('cache')->sole()->expiration);
        } else {
            $this->assertSame(0, DB::table('cache')->count());
        }
    }
}
