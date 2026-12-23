<?php

namespace Unity\Bracket\Formats;

use Unity\Bracket\Bracket;
use Unity\Bracket\Format;
use Unity\Bracket\Matchup;
use Unity\Bracket\Source;
use Unity\Bracket\Traits\BreaksTies;

/**
 * Starts with nothing, every match is added by `addMatch()`. When they lead one
 * to another it is a bracket, otherwise a table.
 */
class Blank extends Format
{
    use BreaksTies;

    public function arrange(Bracket $bracket): void {}

    public function rank(Bracket $bracket): array
    {
        $isTable = $bracket->matches()->every(fn (Matchup $match) => $match->place() === null && $match->waitsFor() === []);

        return $isTable ? $bracket->compare($bracket->records()) : parent::rank($bracket);
    }

    public function keepsMatches(): bool
    {
        return true;
    }

    /**
     * The final is the only match with a way to it that leads nowhere. One like
     * that between two losers is for the third place.
     */
    public function placeOf(Matchup $match): ?int
    {
        [$forThird, $finals] = $match->bracket()->matches()
            ->filter(fn (Matchup $match) => $match->waitsFor() !== [] && ! $match->bracket()->isWaitingFor($match))
            ->partition(fn (Matchup $match) => $match->home->source()->kind === Source::LOSER && $match->away->source()->kind === Source::LOSER);

        return match (true) {
            $finals->count() !== 1 => null,
            $finals->has($match->id) => 1,
            $forThird->count() === 1 && $forThird->has($match->id) => 3,
            default => null,
        };
    }

    /**
     * Whoever made it gave every spot its meaning, nobody trades.
     */
    public function bands(Bracket $bracket): array
    {
        return array_chunk(range(1, max($bracket->spots()->count(), 1)), 1);
    }

    public function allowsDraws(): bool
    {
        return true;
    }
}
