<?php

namespace Unity\Bracket\Formats;

use Unity\Bracket\Bracket;
use Unity\Bracket\Exceptions\BracketException;
use Unity\Bracket\Format;
use Unity\Bracket\Matchup;
use Unity\Bracket\Source;

/**
 * One loss and out. Played until as many teams are left as go on.
 */
class SingleElimination extends Format
{
    protected bool $thirdPlace = false;

    /**
     * The losers of the semifinals play for the third place.
     */
    public function withThirdPlace(): static
    {
        $this->thirdPlace = true;

        return $this;
    }

    public function arrange(Bracket $bracket): void
    {
        $entrants = $this->spread($bracket);
        $qualify = $this->qualify ?? 1;

        if ($bracket->spots()->count() < 2) {
            throw new BracketException('A single elimination needs at least 2 teams.');
        }

        if ($qualify >= $entrants->count() || ($qualify & ($qualify - 1)) !== 0) {
            throw new BracketException("A single elimination cannot end with {$qualify} teams, only with 1, 2, 4, 8…");
        }

        for ($round = 1; $entrants->count() > $qualify; $round++) {
            $previous = $matches ?? collect();
            $matches = $entrants->chunk(2)->map(fn ($pair) => $bracket->addMatch(...$pair->values())->inRound($round))->values();
            $entrants = $matches->map(Source::winnerOf(...));
        }

        if ($qualify > 1) {
            return;
        }

        if ($this->thirdPlace && $previous->count() === 2) {
            $bracket->addMatch(...$previous->map(Source::loserOf(...)))->inRound($round - 1)->asThirdPlaceMatch();
        }

        $matches->first()->asFinal();
    }

    public function roundKey(Matchup $match): string
    {
        return ($match->section() ?? 'main').'-'.$match->roundsLeft();
    }

    public function suggest(int $teams): array
    {
        return match (true) {
            $teams < 2 => [],
            $teams < 4 => [$this],
            default => [$this, (clone $this)->withThirdPlace()],
        };
    }
}
