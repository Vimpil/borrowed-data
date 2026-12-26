<?php

declare(strict_types=1);

namespace BorrowedData\Tests;

use BorrowedData\Asked;
use BorrowedData\BorrowedData;
use BorrowedData\Health;
use BorrowedData\Rules;
use BorrowedData\State;
use BorrowedData\Store;
use BorrowedData\Unavailable;
use PHPUnit\Framework\Attributes\TestWith;

final class BorrowedDataTest extends RedisTestCase
{
    public function testAsksOnceAndRemembers(): void
    {
        $service = new Scripted(fn (int $n) => "tide $n");
        $tides = $this->tides($service);

        for ($i = 0; $i < 3; $i++) {
            $this->assertSame([State::Fresh, 'tide 1'], $this->said($tides->get('dover')));
        }
        $this->assertSame(1, $service->asked);
        $this->assertSame([State::Fresh, 'tide 2'], $this->said($tides->get('calais')));
    }

    public function testShowsTheOldValueAtOnceAndRefreshesAfterThePage(): void
    {
        $service = new Scripted(fn (int $n) => "tide $n");
        $tides = $this->tides($service, freshMs: 50);
        $tides->get('dover');
        usleep(60_000);

        $answer = $tides->get('dover');
        $this->assertSame([State::Old, 'tide 1'], $this->said($answer));
        $this->assertGreaterThanOrEqual(50, $answer->ageMs);
        $this->assertSame(1, $service->asked, 'The visitor must not wait for the service');

        $tides->refresh();
        $this->assertSame([State::Fresh, 'tide 2'], $this->said($tides->get('dover')));
        $tides->refresh();
        $this->assertSame(2, $service->asked, 'There is nothing left to refresh');
    }

    public function testOnlyOneVisitorGetsTheTicket(): void
    {
        $service = new Scripted(fn (int $n) => "tide $n");
        $first = $this->tides($service, freshMs: 50);
        $first->get('dover');
        usleep(60_000);

        $second = $this->tides($service, freshMs: 50);
        $first->get('dover');
        $this->assertSame('somebody is asking', $second->get('dover')->why);
        $second->refresh();
        $this->assertSame(1, $service->asked);
        $first->refresh();
        $this->assertSame(2, $service->asked);
    }

    public function testKeepsTheOldValueWhenTheServiceFails(): void
    {
        $service = new Scripted(fn (int $n) => $n === 1 ? 'tide' : throw new Unavailable('gone'));
        $tides = $this->tides($service, freshMs: 20, retryMs: 5);
        $tides->get('dover');
        usleep(30_000);
        for ($i = 0; $i < 10; $i++) {
            $this->assertSame([State::Old, 'tide'], $this->said($tides->get('dover')));
            $tides->refresh();
            usleep(6_000);
        }
        $this->assertSame(4, $service->asked, 'One success, three failures, then a pause');
        $this->assertSame('the service gets a pause', $tides->get('dover')->why);
    }

    public function testForgetsWhatIsTooOld(): void
    {
        $tides = $this->tides(new Scripted(fn (int $n) => $n === 1 ? 'tide' : throw new Unavailable('gone')), freshMs: 20, keepMs: 80);
        $tides->get('dover');
        usleep(100_000);

        $this->assertSame([State::Unknown, null], $this->said($tides->get('dover')));
    }

    public function testNothingThereIsAnAnswerAndIsForgottenSooner(): void
    {
        $service = new Scripted(fn (int $n) => $n === 1 ? null : 'a new port');
        $tides = $this->tides($service, absentMs: 60);

        for ($i = 0; $i < 3; $i++) {
            $this->assertSame(State::Absent, $tides->get('atlantis')->state);
        }
        $this->assertSame(1, $service->asked);
        usleep(70_000);
        $this->assertSame([State::Fresh, 'a new port'], $this->said($tides->get('atlantis')));
    }

    public function testAFailureIsNotTheSameAsNothing(): void
    {
        $answer = $this->tides(new Scripted(fn () => throw new Unavailable('The service answered 500')))->get('dover');

        $this->assertSame(State::Unknown, $answer->state);
        $this->assertSame('The service answered 500', $answer->why);
    }

