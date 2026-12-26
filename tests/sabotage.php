<?php

declare(strict_types=1);

/*
 * Do the tests notice when the library stops keeping its promises? Each entry breaks one line of the source on
 * purpose, runs the tests and expects them to fail. The work happens in copies, four at a time.
 */

$sabotages = [
    'everybody gets a ticket' => ['Store.php', "if e[4] and tonumber(e[4]) > now then", 'if false then'],
    'a late answer replaces a newer one' => ['Store.php', "if tonumber(ticket) < tonumber(redis.call('HGET', entry, 'kept') or 0) then return 0 end", ''],
    'a late failure gives away the ticket of somebody else' => ['Store.php', "        if ticket == redis.call('HGET', entry, 'ticket') then\n            redis.call('HDEL'", "        if true then\n            redis.call('HDEL'"],
    'nobody hears of a value' => ['Store.php', "redis.call('XADD', bell, 'MAXLEN', 1, '*', 'kept', 1)", ''],
    'nobody hears of a failure' => ['Store.php', "redis.call('XADD', bell, 'MAXLEN', 1, '*', 'failed', 1)", ''],
    'no allowance' => ['Store.php', "if back and now - tonumber(back) < 1000 then return answer('0', 'the allowance is used up') end", ''],
    'one request too many each second' => ['Store.php', "'LINDEX', asked, rate - 1)", "'LINDEX', asked, rate)"],
    'the allowance comes back too early' => ['Store.php', 'if back and now - tonumber(back) < 1000 then', 'if back and now - tonumber(back) < 900 then'],
    'a bad name is asked for on every page' => ['Store.php', "if e[6] and tonumber(e[6]) > now then return answer('0', 'it failed a moment ago') end", ''],
    'no pause after failures' => ['Store.php', "if s[1] and tonumber(s[1]) > now then return answer('0', 'the service gets a pause') end", ''],
    'everybody tries after the pause' => ['Store.php', "if s[1] then redis.call('HSET', service, 'trial', now + lease) end", ''],
    'a success does not end the pause' => ['Store.php', "redis.call('HDEL', service, 'failures', 'closed', 'closedat', 'trial')", ''],
    'a success from before the pause ends it' => ['Store.php', "if tonumber(ticket) > tonumber(redis.call('HGET', service, 'closedat') or 0) then\n            redis.call('HDEL', service, 'failures'", "if true then\n            redis.call('HDEL', service, 'failures'"],
    'tickets restart when Redis is empty' => ['Store.php', "t[1] * 1000000 + t[2])", '1)'],
    'a pause can last a year' => ['Store.php', 'min($waitMs ?? 0, $this->rules->longestPauseMs)', '($waitMs ?? 0)'],
    'ignores Retry-After' => ['HttpService.php', "\$wait = self::milliseconds(trim(substr(\$line, 12)));", ''],
    'a very long Retry-After is a crash' => ['HttpService.php', '(int) substr($retryAfter, 0, 12) * 1_000', '(int) $retryAfter * 1_000'],
    'ignores the wish of the service' => ['Store.php', 'min($waitMs ?? 0, $this->rules->longestPauseMs)', '0'],
    'the age counts from the answer' => ['Store.php', "'asked', now - took)", "'asked', now)"],
    'remembers "nothing there" as long as a value' => ['Store.php', '$keep = $value === null ? $this->rules->absentMs : $this->rules->keepMs;', '$keep = $this->rules->keepMs;'],
    'keeps old values for ever' => ['Store.php', "redis.call('PEXPIRE', entry, keep)", ''],
    'the visitor waits for the refresh' => ['BorrowedData.php', '            $this->later[$name] = $look->ticket;
        }
        if', '            return $this->ask($name, $look->ticket);
        }
        if'],
    'never refreshes' => ['BorrowedData.php', '$this->ask((string) $name, $ticket);', ''],
    'waits as long as it takes' => ['Store.php', '->xRead($stream, 1, $ms)', '->xRead($stream, 1, 0)'],
    'gives up before Redis answers' => ['Store.php', '$this->redis->setOption(Redis::OPT_READ_TIMEOUT, $ms / 1_000 + 1);', ''],
    'an error counts as "nothing there"' => ['HttpService.php', 'if ($code === 404 || $code === 410) {', 'if ($code >= 400) {'],
    'a web page counts as data' => ['HttpService.php', 'if ($this->accept !== null && !($this->accept)($body)) {', 'if (false) {'],
    'reads an endless answer' => ['HttpService.php', 'return $tooLong ? 0 : strlen($part);', 'return strlen($part);'],
    'no time limit' => ['HttpService.php', 'CURLOPT_TIMEOUT_MS => $this->timeoutMs,', ''],
    'reads files from the disk' => ['HttpService.php', 'CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,', ''],
    'a value that arrived is thrown away' => ['BorrowedData.php', "        } catch (RedisException \$e) {\n            \$why", "        } catch (\\DomainException \$e) {\n            \$why"],
    'a defect in the service class is hidden' => ['BorrowedData.php', "            throw \$e;\n", "            return new Answer(State::Unknown);\n"],
    'a dead store breaks the page' => ['BorrowedData.php', "        } catch (RedisException \$e) {\n            // Without", "        } catch (\\DomainException \$e) {\n            // Without"],
    'a late answer of Redis stays on the connection' => ['Store.php', "            \$this->redis->close();\n            throw \$e;", "            throw \$e;"],
    'takes an answer to another question' => ['Store.php', '($result[0] ?? null) !== $mark', 'false'],
    'takes the database of the connection' => ['Store.php', "redis.call('SELECT', ARGV[#ARGV - 1])\\n", ''],
    'always takes database 0' => ['Store.php', '$this->redis->getDbNum()', '0'],
    'asks the service when the store is dead' => ['BorrowedData.php', "return new Answer(State::Unknown, why: 'no store: ' . \$e->getMessage());", "return new Answer(State::Unknown, \$this->service->ask(\$name), why: 'no store: ' . \$e->getMessage());"],
];

