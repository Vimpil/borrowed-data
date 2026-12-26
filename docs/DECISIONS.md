# Decisions

**Four answers instead of a value or an exception.** A page has to react differently to "the institute does not know this port" and "we could not ask". So `get()` returns `fresh`, `old`, `absent` or `unknown`, and never throws because of the service. The age is part of the answer, because only the page can say whether an hour is too old.

**Show the old value, ask after the page.** The visitor who finds an old value gets it at once and also gets a ticket. The request to the service happens in `refresh()`, after the page is sent. The idea is standard for HTTP caches: `stale-while-revalidate` and `stale-if-error` in [RFC 5861](https://www.rfc-editor.org/rfc/rfc5861).

**One request for each value, with a number.** Only one visitor gets a ticket. If that process dies, the ticket expires. But a process can also be slow instead of dead: it comes back after its ticket has expired and somebody else has already fetched a newer value. Tickets count upwards, and an answer with an older ticket is not kept. They start from the clock of Redis, so they stay in order even if Redis loses its data. A simple lock does not solve this.

**The value is as old as the question.** If the service takes two seconds, the answer describes the state of two seconds ago, or a later one. Counting from the question is the careful side.

**Waiting without asking again and again.** The first visitors of a new value have nothing to show, so they wait for the one who asks. A loop with `sleep` is either slow or busy. Here they wait on a Redis stream and are all woken by one entry. The stream position is read in the same script that refuses the ticket. So a value that arrives between the two steps is not missed.

**A failure wakes them too.** Otherwise everybody would wait the full time for nothing. They do not ask again themselves, because they have waited already.

**All decisions in Lua, with the clock of Redis.** Looking, taking the allowance and taking the ticket have to happen as one step. Web servers can have different clocks, Redis has one.

**One allowance for all visitors.** Services allow a number of requests for the whole customer, not for each server process. The first version used a token bucket that holds one second of requests and refills evenly. It looks right and is wrong: after a quiet moment the bucket is full, and while it is emptied it refills, so with 5 per second allowed, 9 requests could start within one second. Now Redis keeps the times of the last requests, and a new one may start when the one five places back is a second old. That is exact for every second, and costs a list with as many entries as the allowance.

**A failed name rests before it is asked for again.** Without this, one name that the service cannot answer uses up a request on every page and in the end the allowance of all others.

**One pause for all visitors.** After three failures in a row nobody asks for a while. After the pause one visitor tries, the others see what is known. Only an answer to a request that began after the pause can end it: a late answer from before says nothing about the service now. If the service sends `Retry-After` ([RFC 9110, section 10.2.3](https://www.rfc-editor.org/rfc/rfc9110#section-10.2.3)), its wish counts, if it is longer than our pause, but not beyond `longestPauseMs`. A typing error on their side must not switch us off for a year.

**A defect is not a failure of the service.** `Unavailable` means "no answer today" and is handled. Any other exception is a mistake in the program: it reaches the caller, but the ticket is given back first, so other visitors do not wait for it.

**A value that arrived is shown, even if it cannot be kept.** When Redis fails between the question and the answer, this visitor still gets what the service said.

**After an error of Redis, a new connection.** phpredis keeps the connection when it gives up waiting. The late answer then becomes the answer to the next question, and a page shows the value of another name. So the library hangs up. The price is one new connection after an error.

**phpredis 6 or newer.** Closing the connection is only safe when the next one is in the same database. phpredis 5 reconnects into database 0 and still reports the old number, so other code of the page would read and write there. phpredis 6.0 selects the database again. Not closing is no alternative: the late answer would stay on the connection.

**Every answer repeats the mark of its question.** Hanging up only helps against our own late answers. On a shared connection, other code may have given up waiting before. And phpredis gives a persistent connection to the next page as it is: with a foreign answer under way, or in another database. So every script gets a random mark and must send it back, and it chooses its database itself. An answer with another mark is refused, and the page gets `unknown`. The price is 16 characters each way and one `SELECT` inside the script, no extra round trip.

**No direct requests when Redis is gone.** Without Redis nobody can count, so every visitor would ask. That would hurt the service exactly when things already go wrong. The page gets `unknown`.

## Considered and not built

- **Refreshing before a value is old, by chance**, as in *Optimal Probabilistic Cache Stampede Prevention* (Vattani, Chierichetti, Lowenstein, 2015). Useful when an old value may never be shown. Here it may, and nobody waits for the refresh, so it adds requests without a benefit.
- **A second store on the web server.** Faster, and it would survive a Redis failure. But then two servers can show different values.
- **A background job that refreshes everything.** Better when there are few names and all are needed. With many names it asks for values that nobody reads.
- **PSR-16 as interface.** It can say "value" or "no value", and that is not enough here.