    public function testAfterThePauseOneVisitorTries(): void
    {
        // The third request is the first after the pause.
        $service = new Scripted(fn (int $n) => $n > 2 ? 'tide' : throw new Unavailable('gone'));
        $tides = $this->tides($service, pauseMs: 100, failuresInARow: 2, retryMs: 50);
        foreach (['a', 'b', 'c', 'd'] as $port) {
            $tides->get($port);
        }
        $this->assertSame(2, $service->asked);
        usleep(120_000);

        $store = new Store($this->redis, $this->of, new Rules(freshMs: 1_000));
        $this->assertGreaterThan(0, $store->look('a')->ticket);
        $this->assertSame('one visitor tries the service', $store->look('b')->reason);

        $this->redis->hDel('{' . $this->of . '}:service', 'trial');
        $this->assertSame(State::Fresh, $tides->get('c')->state);
        $this->assertSame(State::Fresh, $tides->get('d')->state);
    }

    public function testLeavesTheServiceAloneForAsLongAsItAsks(): void
    {
        $service = new Scripted(fn (int $n) => $n === 1 ? throw new Unavailable('too many', 150) : 'tide');
        $tides = $this->tides($service, retryMs: 10);
        $tides->get('dover');

        $this->assertSame('the service gets a pause', $tides->get('calais')->why);
        usleep(170_000);
        $this->assertSame(State::Fresh, $tides->get('dover')->state);
    }

    public function testNoSecondEverHoldsMoreRequestsThanAllowed(): void
    {
        $store = new Store($this->redis, $this->of, new Rules(perSecond: 5));
        // Being quiet first must not save anything up for later.
        $asked = [];
        $start = hrtime(true);
        for ($i = 0; hrtime(true) - $start < 2_300_000_000; $i++) {
            if ($store->look("port $i")->ticket > 0) {
                $asked[] = hrtime(true) / 1_000_000;
            }
            usleep(3_000);
        }
        $this->assertGreaterThanOrEqual(15, count($asked), 'The allowance must be usable in full');
        for ($i = 5; $i < count($asked); $i++) {
            $this->assertGreaterThanOrEqual(995, $asked[$i] - $asked[$i - 5]);
        }
    }

    public function testOneBadNameDoesNotUseUpTheAllowance(): void
    {
        $service = new Scripted(fn (int $n, string $name) => $name === 'bad' ? throw new Unavailable('error 500') : 'tide');
        $tides = $this->tides($service, retryMs: 1_000, freshMs: 60_000);
        for ($i = 0; $i < 10; $i++) {
            $tides->get('bad');
            $this->assertSame(State::Fresh, $tides->get("port $i")->state);
        }
        $this->assertSame(11, $service->asked);
        $this->assertSame('it failed a moment ago', $tides->get('bad')->why);
        usleep(1_010_000);
        $this->assertSame('error 500', $tides->get('bad')->why);
    }

    public function testALateSuccessDoesNotEndAPauseThatTheServiceWants(): void
    {
        $store = new Store($this->redis, $this->of, new Rules());
        $early = $store->look('dover')->ticket;
        $refused = $store->look('calais')->ticket;
        $store->fail('calais', $refused, 60_000);
        $store->keep('dover', $early, 'tide', 5);

        $this->assertSame('tide', $store->look('dover')->value);
        $this->assertSame('the service gets a pause', $store->look('ostend')->reason);
    }

    public function testNoPauseIsLongerThanWeAccept(): void
    {
        $store = new Store($this->redis, $this->of, new Rules(longestPauseMs: 80));
        $store->fail('dover', $store->look('dover')->ticket, 365 * 86_400_000);
        $this->assertSame('the service gets a pause', $store->look('calais')->reason);
        usleep(90_000);
        $this->assertGreaterThan(0, $store->look('calais')->ticket);
    }

