<?php

namespace Unity\Bracket\Formats;

use Illuminate\Support\Collection;
use Unity\Bracket\Bracket;
use Unity\Bracket\Exceptions\BracketException;
use Unity\Bracket\Format;
use Unity\Bracket\Matchup;
use Unity\Bracket\Source;

/**
 * Out after a second loss. Losers of the upper bracket drop to the lower one
 * and the winners of both meet in the grand final. When two teams go on, it
 * is these two and there is no grand final.
 */
class DoubleElimination extends Format
{
    protected bool $grandFinalRematch = false;

    /**
     * When the team from the lower bracket wins the grand final, both have
     * lost once, so they play it again.
     */
    public function withGrandFinalRematch(): static
    {
        $this->grandFinalRematch = true;

        return $this;
    }

    public function arrange(Bracket $bracket): void
    {
        if ($bracket->spots()->count() < 3) {
            throw new BracketException('A double elimination needs at least 3 teams.');
        }

        if (! in_array($this->qualify ?? 1, [1, 2], true)) {
            throw new BracketException('A double elimination ends with 1 or 2 teams.');
        }

        $upper = $this->play($bracket, $this->spread($bracket), 1)->each->inUpperBracket();
        $lower = $this->play($bracket, $upper->map(Source::loserOf(...)), 2)->each->inLowerBracket();

        for ($round = 2; $upper->count() > 1; $round += 2) {
            $upper = $this->play($bracket, $upper->map(Source::winnerOf(...)), $round)->each->inUpperBracket();

            // Teams come down once from one end and once from the other, so
            // they do not meet the same ones again.
            $dropping = $upper->map(Source::loserOf(...));
            $dropping = $round % 4 === 2 ? $dropping->reverse()->values() : $dropping;

            $lower = $this->play($bracket, $dropping->zip($lower->map(Source::winnerOf(...)))->flatten(1), $round + 1)->each->inLowerBracket();

            if ($upper->count() > 1) {
                $lower = $this->play($bracket, $lower->map(Source::winnerOf(...)), $round + 2)->each->inLowerBracket();
            }
        }

        if ($this->qualify === 2) {
            return;
        }

        $finalists = [Source::winnerOf($upper->first()), Source::winnerOf($lower->first())];
        $grandFinal = $bracket->addMatch(...$finalists)->inRound($round)->asFinal();

        if ($this->grandFinalRematch) {
            $bracket->addMatch(...$finalists)->inRound($round + 1)->asFinal()->onlyIfAwayWins($grandFinal);
        }
    }

    public function roundKey(Matchup $match): string
    {
        return ($match->section() ?? 'main').'-'.$match->roundsLeft();
    }

    public function suggest(int $teams): array
    {
        return $teams < 4 ? [] : [$this];
    }

    /**
     * @return Collection<int, Matchup>
     */
    private function play(Bracket $bracket, Collection $entrants, int $round): Collection
    {
        return $entrants->chunk(2)->map(fn (Collection $pair) => $bracket->addMatch(...$pair->values())->inRound($round))->values();
    }
}
