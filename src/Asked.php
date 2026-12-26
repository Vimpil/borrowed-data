<?php

declare(strict_types=1);

namespace BorrowedData;

/** One request to the service, for your log or your metrics. */
final readonly class Asked
{
    /** @param string|null $error null when the service answered, also when it answered "nothing there" */
    public function __construct(public string $name, public int $tookMs, public ?string $error)
    {
    }
}
