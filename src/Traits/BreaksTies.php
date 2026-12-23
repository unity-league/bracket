<?php

namespace Unity\Bracket\Traits;

use Unity\Bracket\Bracket;
use Unity\Bracket\Matchup;

/**
 * For formats with a table: what a result is worth and what decides between
 * teams with the same points. Tiebreakers apply in the order they are called,
 * the first call replaces the ones the format comes with.
 */
trait BreaksTies
{
    private bool $hasOwnTiebreakers = false;

    public function points(int $win = 3, int $draw = 1, int $loss = 0, ?int $bye = null, int $forfeit = 0): static
    {
        $this->points = ['win' => $win, 'draw' => $draw, 'loss' => $loss, 'bye' => $bye ?? $win, 'forfeit' => $forfeit];

        return $this;
    }

    /**
     * Points from the matches the level teams played against each other.
     */
    public function breakTiesByHeadToHead(): static
    {
        return $this->breakTiesBy('headToHead');
    }

    public function breakTiesByScoreDifference(): static
    {
        return $this->breakTiesBy('scoreDifference');
    }

    public function breakTiesByScore(): static
    {
        return $this->breakTiesBy('score');
    }

    public function breakTiesByWins(): static
    {
        return $this->breakTiesBy('wins');
    }

    /**
     * Whoever had the stronger opponents, known as Buchholz.
     */
    public function breakTiesByOpponents(): static
    {
        return $this->breakTiesBy('opponents');
    }

    /**
     * Whoever has fewer wins over a team that forfeited, those were not earned.
     */
    public function breakTiesByFewestWalkovers(): static
    {
        return $this->breakTiesBy('walkovers');
    }

    /**
     * Whoever wins faster, see `Matchup::took()`. Skipped while a time of a
     * won game is missing.
     */
    public function breakTiesByWinTime(): static
    {
        return $this->breakTiesBy('winTime');
    }

    /**
     * One registered by `Bracket::breakTiesUsing()`.
     */
    public function breakTiesBy(string $tiebreaker): static
    {
        $this->tiebreakers = [...$this->hasOwnTiebreakers ? $this->tiebreakers : [], $tiebreaker];
        $this->hasOwnTiebreakers = true;

        return $this;
    }
}
