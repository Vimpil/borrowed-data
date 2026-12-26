<?php

declare(strict_types=1);

namespace BorrowedData\Tests;

use PHPUnit\Framework\TestCase;
use Redis;

abstract class RedisTestCase extends TestCase
{
    protected Redis $redis;

    /** Every test has its own service name, so tests cannot meet. */
    protected string $of;

    protected function setUp(): void
    {
        $this->redis = self::connect();
        $this->of = 'test-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach ($this->redis->keys('{' . $this->of . '}*') as $key) {
            $this->redis->del($key);
        }
    }

    protected static function connect(): Redis
    {
        $redis = new Redis();
        $redis->connect((string) getenv('REDIS_HOST'), (int) getenv('REDIS_PORT'), 2);

        return $redis;
    }

    /**
     * Runs a function in several processes at the same moment.
     *
     * @param int<1, max> $visitors
     * @param \Closure(int, Redis): string $visitor
     * @return non-empty-list<string> what each of them returned
     */
    protected function atOnce(int $visitors, \Closure $visitor): array
    {
        $files = [];
        $children = [];
        $start = microtime(true) + 0.15;
        for ($i = 0; $i < $visitors; $i++) {
            $file = $files[] = (string) tempnam(sys_get_temp_dir(), 'visitor');
            $child = pcntl_fork();
            if ($child === 0) {
                $redis = self::connect();
                usleep(max(0, (int) (($start - microtime(true)) * 1_000_000)));
                file_put_contents($file, $visitor($i, $redis));
                // Without the shutdown functions of PHPUnit, which belong to the parent.
                posix_kill((int) getmypid(), SIGKILL);
            }
            $children[] = $child;
        }
        foreach ($children as $child) {
            pcntl_waitpid($child, $status);
        }

        return array_map(static function (string $file): string {
            $said = (string) file_get_contents($file);
            unlink($file);

            return $said;
        }, $files);
    }
}
