<?php

declare(strict_types=1);

namespace BorrowedData;

final readonly class Answer
{
    /**
     * @param string|null $value what the service said, null when absent or unknown
     * @param int|null $ageMs time since the service was asked for this value
     * @param string $why for the log: why there is no fresher answer
     */
    public function __construct(
        public State $state,
        public ?string $value = null,
        public ?int $ageMs = null,
        public string $why = '',
    ) {
    }
}
