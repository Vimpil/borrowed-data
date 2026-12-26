<?php

declare(strict_types=1);

namespace BorrowedData\Tests;

use BorrowedData\Service;

/** A service that does what the test says, and counts. */
final class Scripted implements Service
{
    public int $asked = 0;

    /** @param \Closure(int, string): ?string $script gets the number of the request and the name */
    public function __construct(private readonly \Closure $script)
    {
    }

    public function ask(string $name): ?string
    {
        return ($this->script)(++$this->asked, $name);
    }
}
