<?php

declare(strict_types=1);

namespace App\Services\Queue;

final class QueueScripts
{
    public const string DISPATCH = <<<'LUA'
        local function check(key, expected)
            local actual = redis.call('TYPE', key).ok
            return actual == 'none' or actual == expected
        end
        if not check(KEYS[1], 'list') or not check(KEYS[2], 'hash')
            or (ARGV[5] ~= '' and not check(ARGV[5], 'string'))
            or (ARGV[6] ~= '' and not check(ARGV[6], 'hash')) then
            return redis.error_reply('Invalid dispatch key type')
        end
        if ARGV[5] ~= '' then
            local previous = redis.call('GET', ARGV[5])
            if previous then
                if ARGV[6] ~= '' then return 'CHAT_BUSY' end
                return previous
            end
        end
        if ARGV[6] ~= '' then
            local status = redis.call('HGET', ARGV[6], 'status')
            local previous = redis.call('HGET', ARGV[6], 'messageId')
            if status == 'queued' or status == 'running' or status == 'deleted'
                or previous == ARGV[7] then return 'CHAT_BUSY' end
            redis.call('PERSIST', ARGV[6])
            redis.call('HSET', ARGV[6], 'messageId', ARGV[7], 'status', 'queued', 'attempted', '0',
                'jobId', ARGV[1], 'queue', ARGV[2], 'jobMessageId', ARGV[7])
            if ARGV[8] ~= '' then
                redis.call('HSET', ARGV[6], 'submissionId', ARGV[8], 'submissionMessageId', ARGV[7])
            end
        end
        local clock = redis.call('TIME')
        redis.call('HSET', KEYS[2], 'id', ARGV[1], 'queue_name', ARGV[2],
            'job_class', ARGV[3], 'payload', ARGV[4], 'attempts', 0, 'state', 'ready',
            'deduplication_key', ARGV[5], 'dispatched_at', clock[1] .. '.' .. string.format('%06d', clock[2]))
        if ARGV[9] ~= '' then
            redis.call('HSET', KEYS[2], 'traceparent', ARGV[9])
            if ARGV[10] ~= '' then redis.call('HSET', KEYS[2], 'tracestate', ARGV[10]) end
        end
        redis.call('LPUSH', KEYS[1], ARGV[1])
        if ARGV[5] ~= '' then redis.call('SET', ARGV[5], ARGV[1]) end
        return ARGV[1]
        LUA;

