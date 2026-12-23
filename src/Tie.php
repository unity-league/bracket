<?php

namespace Unity\Bracket;

/**
 * Teams that ended level although not all of them can go on.
 */
final readonly class Tie
{
    /**
     * @param  list<int|string>  $teams
     * @param  int  $places  How many of them go on.
     */
    public function __construct(
        private Bracket $bracket,
        public array $teams,
        public int $places,
    ) {}

    /**
     * Says who comes first. Holds only while the teams are level.
     *
     * @param  iterable<mixed>  $teams  All of them from the best.
     */
    public function settle(iterable $teams): Bracket
    {
        return $this->bracket->settle($teams);
    }
}