    public function testNewValuesWinAlsoAfterRedisHasLostItsData(): void
    {
        $store = new Store($this->redis, $this->of, new Rules(freshMs: 20, perSecond: 100));
        for ($i = 0; $i < 10; $i++) {
            $store->look("port $i");
        }
        $early = $store->look('dover')->ticket;
        $this->redis->del($this->redis->keys('{' . $this->of . '}*'));
        $store->keep('dover', $early, 'old', 5);
        usleep(30_000);

        $this->assertTrue($store->keep('dover', $store->look('dover')->ticket, 'new', 5));
    }

    public function testAValueThatArrivedIsShownEvenIfItCannotBeKept(): void
    {
        $redis = new \Redis();
        $redis->connect((string) getenv('REDIS_HOST'), (int) getenv('REDIS_PORT'), 1, null, 0, 0.1);
        $service = new Scripted(function (): string {
            $this->redis->rawCommand('CLIENT', 'PAUSE', '300', 'ALL');

            return 'tide';
        });
        $answer = (new BorrowedData($redis, $this->of, $service, new Rules()))->get('dover');

        $this->assertSame([State::Fresh, 'tide'], $this->said($answer));
        $this->assertStringStartsWith('not kept: ', $answer->why);
    }

    public function testADefectInTheServiceClassIsLoudButBlocksNobody(): void
    {
        $service = new Scripted(fn (int $n) => $n === 1 ? throw new \LogicException('defect') : 'tide');
        $tides = $this->tides($service, retryMs: 1);
        try {
            $tides->get('dover');
            $this->fail('A defect must not be hidden');
        } catch (\LogicException) {
        }
        usleep(5_000);
        $this->assertSame([State::Fresh, 'tide'], $this->said($tides->get('dover')));
    }

    /** Found in a review: the late answer for one name was taken for the answer to the next one. */
    #[TestWith([0])]
    #[TestWith([1])]
    public function testALateAnswerOfRedisIsNeverShownForAnotherName(int $database): void
    {
        $redis = new \Redis();
        $redis->connect((string) getenv('REDIS_HOST'), (int) getenv('REDIS_PORT'), 1, null, 0, 0.2);
        $redis->select($database);
        $tides = new BorrowedData($redis, $this->of, new Scripted(fn (int $n, string $name) => "tide of $name"), new Rules());
        $tides->get('dover');
        $tides->get('calais');
        $this->redis->rawCommand('CLIENT', 'PAUSE', '600', 'ALL');
        for ($i = 0; $i < 2; $i++) {
            $this->assertStringStartsWith('no store: ', $tides->get('dover')->why);
        }
        usleep(700_000);
        foreach (['calais', 'dover', 'calais'] as $name) {
            $this->assertSame([State::Fresh, "tide of $name"], $this->said($tides->get($name)));
        }
        $this->assertSame($database, $redis->getDbNum());
        $redis->del($redis->keys('{' . $this->of . '}*'));
    }

    public function testAnAnswerToTheQuestionOfOtherCodeIsRefused(): void
    {
        $redis = new \Redis();
        $redis->connect((string) getenv('REDIS_HOST'), (int) getenv('REDIS_PORT'), 1, null, 0, 0.1);
        $tides = new BorrowedData($redis, $this->of, new Scripted(fn (int $n, string $name) => "tide of $name"), new Rules());
        $tides->get('dover');
        // Other code on the same connection gives up waiting and goes on. Its answer has the form of a real one.
        $this->redis->rawCommand('CLIENT', 'PAUSE', '300', 'ALL');
        try {
            $redis->eval("return {'somebody', {1, 0, 'a value of other code', 5, '0', '', ''}}");
            $this->fail('Redis had to be silent');
        } catch (\RedisException) {
        }
        usleep(400_000);
        $this->assertSame('no store: the answer belongs to another question', $tides->get('dover')->why);
        $this->assertSame([State::Fresh, 'tide of dover'], $this->said($tides->get('dover')));
    }

