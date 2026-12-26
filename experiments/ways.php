<?php

declare(strict_types=1);

/*
 * Six ways to get the same data. Each is a function that returns the text of the service or null.
 * All use the same HTTP client with a timeout of 2 seconds and call a value fresh for 5 seconds.
 */

use BorrowedData\BorrowedData;
use BorrowedData\HttpService;
use BorrowedData\Rules;
use BorrowedData\Unavailable;
use Illuminate\Cache\RedisStore;
use Illuminate\Cache\Repository;
use Illuminate\Container\Container;
use Illuminate\Redis\RedisManager;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Contracts\Cache\ItemInterface;

/** @return array{\Closure(string): ?string, \Closure(): void} the question, and what happens after the page is sent */
return static function (string $way, string $url, string $host, int $port): array {
    $service = new HttpService($url);
    $nothing = static function (): void {
    };
    $redis = new Redis();
    $redis->connect($host, $port);
    // Shows null instead of an error page. Any other exception is a defect of the experiment and stays loud.
    $orNull = static fn (Closure $get): Closure => static function (string $name) use ($get): ?string {
        try {
            return $get($name);
        } catch (Unavailable) {
            return null;
        }
    };

    if ($way === 'direct') {
        return [$orNull($service->ask(...)), $nothing];
    }

    if ($way === 'cache') {
        // What most applications do first.
        return [$orNull(static function (string $name) use ($service, $redis): ?string {
            $cached = $redis->get("cache:$name");
            if (is_string($cached)) {
                return $cached;
            }
            $value = $service->ask($name);
            $redis->set("cache:$name", (string) $value, ['ex' => 5]);

            return $value;
        }), $nothing];
    }

    if ($way === 'backup') {
        // The same with three more lines: a second copy that lives for an hour, for the case that the service fails.
        return [$orNull(static function (string $name) use ($service, $redis): ?string {
            $cached = $redis->get("cache:$name");
            if (is_string($cached)) {
                return $cached;
            }
            try {
                $value = $service->ask($name);
            } catch (Unavailable $e) {
                $backup = $redis->get("backup:$name");

                return is_string($backup) ? $backup : throw $e;
            }
            $redis->set("cache:$name", (string) $value, ['ex' => 5]);
            $redis->set("backup:$name", (string) $value, ['ex' => 3_600]);

            return $value;
        }), $nothing];
    }

    if ($way === 'symfony') {
        // Symfony Cache with its standard settings: early renewal by chance, and a lock for the processes of one machine.
        $cache = new RedisAdapter($redis, 'symfony');

        return [$orNull(static fn (string $name): ?string => $cache->get($name, static function (ItemInterface $item) use ($service, $name): ?string {
            $item->expiresAfter(5);

            return $service->ask($name);
        })), $nothing];
    }

    if ($way === 'laravel') {
        // Cache::flexible without the framework around it: fresh for 5 seconds, shown for an hour.
        $app = Container::getInstance();
        $app->singleton(DeferredCallbackCollection::class);
        require_once __DIR__ . '/laravel.php';
        /** @phpstan-ignore argument.type (RedisManager only passes the application on) */
        $connections = new RedisManager($app, 'phpredis', ['options' => [], 'default' => ['host' => $host, 'port' => $port, 'database' => 0]]);
        $cache = new Repository(new RedisStore($connections));

        return [
            $orNull(static fn (string $name): ?string => $cache->flexible($name, [5, 3_600], static fn (): ?string => $service->ask($name))),
            static function () use ($app): void {
                // Laravel does this after the response, and reports exceptions instead of showing them.
                $later = $app->make(DeferredCallbackCollection::class);
                if (count($later) > 0) {
                    try {
                        ($later->first())();
                    } catch (Unavailable) {
                    }
                }
            },
        ];
    }

    $data = new BorrowedData($redis, 'ways', $service, new Rules(
        freshMs: 5_000, keepMs: 3_600_000, patienceMs: 1_000, leaseMs: 2_500, perSecond: 5, failuresInARow: 3, pauseMs: 2_000,
    ));

    return [static fn (string $name): ?string => $data->get($name)->value, $data->refresh(...)];
};
