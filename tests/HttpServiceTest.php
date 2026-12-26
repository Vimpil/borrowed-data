<?php

declare(strict_types=1);

namespace BorrowedData\Tests;

use BorrowedData\HttpService;
use BorrowedData\Unavailable;
use PHPUnit\Framework\TestCase;

/** Against a real server on this machine, the same that the experiment uses. */
final class HttpServiceTest extends TestCase
{
    private static string $files;

    private static string $url;

    /** @var resource */
    private static $server;

    public static function setUpBeforeClass(): void
    {
        self::$files = sys_get_temp_dir() . '/service-' . bin2hex(random_bytes(4));
        mkdir(self::$files);
        $free = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($free);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($free, false), ':'), 1);
        fclose($free);
        self::$url = "http://127.0.0.1:$port/ports/{name}";
        $server = proc_open(
            ['php', '-S', "127.0.0.1:$port", dirname(__DIR__) . '/experiments/service.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['SERVICE_FILES' => self::$files] + getenv(),
        );
        self::assertIsResource($server);
        self::$server = $server;
        for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
            usleep(50_000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        proc_terminate(self::$server);
        array_map(unlink(...), glob(self::$files . '/*') ?: []);
        rmdir(self::$files);
    }

    public function testReadsAnAnswer(): void
    {
        $this->mood('well');
        $this->assertStringContainsString('"port":"port of dover"', (string) (new HttpService(self::$url))->ask('port of dover'));
        $this->assertNull((new HttpService(self::$url))->ask('atlantis'));
    }

    public function testAnErrorIsNotAnAnswer(): void
    {
        $this->mood('broken');
        $this->expectExceptionObject(new Unavailable('The service answered 500'));
        (new HttpService(self::$url))->ask('dover');
    }

    public function testGivesUpInTime(): void
    {
        $this->mood('slow');
        $start = hrtime(true);
        try {
            (new HttpService(self::$url, timeoutMs: 200))->ask('dover');
            $this->fail('There cannot be an answer after 200 ms');
        } catch (Unavailable $e) {
            $this->assertNull($e->waitMs);
        }
        $this->assertLessThan(600, (hrtime(true) - $start) / 1_000_000);
    }

    public function testReadsHowLongToWait(): void
    {
        $this->mood('limited');
        $wait = null;
        // One second allows five requests. Eleven cannot fit into two.
        for ($i = 0; $i < 11 && $wait === null; $i++) {
            try {
                (new HttpService(self::$url, timeoutMs: 1))->ask('dover');
            } catch (Unavailable) {
            }
            file_put_contents(self::$files . '/second-' . time(), '5');
            try {
                (new HttpService(self::$url))->ask('dover');
            } catch (Unavailable $e) {
                $wait = $e->waitMs;
            }
        }
        $this->assertSame(1_000, $wait);
    }

    public function testUnderstandsADateToo(): void
    {
        $this->assertSame(120_000, HttpService::milliseconds('120'));
        $this->assertEqualsWithDelta(60_000, HttpService::milliseconds(gmdate('D, d M Y H:i:s', time() + 60) . ' GMT'), 1_000);
        $this->assertSame(0, HttpService::milliseconds('Fri, 31 Dec 1999 23:59:59 GMT'));
        $this->assertNull(HttpService::milliseconds('soon'));
        $this->assertGreaterThan(86_400_000, HttpService::milliseconds('99999999999999999999'));
    }

    public function testAPageOfTheWrongKindIsNotAnAnswer(): void
    {
        $this->mood('nonsense');
        $this->assertSame('<h1>Welcome to our new website</h1>', (new HttpService(self::$url))->ask('dover'));

        $this->expectExceptionObject(new Unavailable('The service answered 200, but not with what we asked for'));
        (new HttpService(self::$url, accept: json_validate(...)))->ask('dover');
    }

    public function testAnEndlessAnswerIsCutOff(): void
    {
        $this->mood('endless');
        $before = memory_get_peak_usage();
        try {
            (new HttpService(self::$url, maxBytes: 100_000))->ask('dover');
            $this->fail('The answer never ends');
        } catch (Unavailable $e) {
            $this->assertSame('The answer is longer than 100000 bytes', $e->getMessage());
        }
        $this->assertLessThan(2_000_000, memory_get_peak_usage() - $before);
    }

    public function testSendsTheKeyOfTheApplication(): void
    {
        $this->mood('well');
        (new HttpService(self::$url, headers: ['X-Api-Key: harbour']))->ask('dover');
        $this->assertStringEndsWith("well dover harbour\n", (string) file_get_contents(self::$files . '/requests'));
    }

    public function testAsksOnlyOverHttp(): void
    {
        $this->expectException(Unavailable::class);
        $this->expectExceptionMessageMatches('/^Protocol/');
        (new HttpService('file:///etc/{name}'))->ask('hostname');
    }

    private function mood(string $mood): void
    {
        file_put_contents(self::$files . '/mood', $mood);
    }
}
