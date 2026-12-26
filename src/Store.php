<?php

declare(strict_types=1);

namespace BorrowedData;

use Redis;

/**
 * Everything the visitors share. Each decision is one script, so Redis takes it for one visitor at a time, and all
 * times come from the clock of the Redis server.
 */
final class Store
{
    /**
     * What is known, and whether this visitor should ask the service.
     * Returns: known (0/1), absent (0/1), value, age, ticket (0 = do not ask), reason, last ring of the bell.
     */
    private const LOOK = <<<'LUA'
        local entry, service, bell, asked = KEYS[1], KEYS[2], KEYS[3], KEYS[4]
        local fresh, absent, lease, rate = tonumber(ARGV[1]), tonumber(ARGV[2]), tonumber(ARGV[3]), tonumber(ARGV[4])
        local t = redis.call('TIME')
        local now = t[1] * 1000 + math.floor(t[2] / 1000)

        local e = redis.call('HMGET', entry, 'value', 'absent', 'asked', 'leased', 'known', 'again')
        local known, age = e[5] == '1' and 1 or 0, -1
        if known == 1 then
            age = math.max(0, now - tonumber(e[3]))
            if age < (e[2] == '1' and absent or fresh) then
                return {1, tonumber(e[2]), e[1], age, '0', '', ''}
            end
        end
        local function answer(ticket, reason)
            local last = redis.call('XREVRANGE', bell, '+', '-', 'COUNT', 1)
            return {known, tonumber(e[2] or 0), e[1] or '', age, ticket, reason, last[1] and last[1][1] or '0-0'}
        end

        if e[4] and tonumber(e[4]) > now then return answer('0', 'somebody is asking') end
        if e[6] and tonumber(e[6]) > now then return answer('0', 'it failed a moment ago') end

        local s = redis.call('HMGET', service, 'closed', 'trial', 'ticket')
        if s[1] and tonumber(s[1]) > now then return answer('0', 'the service gets a pause') end
        if s[1] and s[2] and tonumber(s[2]) > now then return answer('0', 'one visitor tries the service') end

        -- The list holds the times of the last requests. A new one may start when the one "rate" places back is a second old.
        local back = redis.call('LINDEX', asked, rate - 1)
        if back and now - tonumber(back) < 1000 then return answer('0', 'the allowance is used up') end
        redis.call('LPUSH', asked, now)
        redis.call('LTRIM', asked, 0, rate - 1)
        redis.call('PEXPIRE', asked, 1000)
        if s[1] then redis.call('HSET', service, 'trial', now + lease) end

        -- Tickets count upwards. They start from the clock, so they stay in order when Redis has lost its data.
        local ticket = math.max(tonumber(s[3] or 0) + 1, t[1] * 1000000 + t[2])
        ticket = string.format('%.0f', ticket)
        redis.call('HSET', service, 'ticket', ticket)
        redis.call('HSET', entry, 'leased', now + lease, 'ticket', ticket)
        if known == 0 then redis.call('PEXPIRE', entry, lease * 2) end
        return answer(ticket, '')
        LUA;

    /** Keeps a value. Refused when somebody with a later ticket was faster. */
    private const KEEP = <<<'LUA'
        local entry, service, bell = KEYS[1], KEYS[2], KEYS[3]
        local ticket, absent, value, keep, took = ARGV[1], ARGV[2], ARGV[3], tonumber(ARGV[4]), tonumber(ARGV[5])
        -- A request from before the pause says nothing about the service now, so it does not end the pause.
        if tonumber(ticket) > tonumber(redis.call('HGET', service, 'closedat') or 0) then
            redis.call('HDEL', service, 'failures', 'closed', 'closedat', 'trial')
        end
        if tonumber(ticket) < tonumber(redis.call('HGET', entry, 'kept') or 0) then return 0 end
        local t = redis.call('TIME')
        local now = t[1] * 1000 + math.floor(t[2] / 1000)
        redis.call('HSET', entry, 'value', value, 'absent', absent, 'known', 1, 'kept', ticket, 'asked', now - took)
        redis.call('HDEL', entry, 'again')
        if ticket == redis.call('HGET', entry, 'ticket') then redis.call('HDEL', entry, 'leased') end
        redis.call('PEXPIRE', entry, keep)
        redis.call('XADD', bell, 'MAXLEN', 1, '*', 'kept', 1)
        redis.call('PEXPIRE', bell, 60000)
        return 1
        LUA;

    /** Remembers a failure, and gives the service a pause after several or when it asks for one. */
    private const FAIL = <<<'LUA'
        local entry, service, bell = KEYS[1], KEYS[2], KEYS[3]
        local ticket, limit, pause, wanted, again = ARGV[1], tonumber(ARGV[2]), tonumber(ARGV[3]), tonumber(ARGV[4]), tonumber(ARGV[5])
        local t = redis.call('TIME')
        local now = t[1] * 1000 + math.floor(t[2] / 1000)
        local failures = redis.call('HINCRBY', service, 'failures', 1)
        if tonumber(ticket) > tonumber(redis.call('HGET', service, 'closedat') or 0) then redis.call('HDEL', service, 'trial') end
        if failures >= limit or wanted > 0 then
            local closed = tonumber(redis.call('HGET', service, 'closed') or 0)
            redis.call('HSET', service, 'closed', math.max(closed, now + math.max(failures >= limit and pause or 0, wanted)),
                'closedat', redis.call('HGET', service, 'ticket') or ticket)
        end
        if ticket == redis.call('HGET', entry, 'ticket') then
            redis.call('HDEL', entry, 'leased')
            redis.call('HSET', entry, 'again', now + again)
            if not redis.call('HGET', entry, 'known') then redis.call('PEXPIRE', entry, again) end
        end
        redis.call('XADD', bell, 'MAXLEN', 1, '*', 'failed', 1)
        redis.call('PEXPIRE', bell, 60000)
        return failures
        LUA;

