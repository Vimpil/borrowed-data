<?php

declare(strict_types=1);

namespace BorrowedData;

/** How the service is doing, as all visitors see it. For a status page or an alarm. */
final readonly class Health
{
    public function __construct(public int $pausedForMs, public int $failuresInARow, public int $askedInTheLastSecond)
    {
    }
}
