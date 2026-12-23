<?php

namespace Unity\Bracket\Enums;

enum MatchStatus: string
{
    /** Waits for a team or for another match. */
    case WAITING = 'waiting';

    /** Both teams are known, it can be played. */
    case READY = 'ready';

    /** Has a result. */
    case FINISHED = 'finished';

    /** Only one team came, it goes on without playing. */
    case BYE = 'bye';

    /** Is not played, nobody came or nobody needs it. */
    case CANCELLED = 'cancelled';
}
