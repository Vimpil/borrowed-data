# What visitors see, and what the service sees

Measured on 25 December 2026 with `experiments/measure.php`. PHP 8.3.6 with PHP-FPM, nginx 1.24, Redis 7.0.15, k6 1.4.2, symfony/cache 7.4.27, illuminate/cache 13.49. One virtual machine with four processor cores.

- **The website:** nginx and PHP-FPM with 20 processes. `/dover` and four other pages show data of the outside service. `/about` needs nothing from anybody.
- **The visitors:** k6 sends 100 visitors per second to the five pages and 20 per second to `/about`, for twelve seconds. **They arrive at this rate even if the website does not answer.** A visitor leaves after five seconds.
- **The service:** a real HTTP server with 150 processes of its own, so it answers every request on its own and never makes one wait for another. It is well while each page is opened once. Then the trouble begins, and with it the measurement. All ways give up on the service after two seconds.
- A value counts as fresh for five seconds.
- Each measurement has its own nginx, PHP-FPM, Redis and service. Three measurements run at the same time, never two of the same way. The processor was busy 22% of the time (9% to 51%), so it was never the limit.
- Each number is the middle of three runs in different order. If the runs differ, the smallest and the largest value follow.

The six ways, all in [`experiments/ways.php`](../experiments/ways.php):

| Way | What it is |
|---|---|
| No cache | Every page asks the service |
| Simple cache | Redis, five seconds, then ask again |
| Simple cache and backup | The same, and a second copy for an hour that is shown when the service fails |
| Symfony Cache | `RedisAdapter` with its standard settings |
| Laravel `Cache::flexible` | `[5, 3600]`: fresh for five seconds, then shown for up to an hour while one process asks again after the response. Used without the rest of the framework |
| This library | `freshMs: 5_000`, `keepMs` one hour, at most 5 requests per second, a pause of two seconds after three failures |

"Without data" counts visitors who saw a page without data, got an error page or gave up waiting. The age is read from the answer of the service itself, not from the code under test.

### All is well (answers after 0.3 s)

| | Visitors without data | Visitors of "about" who gave up | Half of the pages within | 95% within | Oldest data shown | Requests to the service in 12 s |
|---|---:|---:|---:|---:|---:|---:|
| No cache | 22% (22% to 23%) | 18% (18% to 19%) | 3,324 ms (3,322 ms to 3,357 ms) | 5,001 ms | 0.3 s | 1,133 (1,133 to 1,135) |
| Simple cache | 0% | 0% | 1 ms | 303 ms | 5.3 s | 69 (69 to 70) |
| Simple cache and backup | 0% | 0% | 1 ms | 303 ms | 5.3 s | 69 (69 to 70) |
| Symfony Cache | 0% | 0% | 1 ms | 4 ms (4 ms to 102 ms) | 4.3 s | 15 (15 to 16) |
| Laravel `Cache::flexible` | 0% | 0% | 2 ms | 3 ms | 5.4 s (5.4 s to 5.6 s) | 10 |
| This library | 0% | 0% | 1 ms | 2 ms | 5.3 s | 10 |

### Slow (1.5 s)

| | Visitors without data | Visitors of "about" who gave up | Half of the pages within | 95% within | Oldest data shown | Requests to the service in 12 s |
|---|---:|---:|---:|---:|---:|---:|
| No cache | 95% | 93% | 5,000 ms | 5,001 ms | 1.5 s | 220 |
| Simple cache | 0% | 0% | 1 ms | 1,930 ms (1,912 ms to 1,959 ms) | 6.5 s | 76 (74 to 80) |
| Simple cache and backup | 0% | 0% | 1 ms | 1,910 ms (1,890 ms to 1,953 ms) | 6.5 s | 74 (72 to 78) |
| Symfony Cache | 19% (3% to 41%) | 15% (0% to 38%) | 2,879 ms (2,411 ms to 4,104 ms) | 5,001 ms (4,425 ms to 5,001 ms) | 4.3 s | 42 (35 to 43) |
| Laravel `Cache::flexible` | 0% | 0% | 2 ms | 3 ms (3 ms to 4 ms) | 7.5 s | 10 |
| This library | 0% | 0% | 1 ms | 2 ms | 6.5 s | 10 |

