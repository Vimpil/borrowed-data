<?php

declare(strict_types=1);

namespace BorrowedData;

/** @internal What a visitor finds in the store. */
final readonly class Look
{
    public function __construct(
        public bool $known,
        public bool $absent,
        public string $value,
        public int $ageMs,
        /** Above 0: this visitor may ask the service. The number tells later visitors from earlier ones. */
        public int $ticket,
        public string $reason,
        public string $lastRing,
    ) {
    }
}
