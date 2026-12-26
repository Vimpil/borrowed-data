<?php

declare(strict_types=1);

namespace BorrowedData;

final class Unavailable extends \RuntimeException
{
    /** @param int|null $waitMs how long the service wants to be left alone, if it said so */
    public function __construct(string $message, public readonly ?int $waitMs = null)
    {
        parent::__construct($message);
    }
}
