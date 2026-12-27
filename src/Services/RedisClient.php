<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;

class RedisClient
{
    private readonly \Redis $redis;

    private string $host = '127.0.0.1';

    private int $port = 6379;

    private float $timeout = 2.0;

    private ?string $password = null;

    private int $database = 0;

    public function __construct()
    {
        if (! extension_loaded('redis')) {
            throw new RuntimeException('The ext-redis extension is required for the Redis queue backend');
        }

        $this->redis = new \Redis();
    }

    /**
     * @param array<string, scalar|null> $hash
     */
    public function hset(
        string $key,
        array $hash,
        ?int $expireSeconds = null,
    ): int|false {
        if ($expireSeconds === null) {
            return $this->redis->hMSet($key, $hash) ? 1 : false;
        }

        $args = [$key, $expireSeconds];
        foreach ($hash as $field => $value) {
            $args[] = $field;
            $args[] = (string) $value;
        }

        return $this->redis->eval(<<<'LUA'
            redis.call('HSET', KEYS[1], unpack(ARGV, 2))
            if ARGV[1] == '0' then redis.call('PERSIST', KEYS[1])
            else redis.call('EXPIRE', KEYS[1], ARGV[1]) end
            return 1
            LUA, $args, 1);
    }

    public function expireMatchingState(string $key, string $status, string $message, int $seconds): bool
    {
        return $this->redis->eval(<<<'LUA'
            if redis.call('TTL', KEYS[1]) ~= -1 or redis.call('HGET', KEYS[1], 'status') ~= ARGV[1]
                or redis.call('HGET', KEYS[1], 'messageId') ~= ARGV[2] then return 0 end
            return redis.call('EXPIRE', KEYS[1], ARGV[3])
            LUA, [$key, $status, $message, $seconds], 1) === 1;
    }

    public function ttl(string $key): int
    {
        return $this->redis->ttl($key);
    }

    /** @return \Generator<int, string> */
    public function persistentKeys(string $prefix): \Generator
    {
        $cursor = null;
        do {
            $keys = $this->redis->scan($cursor, addcslashes($prefix, '\\*?[]') . '*', 100);
            foreach ($keys ?: [] as $key) {
                if ($this->ttl($key) === -1) {
                    yield $key;
                }
            }
        } while ($cursor !== 0);
    }

    /** @return array<string, string>|false */
    public function hgetall(string $key): array|false
    {
        return $this->redis->hGetAll($key);
    }

    public function del(array|string $keys): int|false
    {
        return $this->redis->del($keys);
    }

    public function setex(string $key, int $seconds, string $value): bool
    {
        return $this->redis->setex($key, $seconds, $value);
    }

    public function get(string $key): string|false
    {
        return $this->redis->get($key);
    }

    public function connect(string $host, int $port, float $timeout): bool
    {
        $this->host = $host;
        $this->port = $port;
        $this->timeout = $timeout;

        return $this->redis->connect($host, $port, $timeout);
    }

    public function auth(string $password): bool
    {
        $this->password = $password;

        return $this->redis->auth($password);
    }

    public function select(int $database): bool
    {
        $this->database = $database;

        return $this->redis->select($database);
    }

    public function close(): bool
    {
        return $this->redis->close();
    }

    public function publish(string $channel, string $message): int|false
    {
        return $this->redis->publish($channel, $message);
    }

    public function expire(string $key, int $seconds): bool
    {
        return $this->redis->expire($key, $seconds);
    }

    public function setReadTimeout(float $timeout): bool
    {
        return $this->redis->setOption(\Redis::OPT_READ_TIMEOUT, (string) $timeout);
    }

    public function reconnect(): bool
    {
        $this->close();

        $connected = $this->redis->connect($this->host, $this->port, $this->timeout);

        if (! $connected) {
            return false;
        }

        if ($this->password !== null && $this->password !== '') {
            $this->redis->auth($this->password);
        }

        $this->redis->select($this->database);

        return true;
    }

    /**
     * @param array<int, string> $keys
     *
     * @return array{0: string, 1: string}|null
     */
    public function brpop(array $keys, float|int $timeout): ?array
    {
        try {
            $result = $this->redis->brPop($keys, $timeout);
        } catch (\RedisException $redisException) {
            // Recover the connection so the next blocking read can proceed.
            if (str_contains(strtolower($redisException->getMessage()), 'read error')) {
                $this->reconnect();

                return null;
            }

            throw $redisException;
        }

        if ($result === false || ! is_array($result) || count($result) < 2) {
            return null;
        }

        return [(string) $result[0], (string) $result[1]];
    }

    /**
     * @param array<int, string> $values
     */
    public function lpush(string $key, array $values): int|false
    {
        return $this->redis->lPush($key, ...$values);
    }

    /**
     * @param array<int, string> $values
     */
    public function rpush(string $key, array $values): int|false
    {
        return $this->redis->rPush($key, ...$values);
    }
}
