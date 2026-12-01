<?php

// Isolated Redis only: REDIS_HOST=127.0.0.1 php tests/redis-backoff.php.
require dirname(__DIR__).'/vendor/autoload.php';

use Illuminate\Cache\CacheManager;
use Illuminate\Cache\RedisStore;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Redis\Factory;
use Illuminate\Redis\Connections\PredisConnection;
use Illuminate\Redis\RedisManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Muscobytes\Poizon\Exceptions\RateLimitException;
use Muscobytes\Poizon\Exceptions\UnexpectedIntegrationException;
use Muscobytes\Poizon\Internal\Backoff;
use Symfony\Component\Process\Process;

$prefix = 'task04:'.PHP_MAJOR_VERSION.PHP_MINOR_VERSION.':';
$app = new Container;
Container::setInstance($app);
Facade::setFacadeApplication($app);
$app->instance('config', new Repository([
    'cache' => ['default' => 'redis', 'prefix' => $prefix, 'stores' => ['redis' => ['driver' => 'redis', 'connection' => 'default']]],
    'poizon' => ['open_platform' => ['app_key' => 'isolated-backoff-test']],
]));
$app->instance('redis', new RedisManager($app, 'phpredis', [
    'options' => ['prefix' => 'task04-client:'],
    'default' => ['host' => getenv('REDIS_HOST') ?: '127.0.0.1', 'port' => 6379, 'database' => 0],
]));
$app->singleton('cache', fn () => new CacheManager($app));
$key = 'poizon-open-backoff:'.hash('sha256', 'isolated-backoff-test');
$redis = $app['redis']->connection();
$physicalKey = $prefix.$key;
$backoff = new Backoff;

function ensure(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

function child(array $arguments): Process
{
    $process = new Process([PHP_BINARY, __FILE__, ...$arguments]);
    $process->setTimeout(20);
    $process->start();

    return $process;
}

$mode = $argv[1] ?? 'parent';
if ($mode === 'write') {
    // Candidate is computed before a deliberately delayed eval (a late writer).
    $delay = (int) ($argv[3] ?? 0);
    if ($delay > 0) {
        $store = Cache::store()->getStore();
        $connection = $store->connection();
        $proxy = new class($connection, $delay) extends PredisConnection
        {
            public function __construct(private $real, private int $delay) {}

            public function eval($script, $numberOfKeys, ...$arguments)
            {
                usleep($this->delay * 1000);

                return $this->real->eval($script, $numberOfKeys, ...$arguments);
            }
        };
        $manager = new class($proxy) implements Factory
        {
            public function __construct(private $connection) {}

            public function connection($name = null)
            {
                return $this->connection;
            }
        };
        Cache::store()->setStore(new RedisStore($manager, $prefix));
    }
    echo $backoff->remember($argv[2]).PHP_EOL;
    exit;
}
if ($mode === 'check') {
    try {
        $backoff->check();
        echo 'open';
    } catch (RateLimitException) {
        echo 'blocked';
    }
    exit;
}

try {
    $redis->del($physicalKey);
    $backoff->remember('120');
    $value = Cache::get($key);
    ensure(is_string($value) && ctype_digit($value), 'PhpRedis Cache::get must expose numeric string');
    ensure($backoff->remember('30') >= 118, 'Sequential shorter delay shortened the gate');
    ensure($redis->ttl($physicalKey) >= 118, 'Sequential TTL shortened');
    $probe = child(['check']);
    $probe->wait();
    ensure($probe->isSuccessful() && $probe->getOutput() === 'blocked', 'Second process missed the gate');

    for ($iteration = 0; $iteration < 5; $iteration++) {
        $redis->del($physicalKey);
        $workers = [];
        for ($i = 0; $i < 8; $i++) {
            $workers[] = child(['write', $i % 2 === 0 ? '120' : '30', $i % 2 === 0 ? '0' : '200']);
        }
        foreach ($workers as $worker) {
            $worker->wait();
            ensure($worker->isSuccessful(), 'Concurrent worker failed: '.$worker->getOutput().$worker->getErrorOutput());
        }
        ensure((int) Cache::get($key) >= time() + 118, 'Concurrent maximum lost');
        ensure($redis->ttl($physicalKey) >= 118, 'Concurrent TTL shortened');
    }

    // An expired/replaced cache lock cannot affect the Lua update: it uses no lease.
    $mutex = Cache::lock($key.':mutex', 1);
    ensure($mutex->get(), 'Cannot acquire test lease');
    $late = child(['write', '30', '1500']);
    usleep(1100000);
    $newOwner = Cache::lock($key.':mutex', 5);
    ensure($newOwner->get(), 'Lease did not expire');
    $backoff->remember('120');
    $late->wait();
    ensure($late->isSuccessful(), 'Late writer failed');
    $mutex->release();
    ensure($newOwner->isOwnedByCurrentProcess(), 'Late release removed replacement lease');
    ensure($redis->ttl($physicalKey) >= 118, 'Late writer shortened TTL');
    $newOwner->release();

    $redis->del($physicalKey);
    $backoff->remember('1');
    sleep(2);
    $probe = child(['check']);
    $probe->wait();
    ensure($probe->isSuccessful() && $probe->getOutput() === 'open', 'Gate did not expire');
    ensure(Cache::get($key) === null, 'Expired key remains');

    $redis->setex($physicalKey, 10, 'secret-invalid-deadline');
    try {
        $backoff->remember('30');
        throw new RuntimeException('Invalid deadline accepted');
    } catch (UnexpectedIntegrationException $e) {
        ensure($e->getPrevious() === null && ! str_contains((string) $e, 'secret-invalid'), 'Redis error leaked');
    }
    echo 'Redis '.$redis->info('server')['redis_version'].' / PhpRedis '.phpversion('redis').' / serializer NONE: numeric string, 40 concurrent writers, maximum/TTL, stale writer/lease, second process and expiry passed.'.PHP_EOL;
} finally {
    $redis->del($physicalKey);
    $redis->del($physicalKey.':mutex');
}
