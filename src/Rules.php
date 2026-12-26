<?php

declare(strict_types=1);

namespace BorrowedData;

/** All times are in milliseconds. */
final readonly class Rules
{
    /**
     * @param int $freshMs show a value this long without asking again
     * @param int $keepMs show an old value this long when there is nothing better
     * @param int $absentMs remember this long that the service has nothing
     * @param int $patienceMs how long a visitor waits for a value that somebody else is already fetching
     * @param int $leaseMs after this time a fetch counts as lost. Must be longer than the timeout of the service call
     * @param int $retryMs after a failure, leave this one name alone for a while
     * @param int $perSecond requests that may start in any one second, for all visitors together
     * @param int $failuresInARow after so many failures nobody asks for a while
     * @param int $pauseMs how long that while is
     * @param int $longestPauseMs a service can ask to be left alone, but not for longer than this
     */
    public function __construct(
        public int $freshMs = 60_000,
        public int $keepMs = 86_400_000,
        public int $absentMs = 30_000,
        public int $patienceMs = 1_000,
        public int $leaseMs = 5_000,
        public int $retryMs = 2_000,
        public int $perSecond = 10,
        public int $failuresInARow = 3,
        public int $pauseMs = 10_000,
        public int $longestPauseMs = 3_600_000,
    ) {
        foreach (get_object_vars($this) as $name => $value) {
            if ($value < 1) {
                throw new \InvalidArgumentException("$name must be at least 1");
            }
        }
        if ($keepMs < $freshMs) {
            throw new \InvalidArgumentException('keepMs must not be shorter than freshMs');
        }
    }
}