    public function testAPersistentConnectionLeftInAnotherDatabaseIsNoProblem(): void
    {
        $page = function (int $database): string {
            $redis = new \Redis();
            $redis->pconnect((string) getenv('REDIS_HOST'), (int) getenv('REDIS_PORT'), 1);
            if ($database > 0) {
                $redis->select($database);
            }

            return (string) (new BorrowedData($redis, $this->of, new Scripted(fn () => "from $database"), new Rules()))->get('dover')->value;
        };
        // The second page gets the connection of the first one, and phpredis does not choose database 0 for it.
        $this->assertSame(['from 1', 'from 0', 'from 1', 'from 0'], [$page(1), $page(0), $page(1), $page(0)]);
        $this->redis->rawCommand('SELECT', '1');
        $this->redis->del($this->redis->keys('{' . $this->of . '}*'));
        $this->redis->rawCommand('SELECT', '0');
    }

    /** The library closes the connection after a timeout. phpredis 5 then continued in database 0 without saying so. */
    public function testTheOwnerStaysInTheSameDatabaseAfterATimeout(): void
    {
        $redis = new \Redis();
        $redis->connect((string) getenv('REDIS_HOST'), (int) getenv('REDIS_PORT'), 1, null, 0, 0.1);
        $redis->select(2);
        $tides = new BorrowedData($redis, $this->of, new Scripted(fn () => 'tide'), new Rules());
        $tides->get('dover');
        $this->redis->rawCommand('CLIENT', 'PAUSE', '300', 'ALL');
        $this->assertStringStartsWith('no store: ', $tides->get('dover')->why);
        usleep(400_000);
        // Other code of the page writes on the same connection, before the library is used again.
        $redis->set("{{$this->of}}:owner", 'x');
        $this->redis->rawCommand('SELECT', '2');
        $this->assertSame(1, $this->redis->exists("{{$this->of}}:owner"));
        $this->redis->del($this->redis->keys('{' . $this->of . '}*'));
        $this->redis->rawCommand('SELECT', '0');
    }

    public function testNothingIsReadWhenTheDatabaseIsUnknown(): void
    {
        $redis = new class extends \Redis {
            public function getDBNum(): int
            {
                throw new \RedisException('gone');
            }
        };
        $redis->connect((string) getenv('REDIS_HOST'), (int) getenv('REDIS_PORT'), 1);
        $service = new Scripted(fn () => 'tide');

        $answer = (new BorrowedData($redis, $this->of, $service, new Rules()))->get('dover');

        $this->assertSame('no store: gone', $answer->why);
        $this->assertSame(0, $service->asked);
    }

    public function testASilentRedisDoesNotHoldThePageLongerThanItsTimeout(): void
    {
        $redis = new \Redis();
        $redis->connect((string) getenv('REDIS_HOST'), (int) getenv('REDIS_PORT'), 1, null, 0, 0.2);
        $tides = new BorrowedData($redis, $this->of, new Scripted(fn () => 'tide'), new Rules());
        $tides->get('dover');
        $this->redis->rawCommand('CLIENT', 'PAUSE', '600', 'ALL');
        $start = hrtime(true);
        $answer = $tides->get('dover');

        $this->assertLessThan(500, (hrtime(true) - $start) / 1_000_000);
        $this->assertSame(State::Unknown, $answer->state);
        usleep(650_000);
        $this->assertSame([State::Fresh, 'tide'], $this->said($tides->get('dover')), 'The connection must work again');
    }

    public function testWorksWithTheOptionsOfOtherApplications(): void
    {
        $redis = self::connect();
        $redis->setOption(\Redis::OPT_PREFIX, 'app:');
        $redis->setOption(\Redis::OPT_SERIALIZER, \Redis::SERIALIZER_PHP);
        $tides = new BorrowedData($redis, $this->of, new Scripted(fn () => '{"high":1}'), new Rules());
        $tides->get('dover');

        $this->assertSame('{"high":1}', $tides->get('dover')->value);
        $this->assertCount(1, $this->redis->keys('app:{' . $this->of . '}:entry:dover'));
        $this->redis->del($this->redis->keys('app:{' . $this->of . '}*'));
    }

