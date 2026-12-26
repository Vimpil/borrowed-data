<?php

declare(strict_types=1);

namespace BorrowedData;

enum State: string
{
    /** Young enough by the rules. */
    case Fresh = 'fresh';

    /** Too old, but the best we have. The page should say how old it is. */
    case Old = 'old';

    /** The service answered: it has nothing under this name. */
    case Absent = 'absent';

    /** We have nothing and could not find out. That is not the same as "absent". */
    case Unknown = 'unknown';
}