$root = dirname(__DIR__);
exec('cd ' . escapeshellarg($root) . ' && php vendor/bin/phpunit --do-not-cache-result', $said, $status);
if ($status !== 0) {
    echo "The unchanged tests fail. Fix that first.\n";
    exit(1);
}
// Tests stop the whole Redis server for a moment. Two runs on one server would disturb each other and report
// defects as noticed that were not. So one run at a time, or one for each server in SABOTAGE_REDIS_PORTS.
$ports = array_filter(explode(',', (string) getenv('SABOTAGE_REDIS_PORTS'))) ?: [(string) getenv('REDIS_PORT') ?: '6379'];
$waiting = $sabotages;
$running = [];
$unnoticed = 0;
while ($waiting !== [] || $running !== []) {
    while (count($running) < count($ports) && $waiting !== []) {
        $name = array_key_first($waiting);
        [$file, $good, $bad] = array_shift($waiting);
        $source = (string) file_get_contents("$root/src/$file");
        if (substr_count($source, $good) !== 1) {
            echo "OUTDATED   $name: the line is not in $file exactly once\n";
            $unnoticed++;
            continue;
        }
        $copy = sys_get_temp_dir() . '/sabotage-' . bin2hex(random_bytes(5));
        mkdir($copy);
        // The vendor directory is copied too: Composer finds the sources relative to it.
        exec(sprintf('cp -R %1$s/src %1$s/tests %1$s/experiments %1$s/vendor %1$s/phpunit.xml %2$s', escapeshellarg($root), escapeshellarg($copy)));
        file_put_contents("$copy/src/$file", str_replace($good, $bad, $source));
        $port = array_values(array_diff($ports, array_column($running, 2)))[0];
        $process = proc_open(['php', 'vendor/bin/phpunit', '--stop-on-defect', '--do-not-cache-result'], [1 => ['file', "$copy/said", 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $copy, ['REDIS_PORT' => $port] + getenv());
        if (is_resource($process)) {
            $running[$name] = [$process, $copy, $port];
        }
    }
    foreach ($running as $name => [$process, $copy]) {
        $status = proc_get_status($process);
        if ($status['running']) {
            continue;
        }
        preg_match('/^1\) (\S+)/m', (string) file_get_contents("$copy/said"), $by);
        printf("%s %s%s\n", $status['exitcode'] === 0 ? 'UNNOTICED ' : 'noticed   ', $name, isset($by[1]) ? "\n             by " . substr((string) strrchr($by[1], '\\'), 1) : '');
        $unnoticed += (int) ($status['exitcode'] === 0);
        proc_close($process);
        exec('rm -r ' . escapeshellarg($copy));
        unset($running[$name]);
    }
    usleep(50_000);
}
echo $unnoticed === 0 ? "\nAll " . count($sabotages) . " sabotages were noticed.\n" : "\n$unnoticed not noticed.\n";
exit($unnoticed === 0 ? 0 : 1);
