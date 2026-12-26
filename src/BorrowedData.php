<?php

declare(strict_types=1);

namespace BorrowedData;

use Redis;
use RedisException;

/**
 * Data from a service that belongs to somebody else.
 *
 *     $tides = new BorrowedData($redis, 'tides', new HttpService('https://tides.example/ports/{name}'), new Rules());
 *     $answer = $tides->get('dover');
 *     // send the page
 *     $tides->refresh();
 */
final class BorrowedData
{
    private readonly Store $store;

    /** @var array<string, int> names whose old value was shown, with the ticket to ask again */
    private array $later = [];

    /** @param \Closure(Asked): void|null $told is called after every request to the service, for your log or metrics */
    public function __construct(
        Redis $redis,
        string $serviceName,
        private readonly Service $service,
        private readonly Rules $rules,
        private readonly ?\Closure $told = null,
    ) {
        $this->store = new Store($redis, $serviceName, $rules);
    }

    /** Never throws because of the service or the store: a page needs an answer it can show. */
    public function get(string $name): Answer
    {
        try {
            $look = $this->store->look($name);
            if ($look->known) {
                return $this->show($name, $look);
            }
            if ($look->ticket > 0) {
                return $this->ask($name, $look->ticket);
            }
            if ($look->reason !== 'somebody is asking') {
                return new Answer(State::Unknown, why: $look->reason);
            }
            $this->store->waitForBell($name, $look->lastRing, $this->rules->patienceMs);
            $look = $this->store->look($name);

            return match (true) {
                $look->known => $this->show($name, $look),
                // The first visitor failed. Asking again belongs to the next page, not to this one, which has waited already.
                $look->ticket > 0 => $this->giveBack($name, $look->ticket),
                default => new Answer(State::Unknown, why: $look->reason),
            };
        } catch (RedisException $e) {
            // Without the store nobody can count the requests, so asking directly would flood the service.
            return new Answer(State::Unknown, why: 'no store: ' . $e->getMessage());
        }
    }

    /**
     * Asks again for the old values that get() has shown. Call it after the page is sent, for example after
     * fastcgi_finish_request(), so that no visitor waits for it. If it is never called, the ticket expires.
     */
    public function refresh(): void
    {
        $later = $this->later;
        $this->later = [];
        try {
            foreach ($later as $name => $ticket) {
                $this->ask((string) $name, $ticket);
            }
        } catch (RedisException) {
            // The page is sent. The tickets expire by themselves.
        }
    }

    /** @throws RedisException a status page has to know when the store is gone */
    public function health(): Health
    {
        return $this->store->health();
    }

    private function show(string $name, Look $look): Answer
    {
        if ($look->ticket > 0) {
            $this->later[$name] = $look->ticket;
        }
        if ($look->absent) {
            return new Answer(State::Absent, ageMs: $look->ageMs, why: $look->reason);
        }

        return new Answer($look->ageMs < $this->rules->freshMs ? State::Fresh : State::Old, $look->value, $look->ageMs, $look->reason);
    }

    private function ask(string $name, int $ticket): Answer
    {
        $start = hrtime(true);
        try {
            $value = $this->service->ask($name);
        } catch (Unavailable $e) {
            $this->tell($name, $start, $e->getMessage());
            $this->store->fail($name, $ticket, $e->waitMs);

            return new Answer(State::Unknown, why: $e->getMessage());
        } catch (\Throwable $e) {
            // A defect in the service class. It must be seen, but others need not wait for the ticket to expire.
            try {
                $this->store->fail($name, $ticket, null);
            } catch (RedisException) {
            }
            throw $e;
        }
        // The value is as old as the question, not as the answer.
        $took = $this->tell($name, $start, null);
        $why = '';
        try {
            $this->store->keep($name, $ticket, $value, $took);
        } catch (RedisException $e) {
            $why = 'not kept: ' . $e->getMessage();
        }

        return $value === null ? new Answer(State::Absent, ageMs: $took, why: $why) : new Answer(State::Fresh, $value, $took, $why);
    }

    private function tell(string $name, int $start, ?string $error): int
    {
        $took = intdiv(hrtime(true) - $start, 1_000_000);
        $this->told?->__invoke(new Asked($name, $took, $error));

        return $took;
    }

    private function giveBack(string $name, int $ticket): Answer
    {
        $this->later[$name] = $ticket;

        return new Answer(State::Unknown, why: 'the service did not answer in time');
    }
}