    public function testTellsAboutEveryRequestAndAboutTheService(): void
    {
        $told = [];
        $service = new Scripted(fn (int $n) => $n === 1 ? 'tide' : throw new Unavailable('error 503', 60_000));
        $tides = new BorrowedData($this->redis, $this->of, $service, new Rules(), function (Asked $asked) use (&$told): void {
            $told[] = [$asked->name, $asked->error];
        });
        $tides->get('dover');
        $this->assertEquals(new Health(0, 0, 1), $tides->health());
        $tides->get('calais');
        $tides->get('dover');

        $this->assertSame([['dover', null], ['calais', 'error 503']], $told);
        $health = $tides->health();
        $this->assertSame(1, $health->failuresInARow);
        $this->assertGreaterThan(59_000, $health->pausedForMs);
    }

    public function testAllVisitorsShareOneAllowance(): void
    {
        $service = new Scripted(fn () => 'tide');
        $states = [];
        for ($i = 0; $i < 8; $i++) {
            $states[] = $this->tides($service, perSecond: 5)->get("port $i")->why;
        }
        $this->assertSame(5, $service->asked);
        $this->assertSame('the allowance is used up', $states[7]);
    }

    public function testALateAnswerDoesNotReplaceANewerOne(): void
    {
        $store = new Store($this->redis, $this->of, new Rules(leaseMs: 30));
        $slow = $store->look('dover')->ticket;
        usleep(40_000);
        $quick = $store->look('dover')->ticket;
        $this->assertGreaterThan($slow, $quick);

        $this->assertTrue($store->keep('dover', $quick, 'new', 5));
        $this->assertFalse($store->keep('dover', $slow, 'old', 80));
        $this->assertSame('new', $store->look('dover')->value);
    }

    public function testALateFailureDoesNotTakeTheTicketOfSomebodyElse(): void
    {
        $store = new Store($this->redis, $this->of, new Rules(leaseMs: 200));
        $slow = $store->look('dover')->ticket;
        usleep(210_000);
        $store->look('dover');
        $store->fail('dover', $slow, null);

        $this->assertSame('somebody is asking', $store->look('dover')->reason);
    }

    public function testTheAgeCountsFromTheQuestion(): void
    {
        $tides = $this->tides(new Scripted(function () {
            usleep(80_000);

            return 'tide';
        }));
        $tides->get('dover');

        $this->assertGreaterThanOrEqual(80, $tides->get('dover')->ageMs);
    }

    public function testWithoutTheStoreThePageStillGetsAnAnswer(): void
    {
        $service = new Scripted(fn () => 'tide');
        // A server that was there and is gone. An object without connect() is no replacement: phpredis 6 connects it to
        // port 6379 by itself, and then the test depends on what runs there.
        $server = stream_socket_server('tcp://127.0.0.1:0') ?: $this->fail('No free port');
        $gone = new \Redis();
        $gone->connect('127.0.0.1', (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1), 0.5);
        fclose($server);
        // Older versions of phpredis also give a notice about the broken connection.
        $answer = @(new BorrowedData($gone, $this->of, $service, new Rules()))->get('dover');

        $this->assertSame(State::Unknown, $answer->state);
        $this->assertStringStartsWith('no store: ', $answer->why);
        $this->assertSame(0, $service->asked);
    }

    public function testWaitingDoesNotSpoilTheConnection(): void
    {
        $store = new Store($this->redis, $this->of, new Rules());
        foreach ([0.0, 0.05, 30.0] as $timeout) {
            if ($timeout > 0) {
                $this->redis->setOption(\Redis::OPT_READ_TIMEOUT, $timeout);
            }
            $start = hrtime(true);
            $this->assertFalse($store->waitForBell('dover', '0-0', 100));
            $waited = (hrtime(true) - $start) / 1_000_000;
            $this->assertGreaterThanOrEqual(100, $waited);
            // Redis looks for expired waits only about ten times a second.
            $this->assertLessThan(400, $waited);
            $this->assertEquals($timeout, $this->redis->getOption(\Redis::OPT_READ_TIMEOUT));
            $store->look('dover');
        }
    }

    /** @return array{State, ?string} */
    private function said(\BorrowedData\Answer $answer): array
    {
        return [$answer->state, $answer->value];
    }

    private function tides(Scripted $service, int ...$rules): BorrowedData
    {
        return new BorrowedData($this->redis, $this->of, $service, new Rules(...$rules + ['perSecond' => 100]));
    }
}
