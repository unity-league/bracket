<?php

namespace Unity\Bracket;

/**
 * What a bracket takes to play.
 */
final readonly class Forecast
{
    /**
     * @param  int  $byes  How many times a team goes on without playing.
     * @param  int  $fewestMatches  Of one team.
     * @param  int  $mostMatches  Of one team.
     */
    public function __construct(
        public int $matches,
        public int $rounds,
        public int $byes,
        public int $fewestMatches,
        public int $mostMatches,
    ) {}
}
