<?php

namespace Unity\Bracket;

use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Unity\Bracket\Exceptions\BracketException;
use Unity\Bracket\Formats\Blank;
use Unity\Bracket\Formats\DoubleElimination;
use Unity\Bracket\Formats\RoundRobin;
use Unity\Bracket\Formats\SingleElimination;
use Unity\Bracket\Formats\Swiss;

/**
 * What is behind the `Bracket` facade: makes brackets, and knows the formats
 * and tiebreakers they can use.
 */
class Manager
{
    /** @var array<string, class-string<Format>> */
    private array $formats = [
        'single_elimination' => SingleElimination::class,
        'double_elimination' => DoubleElimination::class,
        'round_robin' => RoundRobin::class,
        'swiss' => Swiss::class,
        'blank' => Blank::class,
    ];

    /** @var array<string, Closure(Standing, Collection<int, Standing>, Collection<int, Standing>): (int|float)> */
    private array $tiebreakers = [];

    // ------------------------------------------------------------------
    // Making a bracket
    // ------------------------------------------------------------------

    /**
     * Starts a bracket of these teams, from the strongest one. A number makes
     * room for that many teams, `fill()` brings them later.
     *
     * @param  iterable<mixed>|int  $teams
     */
    public function create(iterable|int $teams): Draft
    {
        $keys = is_int($teams) ? [] : Bracket::keysOf($teams);

        return new Draft($this, $keys, is_int($teams) ? $teams : count($keys));
    }

    /**
     * Goes on with a bracket from its `toArray()`.
     *
     * @param  array<string, mixed>  $stored
     */
    public function load(array $stored): Bracket
    {
        $draft = new Draft($this, $stored['teams'], $stored['spots']);
        $format = $draft->format($stored['format'], $stored['settings']);

        return (new Bracket($format, $stored['teams'], $stored['spots']))->restore($stored);
    }

    /**
     * Formats that work for these teams, the ones without byes and with fewer
     * matches first. Look at their `forecast()` and `draw()` the one you like.
     *
     * @param  iterable<mixed>|int  $teams
     * @return Collection<int, Format>
     */
    public function suggest(iterable|int $teams): Collection
    {
        $draft = $this->create($teams);

        return collect($this->formats)
            ->flatMap(fn (string $format) => (new $format($draft))->suggest($draft->spots))
            ->map(fn (Format $format) => [$format, $format->forecast()])
            ->sortBy([fn (array $one, array $two) => [$one[1]->byes, $one[1]->matches] <=> [$two[1]->byes, $two[1]->matches]])
            ->map(fn (array $suggestion) => $suggestion[0])
            ->values();
    }

    // ------------------------------------------------------------------
    // Where a team comes from
    // ------------------------------------------------------------------

    public function winnerOf(Matchup $match): Source
    {
        return Source::winnerOf($match);
    }

    public function loserOf(Matchup $match): Source
    {
        return Source::loserOf($match);
    }

    public function winnerOfGroup(string $group): Source
    {
        return Source::group($group, place: 1);
    }

    public function fromGroup(string $group, int $place): Source
    {
        return Source::group($group, $place);
    }

    /**
     * The other side goes on without playing.
     */
    public function nobody(): Source
    {
        return Source::nobody();
    }

    // ------------------------------------------------------------------
    // Teaching brackets something new
    // ------------------------------------------------------------------

    /**
     * Adds a format: `Bracket::extend('gauntlet', Gauntlet::class)` makes
     * `Bracket::create($teams)->gauntlet()` work.
     *
     * @param  class-string<Format>  $format
     */
    public function extend(string $name, string $format): static
    {
        $this->formats[Str::snake($name)] = $format;

        return $this;
    }

    /**
     * Adds a tiebreaker for `breakTiesBy()`. It gives a number for a standing,
     * more is better, and can look at the teams level with it and at everybody.
     *
     * @param  Closure(Standing, Collection<int, Standing>, Collection<int, Standing>): (int|float)  $tiebreaker
     */
    public function breakTiesUsing(string $name, Closure $tiebreaker): static
    {
        $this->tiebreakers[$name] = $tiebreaker;

        return $this;
    }

    /**
     * @return class-string<Format>
     *
     * @internal
     */
    public function formatNamed(string $name): string
    {
        return $this->formats[Str::snake($name)] ?? throw new BracketException("There is no format [{$name}].");
    }

    /**
     * @internal
     */
    public function nameOf(Format $format): string
    {
        return array_search($format::class, $this->formats, true) ?: throw new BracketException('Format ['.$format::class.'] is not registered.');
    }

    /**
     * @internal
     */
    public function tiebreakerNamed(string $name): Closure
    {
        return $this->tiebreakers[$name] ?? throw new BracketException("There is no tiebreaker [{$name}].");
    }
}
