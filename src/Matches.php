<?php

namespace Unity\Bracket;

use Illuminate\Support\Collection;

/**
 * Matches by their id, with words to pick from them.
 *
 * @extends Collection<string, Matchup>
 */
class Matches extends Collection
{
    /**
     * Can be played now.
     */
    public function ready(): static
    {
        return $this->filter->isReady();
    }

    public function finished(): static
    {
        return $this->filter->isFinished();
    }

    public function byes(): static
    {
        return $this->filter->isBye();
    }

    /**
     * Have a side nobody comes to until it is assigned.
     */
    public function incomplete(): static
    {
        return $this->filter(fn (Matchup $match) => $match->home->source()->isOpen() || $match->away->source()->isOpen());
    }

    public function of(mixed $team): static
    {
        return $this->filter(fn (Matchup $match) => $match->has($team));
    }

    public function inRound(int $round): static
    {
        return $this->filter(fn (Matchup $match) => $match->round() === $round);
    }

    /**
     * From one group or part of the bracket.
     */
    public function in(?string $section): static
    {
        return $this->filter(fn (Matchup $match) => $match->section() === $section);
    }
}