### Broken (error 500 at once)

| | Visitors without data | Visitors of "about" who gave up | Half of the pages within | 95% within | Oldest data shown | Requests to the service in 12 s |
|---|---:|---:|---:|---:|---:|---:|
| No cache | 100% | 0% | 2 ms | 3 ms | - | 1,201 |
| Simple cache | 65% | 0% | 2 ms | 3 ms | 5.3 s | 780 (778 to 781) |
| Simple cache and backup | 0% | 0% | 2 ms | 3 ms | 13.7 s | 783 (779 to 785) |
| Symfony Cache | 74% (74% to 76%) | 0% | 2 ms | 3 ms | 4.3 s | 893 (891 to 913) |
| Laravel `Cache::flexible` | 0% | 0% | 2 ms | 3 ms | 13.7 s | 830 (811 to 840) |
| This library | 0% | 0% | 1 ms (1 ms to 2 ms) | 2 ms | 13.7 s (13.7 s to 13.8 s) | 7 |

### Silent (no answer)

| | Visitors without data | Visitors of "about" who gave up | Half of the pages within | 95% within | Oldest data shown | Requests to the service in 12 s |
|---|---:|---:|---:|---:|---:|---:|
| No cache | 100% | 95% | 5,000 ms | 5,001 ms | - | 160 |
| Simple cache | 67% (66% to 67%) | 61% | 5,000 ms | 5,001 ms | 5.3 s | 140 |
| Simple cache and backup | 63% | 61% | 5,000 ms | 5,001 ms | 9.9 s (9.9 s to 10.0 s) | 140 |
| Symfony Cache | 76% (76% to 77%) | 73% (73% to 75%) | 5,000 ms | 5,001 ms | 4.3 s (4.2 s to 4.3 s) | 36 (34 to 36) |
| Laravel `Cache::flexible` | 0% | 0% | 2 ms | 3 ms | 13.8 s (13.7 s to 13.8 s) | 22 (21 to 24) |
| This library | 0% | 0% | 1 ms | 2 ms | 13.8 s (13.7 s to 13.9 s) | 6 |

### Limited (5 requests per second, then error 429)

| | Visitors without data | Visitors of "about" who gave up | Half of the pages within | 95% within | Oldest data shown | Requests to the service in 12 s |
|---|---:|---:|---:|---:|---:|---:|
| No cache | 95% | 0% | 2 ms (2 ms to 3 ms) | 302 ms | 0.3 s | 1,201 (1,200 to 1,201) |
| Simple cache | 8% (7% to 9%) | 0% | 1 ms | 3 ms (3 ms to 4 ms) | 5.3 s | 131 (116 to 138) |
| Simple cache and backup | 0% | 0% | 1 ms | 4 ms (3 ms to 4 ms) | 6.3 s (6.2 s to 6.3 s) | 135 (89 to 145) |
| Symfony Cache | 0% | 0% | 1 ms (1 ms to 2 ms) | 4 ms (3 ms to 102 ms) | 4.3 s | 15 (14 to 15) |
| Laravel `Cache::flexible` | 0% | 0% | 2 ms | 3 ms | 5.5 s (5.4 s to 5.6 s) | 10 |
| This library | 0% | 0% | 1 ms | 2 ms (2 ms to 3 ms) | 5.4 s (5.3 s to 5.4 s) | 10 |

### Slow, and nothing is known yet

| | Visitors without data | Visitors of "about" who gave up | Half of the pages within | 95% within | Oldest data shown | Requests to the service in 12 s |
|---|---:|---:|---:|---:|---:|---:|
| No cache | 95% | 93% | 5,000 ms | 5,001 ms | 1.5 s | 220 |
| Simple cache | 0% | 0% | 1 ms | 1,891 ms (1,889 ms to 1,905 ms) | 6.5 s | 66 (65 to 66) |
| Simple cache and backup | 0% | 0% | 1 ms | 1,534 ms (1,248 ms to 1,554 ms) | 6.5 s | 61 (44 to 63) |
| Symfony Cache | 56% (55% to 87%) | 54% (51% to 85%) | 5,000 ms | 5,001 ms | 3.1 s (3.1 s to 3.2 s) | 54 (52 to 54) |
| Laravel `Cache::flexible` | 0% | 0% | 2 ms (2 ms to 3 ms) | 1,086 ms (1,018 ms to 1,091 ms) | 8.0 s (7.8 s to 8.0 s) | 25 (25 to 30) |
| This library | 1% | 0% | 1 ms (1 ms to 2 ms) | 972 ms (954 ms to 974 ms) | 6.5 s | 15 |

