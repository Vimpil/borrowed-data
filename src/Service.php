<?php

declare(strict_types=1);

namespace BorrowedData;

/** The outside service. An implementation needs its own timeout. */
interface Service
{
    /**
     * @return string|null null when the service answers that it has nothing under this name
     * @throws Unavailable when there is no usable answer
     */
    public function ask(string $name): ?string;
}
