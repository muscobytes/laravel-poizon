<?php

namespace Muscobytes\Poizon\Internal;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\RedisStore;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Support\Facades\Cache;
use Muscobytes\Poizon\Data\ErrorContext;
use Muscobytes\Poizon\Exceptions\RateLimitException;
use Muscobytes\Poizon\Exceptions\UnexpectedIntegrationException;

final class Backoff
{
    private const MAX_DEADLINE = 2147483647;

    private function key(): string
    {
        return 'poizon-open-backoff:'.hash('sha256', (string) config('poizon.open_platform.app_key'));
    }

    public function check(string $operation = 'unknown'): void
    {
        try {
            $until = $this->deadline(Cache::get($this->key()));
        } catch (\Throwable) {
            throw new UnexpectedIntegrationException(new ErrorContext($operation));
        }
        if ($until > now()->timestamp) {
            throw new RateLimitException(new ErrorContext(operation: $operation, retryAfter: $until - now()->timestamp));
        }
    }

    public function remember(#[\SensitiveParameter] ?string $header): int
    {
        $now = now()->timestamp;
        $candidate = $now + $this->delay($header, $now);
        try {
            $cache = Cache::store();
            $store = $cache->getStore();
            if ($store instanceof RedisStore) {
                $connection = $store->connection();
                // Lua must see the same numeric representation as Cache::get().
                if ($connection instanceof PhpRedisConnection && ($connection->serialized() || $connection->compressed())) {
                    throw new \RuntimeException;
                }
                $until = $connection->eval(<<<'LUA'
local raw = redis.call('GET', KEYS[1])
local existing = 0
if raw then
    if not string.match(raw, '^%d+$') or string.len(raw) > 10 or tonumber(raw) > 2147483647 then
        return redis.error_reply('invalid backoff deadline')
    end
    existing = tonumber(raw)
end
local deadline = math.max(existing, tonumber(ARGV[1]))
if deadline > tonumber(ARGV[2]) then
    redis.call('SET', KEYS[1], string.format('%.0f', deadline), 'EXAT', deadline)
end
return deadline
LUA, 1, $store->getPrefix().$this->key(), $candidate, $now);

                return max(0, $this->deadline($until) - now()->timestamp);
            }
            $update = function () use ($cache, $candidate): int {
                $until = max($this->deadline($cache->get($this->key())), $candidate);
                $remaining = max(0, $until - now()->timestamp);
                if ($remaining > 0 && ! $cache->put($this->key(), $until, $remaining)) {
                    throw new \RuntimeException;
                }

                return $remaining;
            };
            if ($store instanceof ArrayStore) {
                // ArrayStore is process-local and these operations cannot yield.
                return $update();
            }
            if (! $store instanceof DatabaseStore || ($store->getLockConnection() !== null && $store->getLockConnection() !== $store->getConnection())
                || $store->getConnection()->transactionLevel() !== 0) {
                throw new \RuntimeException;
            }
            $mutex = $this->key().':mutex';
            $lock = $cache->lock($mutex, 5);

            $lock->block(1);
            try {
                return $store->getConnection()->transaction(function () use ($store, $lock, $mutex, $update): int {
                    $table = config('cache.stores.'.config('cache.default').'.lock_table') ?: 'cache_locks';
                    $row = $store->getConnection()->table($table)->where('key', $store->getPrefix().$mutex)->lockForUpdate()->first();
                    if (! $row || ! hash_equals($row->owner, $lock->owner()) || $row->expiration <= now()->timestamp) {
                        throw new \RuntimeException;
                    }

                    // The row lock fences takeover until the deadline and TTL commit together.
                    $remaining = $update();
                    if ($row->expiration <= now()->timestamp) {
                        throw new \RuntimeException;
                    }

                    return $remaining;
                });
            } finally {
                if (! $lock->release()) {
                    throw new \RuntimeException;
                }
            }
        } catch (\Throwable) {
            throw new UnexpectedIntegrationException(new ErrorContext(stage: 'storage'));
        }
    }

    private function deadline(#[\SensitiveParameter] mixed $value): int
    {
        if ($value === null) {
            return 0;
        }
        if ((! is_int($value) && (! is_string($value) || ! preg_match('/^\d{1,10}$/D', $value)))
            || $value < 0 || $value > self::MAX_DEADLINE) {
            throw new \RuntimeException;
        }

        return (int) $value;
    }

    private function delay(#[\SensitiveParameter] ?string $header, int $now): int
    {
        if ($header === null || strlen($header) > 64) {
            return 60;
        }
        $value = trim($header);
        if (preg_match('/^\d{1,10}$/D', $value)) {
            return (int) $value <= self::MAX_DEADLINE - $now ? (int) $value : 60;
        }
        $date = \DateTimeImmutable::createFromFormat('!D, d M Y H:i:s \G\M\T', $value, new \DateTimeZone('UTC'));
        if ($date === false || $date->format('D, d M Y H:i:s \G\M\T') !== $value || $date->getTimestamp() > self::MAX_DEADLINE) {
            return 60;
        }

        return max(0, $date->getTimestamp() - $now);
    }
}