    // Server time and fencing tokens make transitions independent of worker clocks.
    private const string RETENTION = <<<'LUA'
        local clock = redis.call('TIME')
        local now = tonumber(clock[1]) + tonumber(clock[2]) / 1000000
        local root, maxAge = ARGV[1], tonumber(ARGV[2])
        local prefix = root .. 'queue:job:'
        local chat, telegram = root .. 'chat:submission:', root .. 'telegram:update:'
        local function terminal(key, id)
            local dedup = redis.call('HGET', key, 'deduplication_key')
            if not dedup or dedup == '' then return end
            local ttl
            if dedup:sub(1, #chat) == chat then ttl = ARGV[3]
            elseif dedup:sub(1, #telegram) == telegram then ttl = ARGV[4] end
            if ttl and redis.call('TTL', dedup) == -1 and redis.pcall('GET', dedup) == id then
                redis.call('EXPIRE', dedup, ttl)
            end
        end
        local function aged(key, id)
            local dispatched = tonumber(redis.call('HGET', key, 'dispatched_at'))
            if not dispatched then
                -- Older dispatches used UUIDv7 but did not store a timestamp.
                local high, low = id:match('^(%x%x%x%x%x%x%x%x)%-(%x%x%x%x)%-7')
                dispatched = high and tonumber(high .. low, 16) / 1000 or now
                redis.call('HSET', key, 'dispatched_at', dispatched)
            end
            return dispatched + maxAge <= now
        end
        local function dead(queue, id, reason)
            local key = prefix .. id
            redis.call('ZREM', queue .. ':leased', id)
            redis.call('ZREM', queue .. ':delayed', id)
            redis.call('PERSIST', key)
            redis.call('HDEL', key, 'token')
            redis.call('HSET', key, 'state', 'dead', 'last_error', reason)
            redis.call('ZADD', queue .. ':dead', now, id)
            terminal(key, id)
        end

        LUA;

    public const string MAINTAIN = self::RETENTION . <<<'LUA'
        local page = redis.call('SCAN', ARGV[5], 'MATCH', ARGV[6], 'COUNT', 100)
        local jobs = {}
        local function visit(key)
            if redis.call('TYPE', key).ok ~= 'hash' then return end
            local fields = redis.call('HMGET', key, 'id', 'queue_name', 'state', 'resolved_at')
            local id, name, state, resolved = unpack(fields)
            if not id or not name or key ~= prefix .. id then return end
            local queue = root .. 'queue:' .. name
            if state ~= 'dead' then
                if state and state ~= 'ready' and state ~= 'delayed' and state ~= 'leased' then return end
                if not aged(key, id) or tonumber(redis.call('ZSCORE', queue .. ':leased', id) or 0) > now then
                    return
                end
                redis.call('LREM', queue, 0, id)
                dead(queue, id, 'active retention exceeded')
            else
                terminal(key, id)
            end
            if not resolved then
                table.insert(jobs, redis.call('HGETALL', key))
            elseif tonumber(resolved) and tonumber(resolved) + tonumber(ARGV[7]) <= now then
                redis.call('ZREM', queue .. ':dead', id)
                redis.call('DEL', key)
            end
        end
        for _, key in ipairs(page[2]) do visit(key) end
        return {page[1], jobs}
        LUA;

    public const string TRANSITION = self::RETENTION . <<<'LUA'
        local action, id, token = ARGV[5], ARGV[6], ARGV[7]
        local lease, maxAttempts = tonumber(ARGV[8]), tonumber(ARGV[9])
        local delayBase, delayMax = tonumber(ARGV[10]), tonumber(ARGV[11])
        local function retry(jobId, reason)
            local key = prefix .. jobId
            if redis.call('HGET', key, 'state') ~= 'leased' then
                redis.call('ZREM', KEYS[2], jobId)
                return
            end
            local attempts = tonumber(redis.call('HGET', key, 'attempts') or '0')
            if aged(key, jobId) then
                dead(KEYS[1], jobId, 'active retention exceeded')
            elseif attempts >= maxAttempts then
                dead(KEYS[1], jobId, reason)
            else
                local delay = math.min(delayMax, delayBase * 2 ^ math.min(30, attempts - 1))
                redis.call('ZREM', KEYS[2], jobId)
                redis.call('HDEL', key, 'token')
                redis.call('HSET', key, 'state', 'delayed', 'last_error', reason)
                redis.call('ZADD', KEYS[3], now + delay, jobId)
            end
        end
        if action == 'reserve' then
            for _, expired in ipairs(redis.call('ZRANGEBYSCORE', KEYS[2], '-inf', now, 'LIMIT', 0, 100)) do
                retry(expired, 'lease expired')
            end
            for _, ready in ipairs(redis.call('ZRANGEBYSCORE', KEYS[3], '-inf', now, 'LIMIT', 0, 100)) do
                redis.call('ZREM', KEYS[3], ready)
                redis.call('LPUSH', KEYS[1], ready)
            end
            for i = 1, 100 do
                local nextId = redis.call('RPOP', KEYS[1])
                if not nextId then return {} end
                local key = prefix .. nextId
                local state = redis.call('HGET', key, 'state')
                if redis.call('EXISTS', key) == 1 and (not state or state == 'ready' or state == 'delayed') then
                    if aged(key, nextId) then
                        dead(KEYS[1], nextId, 'active retention exceeded')
                    else
                        redis.call('PERSIST', key)
                        redis.call('HINCRBY', key, 'attempts', 1)
                        redis.call('HSET', key, 'state', 'leased', 'token', token)
                        redis.call('ZADD', KEYS[2], now + lease, nextId)
                        return redis.call('HGETALL', key)
                    end
                end
            end
            return {}
        end
        local key = prefix .. id
        local expires = tonumber(redis.call('ZSCORE', KEYS[2], id) or '0')
        if token == '' or redis.call('HGET', key, 'token') ~= token or expires <= now then return 0 end
        if action == 'renew' then
            redis.call('ZADD', KEYS[2], now + lease, id)
        elseif action == 'ack' then
            terminal(key, id)
            redis.call('ZREM', KEYS[2], id)
            redis.call('DEL', key)
        elseif action == 'release' then
            retry(id, 'execution failed')
        elseif action == 'fail' then
            dead(KEYS[1], id, 'non-retryable execution')
        elseif action == 'defer' and aged(key, id) then
            dead(KEYS[1], id, 'active retention exceeded')
        elseif action == 'defer' then
            redis.call('ZREM', KEYS[2], id)
            redis.call('HDEL', key, 'token')
            redis.call('HINCRBY', key, 'attempts', -1)
            redis.call('HSET', key, 'state', 'delayed', 'last_error', 'chat contention')
            redis.call('ZADD', KEYS[3], now + delayBase, id)
        else
            return redis.error_reply('Unknown queue transition')
        end
        return 1
        LUA;
}