    private const HEALTH = <<<'LUA'
        local t = redis.call('TIME')
        local now = t[1] * 1000 + math.floor(t[2] / 1000)
        local recent = 0
        for _, at in ipairs(redis.call('LRANGE', KEYS[4], 0, -1)) do
            if now - tonumber(at) < 1000 then recent = recent + 1 end
        end
        local s = redis.call('HMGET', KEYS[2], 'closed', 'failures')
        return {math.max(0, tonumber(s[1] or 0) - now), tonumber(s[2] or 0), recent}
        LUA;

    /**
     * Around every script. The answer repeats the mark of its question, so an answer to somebody else's question is
     * noticed. The script chooses the database itself: a persistent connection may still be in the one of another page.
     */
    private const MARKED = "local function script()\n%s\nend\nredis.call('SELECT', ARGV[#ARGV - 1])\nreturn {ARGV[#ARGV], script()}";

    /** @param string $of name of the service. Its visitors share one allowance and one pause */
    public function __construct(private readonly Redis $redis, private readonly string $of, private readonly Rules $rules)
    {
        if ($of === '' || strpbrk($of, '{}') !== false) {
            throw new \InvalidArgumentException('The name of the service must not be empty or contain braces');
        }
    }

    public function look(string $name): Look
    {
        /** @var array{int, int, string, int, string, string, string} $r */
        $r = $this->run(self::LOOK, $name, [$this->rules->freshMs, $this->rules->absentMs, $this->rules->leaseMs, $this->rules->perSecond]);

        return new Look($r[0] === 1, $r[1] === 1, $r[2], $r[3], (int) $r[4], $r[5], $r[6]);
    }

    public function keep(string $name, int $ticket, ?string $value, int $tookMs): bool
    {
        $keep = $value === null ? $this->rules->absentMs : $this->rules->keepMs;

        return $this->run(self::KEEP, $name, [$ticket, $value === null ? 1 : 0, $value ?? '', $keep, $tookMs]) === 1;
    }

    public function fail(string $name, int $ticket, ?int $waitMs): void
    {
        $this->run(self::FAIL, $name, [$ticket, $this->rules->failuresInARow, $this->rules->pauseMs,
            min($waitMs ?? 0, $this->rules->longestPauseMs), $this->rules->retryMs]);
    }

    public function health(): Health
    {
        /** @var array{int, int, int} $r */
        $r = $this->run(self::HEALTH, '', [0]);

        return new Health(...$r);
    }

    /** Sleeps until somebody has kept a value or failed, or until the time is over. Redis wakes all who wait. */
    public function waitForBell(string $name, string $lastRing, int $ms): bool
    {
        $stream = [$this->keys($name)[2] => $lastRing];
        $timeout = (float) $this->redis->getOption(Redis::OPT_READ_TIMEOUT);
        $wait = fn (): bool => (bool) $this->orHangUp(fn (): mixed => $this->redis->xRead($stream, 1, $ms));
        if ($timeout <= 0 || $timeout * 1_000 > $ms + 500) {
            return $wait();
        }
        // The connection would give up before Redis answers. Never restore 0: phpredis takes it for "at once".
        $this->redis->setOption(Redis::OPT_READ_TIMEOUT, $ms / 1_000 + 1);
        try {
            return $wait();
        } finally {
            $this->redis->setOption(Redis::OPT_READ_TIMEOUT, $timeout);
        }
    }

    /**
     * @param non-empty-list<int|string> $arguments
     */
    private function run(string $script, string $name, array $arguments): mixed
    {
        $script = sprintf(self::MARKED, $script);
        $mark = bin2hex(random_bytes(8));
        // phpredis 6 keeps the number when it connects again. If it cannot tell it, SELECT fails in the script.
        $database = $this->orHangUp(fn (): mixed => $this->redis->getDbNum());
        $all = [...$this->keys($name), ...$arguments, $database, $mark];
        $result = $this->orHangUp(fn (): mixed => $this->redis->evalSha(sha1($script), $all, 4));
        if ($result === false && str_starts_with((string) $this->redis->getLastError(), 'NOSCRIPT')) {
            $this->redis->clearLastError();
            $result = $this->orHangUp(fn (): mixed => $this->redis->eval($script, $all, 4));
        }
        $error = $this->redis->getLastError();
        if ($result === false && $error !== null) {
            throw new \RedisException($error);
        }
        if (!is_array($result) || ($result[0] ?? null) !== $mark) {
            $this->redis->close();
            throw new \RedisException('the answer belongs to another question');
        }

        return $result[1];
    }

    /**
     * When Redis answers too late, phpredis gives up, but keeps the connection. The late answer then arrives as the
     * answer to the next command. So after an error this connection is closed, and the next command opens a new one.
     *
     * @template T
     *
     * @param \Closure(): T $command
     *
     * @return T
     */
    private function orHangUp(\Closure $command): mixed
    {
        try {
            return $command();
        } catch (\RedisException $e) {
            $this->redis->close();
            throw $e;
        }
    }

    /** @return array{string, string, string, string} The braces keep all on one server of a Redis cluster. */
    private function keys(string $name): array
    {
        return ["{{$this->of}}:entry:$name", "{{$this->of}}:service", "{{$this->of}}:bell:$name", "{{$this->of}}:asked"];
    }
}
