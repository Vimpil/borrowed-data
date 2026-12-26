<?php

declare(strict_types=1);

namespace BorrowedData\Tests;

use BorrowedData\BorrowedData;
use BorrowedData\Rules;
use BorrowedData\Service;
use BorrowedData\Store;
use BorrowedData\Unavailable;
use Redis;

/** The same rules with real processes that arrive at the same moment. */
final class CrowdTest extends RedisTestCase
{
    public function testThirtyVisitorsCauseOneRequest(): void
    {
        $start = hrtime(true);
        $answers = $this->atOnce(30, fn (int $i, Redis $redis) => $this->get($redis, 300, 'tide', patienceMs: 5_000));

        $this->assertLessThan(1_500, (hrtime(true) - $start) / 1_000_000, 'Redis wakes them, they do not wait for the end of their patience');
        $this->assertSame(array_fill(0, 30, 'fresh tide'), $answers);
        $this->assertSame('1', $this->redis->get($this->counter()));
    }

    public function testAllWhoWaitLearnOfAFailureAtOnce(): void
    {
        $start = hrtime(true);
        $answers = $this->atOnce(20, fn (int $i, Redis $redis) => $this->get($redis, 200, null, patienceMs: 5_000));
        $took = (hrtime(true) - $start) / 1_000_000;

        $this->assertSame(array_fill(0, 20, 'unknown '), $answers);
        $this->assertLessThan(1_500, $took, 'Nobody may sit out the full patience');
        $this->assertSame('1', $this->redis->get($this->counter()));
    }

    public function testVisitorsDoNotWaitLongerThanTheirPatience(): void
    {
        $longest = max(array_map(intval(...), $this->atOnce(10, function (int $i, Redis $redis) {
            if ($i > 0) {
                usleep(50_000);
            }
            $start = hrtime(true);
            $this->get($redis, 1_200, 'tide', patienceMs: 200);

            return $i === 0 ? '0' : (string) ((hrtime(true) - $start) / 1_000_000);
        })));

        $this->assertGreaterThanOrEqual(200, $longest);
        $this->assertLessThan(500, $longest);
    }

    public function testAVisitorWhoDiesDoesNotStopTheOthers(): void
    {
        $rules = new Rules(leaseMs: 300, perSecond: 100);
        $this->atOnce(1, function (int $i, Redis $redis) use ($rules) {
            (new Store($redis, $this->of, $rules))->look('dover');

            return 'has the ticket and is killed';
        });

        $store = new Store($this->redis, $this->of, $rules);
        $this->assertSame('somebody is asking', $store->look('dover')->reason);
        usleep(310_000);
        $this->assertGreaterThan(0, $store->look('dover')->ticket);
    }

    private function counter(): string
    {
        return '{' . $this->of . '}:counted by the test';
    }

    private function get(Redis $redis, int $takesMs, ?string $says, int $patienceMs = 2_000): string
    {
        $service = new class($redis, $this->counter(), $takesMs, $says) implements Service {
            public function __construct(private Redis $redis, private string $counter, private int $takesMs, private ?string $says)
            {
            }

            public function ask(string $name): string
            {
                $this->redis->incr($this->counter);
                usleep($this->takesMs * 1_000);

                return $this->says ?? throw new Unavailable('gone');
            }
        };
        $answer = (new BorrowedData($redis, $this->of, $service, new Rules(patienceMs: $patienceMs, perSecond: 100)))->get('dover');

        return $answer->state->value . ' ' . $answer->value;
    }
}