## Reading it

- **The visitor who waits is not the main problem. The process that waits is.** With a silent service, each page that asks holds one of the 20 processes for two seconds. A few seconds later all of them wait, and even `/about` does not answer any more. An error page would have been harmless in comparison. A cache that lets visitors ask when a value ends does not prevent this, and a backup copy does not either, because it is only used after the two seconds.
- **Two ways keep the website alive in every situation: Laravel's `Cache::flexible` and this library.** Both show the old value and ask after the page is sent. For the visitors there is no real difference between them. When nothing is known yet, Laravel is even better: its visitors wait for the slow service, while this library gives up after `patienceMs`, here one second.
- **The difference is what the service sees.** When it is broken, Laravel asks again after almost every page, because its lock only prevents two requests at the same moment. This library leaves the name alone for a while after a failure and then gives the whole service a pause. It also sticks to one allowance for all names. This matters if the service counts your requests, sends a bill, or needs quiet to recover.
- **The other difference is what the page knows.** `Cache::flexible` returns a value. This library also says how old it is, whether the service has nothing, or whether nobody could ask.
- **The price of both:** old data, here up to 14 seconds, and in a longer failure as old as you allow.

- **A weak point of this library:** when nothing is known and the *first* request for a name fails, nobody asks for that name for two seconds (`retryMs`), and visitors see "unknown" for that time. An earlier measurement met this by accident: about 100 of 1,200 visitors instead of 15. The table does not show it, because here the first requests succeed.

## Is the comparison fair?

- **The scenario was written by the author of the library,** and it shows the situation that the library is made for.
- **A lifetime of five seconds is short.** It makes a short measurement possible, but it is hard on every way that lets visitors wait at the end of a lifetime, and especially on Symfony Cache with a slow service: its early renewal by chance starts earlier, the longer the last request took. With a lifetime of an hour, the same trouble would hit rarely, but in the same way.
- **100 visitors per second on 20 processes are a lot for this website.** Without a cache it is too much even on a good day: 100 pages of 0.3 seconds need 30 processes. With fewer visitors the breakdown comes later or not at all.
- Symfony Cache can also renew values in a background worker, and both frameworks can be combined with a circuit breaker. That was not measured.
- **A second load generator gives the same picture.** Nine of the most important cases were repeated once with a small program in Python instead of k6. The shares differed by at most two percentage points, the numbers of requests by at most one in a small count and two in a hundred in a large one. That program is not part of the repository.
- k6, the website and the service share one machine. Differences of a few milliseconds mean nothing here. That includes the milliseconds between Laravel and this library, because `Cache::flexible` ran outside its framework.

## What changed since the first version of this measurement

The first version was replaced as a whole, because it had three weaknesses:

- Its visitors waited for the answer before they came back. So a slow way served fewer pages, and its failures counted less than they should.
- It ran on the command line, without a limited number of processes. The breakdown of the whole website was invisible.
- The two strongest alternatives, a backup copy and `Cache::flexible`, were missing. The first text said that only this library shows data while the service is broken. That was true for the four ways measured, and misleading.

**The second version was discarded too.** Its service ran on PHP's built-in server, which now and then gives two requests to the same worker, so one of them took three seconds instead of 1.5. This was noticed because one run did not fit the others. The service also stayed silent for 30 seconds, so its processes ran out and further requests were not counted. The numbers above come from the third version.

## Repeat it

You need nginx, PHP-FPM, redis-server and [k6](https://k6.io/). Nothing has to be configured or running: every measurement starts its own copies on free ports. One run takes about six minutes.

```bash
php experiments/measure.php 1 > experiments/results/run-1.jsonl
```

```bash
php experiments/table.php
```

One single measurement:

```bash
php experiments/measure.php silent/symfony
```
