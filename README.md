# Borrowed data

[![tests](https://github.com/Vimpil/borrowed-data/actions/workflows/tests.yml/badge.svg)](https://github.com/Vimpil/borrowed-data/actions/workflows/tests.yml)

Your page shows data that belongs to somebody else: tide times, exchange rates, parcel positions. Their service takes a third of a second, allows five requests per second, and sometimes it is slow, broken or gone. **What do your visitors see then?**

This repository measures six answers to that question on a real web server, and contains the sixth one: a small PHP library for Redis.

> **Not used in production by anybody.** It is a demonstration with tests and measurements. For a real project, look at the [alternatives](#alternatives) first. One of them is just as good for your visitors.

## Result

nginx and 20 PHP processes, 120 visitors per second, twelve seconds of trouble. One visitor in six only wants the page "About us", which needs nothing from the service.

| | Service silent: pages without data | Service silent: "About us" not reached | Service broken: pages without data | Requests to the silent service | Requests to the broken service |
|---|---:|---:|---:|---:|---:|
| No cache | 100% | 95% | 100% | 160 | 1,201 |
| Simple cache | 67% | 61% | 65% | 140 | 780 |
| Simple cache and backup copy | 63% | 61% | 0% | 140 | 783 |
| Symfony Cache, standard settings | 76% | 73% | 74% | 36 | 893 |
| Laravel `Cache::flexible` | **0%** | **0%** | **0%** | 22 | 830 |
| This library | **0%** | **0%** | **0%** | **6** | **7** |

**The surprise:** when the service is silent, a missing data field is not the problem. The pages that wait for it occupy all PHP processes, and the *whole* website stops answering. A simple cache does not prevent that.

**What this library adds to Laravel's `Cache::flexible`:** nothing for the visitors. It protects the *service*, with one allowance and one pause for all names, and it tells the page how old a value is and why there is none. **The price of both** is old data, here up to 14 seconds.

Middle of three runs, in a situation that the author chose. All six situations, method and doubts: [docs/RESULTS.md](docs/RESULTS.md).

## How it works

```php
$tides = new BorrowedData($redis, 'tides', new HttpService('https://tides.example/ports/{name}'), new Rules(
    freshMs: 60_000,        // show a value this long without asking again
    keepMs: 86_400_000,     // show an old value this long when there is nothing better
    perSecond: 5,           // what the service allows, for all your servers together
));

$answer = $tides->get('dover');   // never throws because of the service
// ... send the page ...
$tides->refresh();                // now ask for what was old

$tides->health();                 // for a status page: pause, failures in a row, requests in the last second
```

`$answer->state` says what the page can tell its visitor:

| State | Meaning | Example |
|---|---|---|
| `Fresh` | Young enough | "High water at 14:20" |
| `Old` | The best we have | "High water at 14:20, from 9 o'clock" |
| `Absent` | The service has nothing under this name | "Unknown port" |
| `Unknown` | We could not find out | "Not available at the moment" |

What happens when many visitors come at once:

```mermaid
flowchart TD
    A[Visitor asks for a value] --> B{Known?}
    B -- fresh --> S[Show it]
    B -- old --> O[Show it] --> T{Ticket free?}
    T -- yes --> R[Ask the service after the page is sent]
    T -- no --> E[Done, somebody is asking]
    B -- no --> N{Ticket free?}
    N -- yes --> Q[Ask the service now]
    N -- no --> W[Wait for the visitor who asks, up to 1 s]
```

A ticket is only given when the service has no pause and the allowance of requests is not used up. Every ticket has a number, so a late answer cannot replace a newer one. Reasons and what was left out: [docs/DECISIONS.md](docs/DECISIONS.md).

Where the parts are:

```mermaid
flowchart LR
    P[Page] -- "get, refresh" --> B["BorrowedData<br>what the visitor sees"]
    B -- "look, keep, fail" --> S["Store<br>three Lua scripts:<br>who may ask, what is kept"]
    S --> R[(Redis)]
    B -- "ask, only with a ticket" --> H["HttpService<br>or your own Service"]
    H --> X[Outside service]
    B -. "Asked: name, time, error" .-> M[Your log or metrics]
```

## Try it

You need PHP 8.3 or newer with `curl` and `redis` (phpredis 6.0 or newer), Composer, and Docker for Redis. phpredis 5 is not supported, and Composer refuses it. That includes the package of Ubuntu 24.04, which is 5.3.7: there, install phpredis 6 with PECL. The reason is under "Security".

```bash
composer install
```

```bash
docker compose up -d --wait
```

The example is the website of a harbour office, with a service that you can break. In one terminal, start the invented service:

```bash
mkdir -p /tmp/service && PHP_CLI_SERVER_WORKERS=8 SERVICE_FILES=/tmp/service php -S 127.0.0.1:8099 experiments/service.php
```

In a second one, the website:

```bash
PHP_CLI_SERVER_WORKERS=8 php -S 127.0.0.1:8000 examples/harbour/index.php
```

In a third, ask for a page, then give the service a bad day. The example keeps a value fresh for ten seconds, so wait longer than that before you ask again:

```bash
curl http://127.0.0.1:8000/dover
```

```bash
echo -n broken > /tmp/service/mood
sleep 12
curl http://127.0.0.1:8000/dover
```

The second answer still has the tide time, and says how old it is. Other moods are `slow`, `silent`, `limited` and `well`. Ask for a port that nobody asked for before, for example `/calais`, to see what a visitor gets when there is no old value.

## Settings

All rules are arguments of [`Rules`](src/Rules.php), in milliseconds. Those that matter most:

| Rule | Default | How to choose it |
|---|---:|---|
| `freshMs` | 60,000 | How old a value may be before you ask again |
| `keepMs` | 86,400,000 | How old it may be when there is nothing better |
| `perSecond` | 10 | What your contract with the service allows, for all your servers together |
| `leaseMs` | 5,000 | Longer than the timeout of the request, or two visitors ask at the same time |
| `failuresInARow`, `pauseMs` | 3, 10,000 | When to leave the service alone, and for how long |

## Security

- Put the key of the service into `headers`, not into the address, because addresses end up in logs.
- What the service sends is somebody else's text. Escape it in the page. `maxBytes` limits its length, and redirects are not followed.
- Everybody who can write to your Redis can change what your pages show.
- **Give the library its own connection to Redis, with a short read timeout** (for example 0.2 s). The library never shows an answer that belongs to another question or another database, also on a shared or persistent connection. But when Redis is slow, the library closes the connection, so the next command on it, yours included, opens a new one. phpredis 6 returns to the database you had selected. **phpredis 5 does not: your next command would silently run in database 0.** That is why version 6 is required.
- A Redis user with limited rights also needs `SELECT`, because every script chooses its database itself.

## Limits

- **The first visitor of a new name has no old value.** When the service is down at that moment, the answer is `Unknown`. The library cannot invent data. After such a failure it waits two seconds (`retryMs`) before anybody asks again, also to protect the service.
- **It needs `refresh()`.** With PHP-FPM, call it after `fastcgi_finish_request()`. Elsewhere, empty PHP's output buffer first, as the example does. Otherwise the visitor waits after all. If you forget `refresh()`, old values stay old. The worker is busy until the service has answered.
- **`HttpService` accepts every body with status 200.** Some services send a web page there when they are in trouble. Give it a check, for example `accept: json_validate(...)`.
- **Only ask for names that you know.** Every unknown name uses up one request of the allowance and one key in Redis. Do not pass on what a visitor typed without a check.
- **One Redis.** When it is gone, every answer is `Unknown`. If Redis fails over to a copy, a ticket can be given twice.
- **Requests to different names run one after the other.** A page with 20 unknown names is slow. It would need parallel requests, which are not built.
- **The allowance counts requests that start.** It cannot see what other programs use with the same key.
- Values are text. No tags, no way to delete a value early.

**Worth doing next:** ask for several names at the same time, and test it with a Redis cluster and a failover.

## Tests

44 tests with a real Redis and a real HTTP server. For the crowd, up to 30 real processes start at the same moment. `composer sabotage` breaks the library in 38 ways, one after the other, and expects the tests to notice each one.

```bash
composer test
```

```bash
composer analyse
```

```bash
composer sabotage
```

What was checked and what was not: [docs/VERIFICATION.md](docs/VERIFICATION.md).

## Alternatives

- [Laravel `Cache::flexible`](https://laravel.com/docs/12.x/cache#swr) shows the old value and refreshes after the response. **In every measured situation its visitors were served as well as with this library.** If you use Laravel, start there.
- [Symfony Cache](https://symfony.com/doc/current/components/cache.html) renews values early by chance and has a lock for each server. A good default when the service is reliable. It is measured above with its standard settings.
- [Ganesha](https://packagist.org/packages/ackintosh/ganesha) is a circuit breaker for PHP. Together with Laravel or Symfony it does much of what this library does.
- [freshen-php](https://packagist.org/packages/vatvit/freshen-php) and [async-cache-php](https://packagist.org/packages/fyennyi/async-cache-php) solve parts of the same problem.

## Background

The harbour office and its data are synthetic, written for this project. For background, see [RFC 5861](https://www.rfc-editor.org/rfc/rfc5861) (stale content), [RFC 9110](https://www.rfc-editor.org/rfc/rfc9110#section-10.2.3) (`Retry-After`) and the [Redis documentation](https://redis.io/docs/latest/develop/data-types/streams/).

[MIT license](LICENSE)

## License

[MIT](LICENSE)
