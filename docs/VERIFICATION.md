# What was checked

Last local run: 26 December 2026, PHP 8.3.6 with phpredis 6.0.0 built from source, and PHP 8.4 and 8.5 with phpredis 6.3.0. Redis 7.0.15, Linux. The measurement is from 25 December, with PHP 8.3 and an older version of `src/Store.php`. What has changed since only runs after an error of Redis, and Redis was healthy in the measurement.

| Check | Result |
|---|---|
| `composer test` | 44 tests, 172 assertions, with a real Redis, a real HTTP server and, for the crowd, up to 30 real processes |
| `composer analyse` | PHPStan level 8, no errors, also for tests and experiments |
| `composer sabotage` | 38 of 38 deliberate defects noticed, one run at a time on each Redis server |
| Measurement | 6 situations, 6 ways, 3 runs each, with nginx, PHP-FPM and k6: [RESULTS.md](RESULTS.md) |
| A second load generator instead of k6 | 9 cases repeated, same result |
| `fastcgi_finish_request()` | Part of the measurement: the page is sent before the service is asked |
| Example page | Tried by hand with a service that was well, silent and broken. With a silent service and an old value, the page came after 2 ms |

## Defects found in a review

The first version passed all its tests and was still wrong in these points. Each was shown with a small script first, then corrected, and has a test now.

| Defect | Shown by |
|---|---|
| With 5 requests per second allowed, 9 could start within one second | Counting the requests in every window of one second |
| A name that the service cannot answer was asked for on every page | 40 pages caused 80 requests instead of 41 |
| A late answer ended a pause that the service had asked for with `Retry-After` | Two requests under way, one refused |
| After Redis had lost its data, new values were refused until the numbers had caught up | Deleting the keys during a request |
| A value that had arrived was thrown away when Redis failed at that moment | A silent Redis |
| A very long number in `Retry-After` ended in a `TypeError` | `99999999999999999999` |
| **A page could show the value of another name.** When Redis answered later than the timeout of the connection, phpredis kept the connection, and the late answer was taken for the answer to the next question. Asked for Calais, the library gave the tide of Dover. Now the connection is closed after an error | Stopping Redis for half a second, with a read timeout of 0.2 s |
| **The first repair of this was not enough.** On a persistent connection, a page could still get the value of another database, and on a shared connection the late answer to somebody else's command. Now every answer repeats the mark of its question, and every script chooses its database itself | Eight processes, four databases, ten names, Redis paused and connections cut all the time: 412 of about 55,000 answers were wrong with the first repair, none of about 350,000 now, with phpredis 5.3 and 6.3, normal and persistent connections, before version 6 was required |
| **Closing the connection moved other code to database 0.** With phpredis 5, a command after the library had hung up ran in the wrong database. phpredis 6.0 selects the database again, so it is required now | A review of the repair: a write on the same connection after a timeout |
| **The check with deliberate defects disturbed itself.** Four runs shared one Redis, and the tests pause the whole server, so an unnoticed defect could look noticed. Now one run uses one server (`SABOTAGE_REDIS_PORTS` for more) | A defect that was reported as noticed by an unrelated test |
| After a defect in the service class, everybody waited until the ticket expired | An exception of another type |

The measurement was replaced as well. Its weaknesses are listed in [RESULTS.md](RESULTS.md#what-changed-since-the-first-version-of-this-measurement).

## Defects found on the way

- **Most waiting visitors went home without the value.** In the first version, 20 of 30 processes got `unknown` although the value had arrived. After waiting, the library restored the read timeout of the connection to 0, and phpredis takes 0 for "give up at once" when it is set later, although it means "no limit" when it is set at the start. Tests with one process did not see it, the test with 30 processes did. Corrected, with a test of its own.
- **Two comparisons were unfair to Symfony Cache.** First with a lifetime of one second and, on the command line, without its lock. Later, in the measurement with PHP-FPM, two Symfony measurements ran at the same time and blocked each other, because its lock uses files in the vendor directory. Now no way runs twice at the same time.
- **One run that did not fit.** In one of three runs, 188 visitors of this library saw no data instead of 15. The library had behaved as intended: one of the first five requests had really timed out. The cause was the test service, see [RESULTS.md](RESULTS.md#what-changed-since-the-first-version-of-this-measurement). It was corrected, and everything was measured again.
- **The example made its visitor wait.** The page had an old value, but arrived only after the two seconds of the silent service: PHP held back the first 4 KB although `flush()` was called. Only trying the example showed it. Corrected in the example, and described in the README.
- **A test that proved too little.** When the signal for a new value was removed on purpose, no test failed, because everybody still got the value at the end of their patience. The test now also checks the time.

## Not checked

- GitHub's own machines. The steps of the GitHub Actions workflow were run in containers with the program `act`, for PHP 8.3, 8.4 and 8.5. The workflow has not run on GitHub itself.
- Redis cluster, a failover, a Redis under heavy load.
- Real traffic. Nobody uses this in production.
