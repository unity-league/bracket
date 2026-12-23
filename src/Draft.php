<?php

namespace Unity\Bracket;

use Unity\Bracket\Formats\Blank;
use Unity\Bracket\Formats\DoubleElimination;
use Unity\Bracket\Formats\RoundRobin;
use Unity\Bracket\Formats\SingleElimination;
use Unity\Bracket\Formats\Swiss;

/**
 * A bracket before it is drawn: the teams, and the choice of how they play.
 * Formats registered by `Bracket::extend()` are methods here too.
 */
class Draft
{
    /**
     * @param  list<int|string>  $teams  From the strongest.
     * @param  int  $spots  How many teams there is room for.
     */
    public function __construct(
        public readonly Manager $manager,
        public array $teams,
        public int $spots,
    ) {}

    /**
     * Puts the teams into a random order. The ones in `except` stay where
     * they are, e.g. the favourites who should not meet early.
     *
     * @param  iterable<mixed>  $except
     */
    public function shuffle(iterable $except = []): static
    {
        $this->teams = Bracket::shuffled($this->teams, $except);

        return $this;
    }

    /**
     * One loss and out.
     */
    public function singleElimination(): SingleElimination
    {
        return new SingleElimination($this);
    }

    /**
     * Out after a second loss.
     */
    public function doubleElimination(): DoubleElimination
    {
        return new DoubleElimination($this);
    }

    /**
     * Everybody plays everybody, in one group or more.
     */
    public function roundRobin(): RoundRobin
    {
        return new RoundRobin($this);
    }

    /**
     * Teams with the same record play each other.
     */
    public function swiss(): Swiss
    {
        return new Swiss($this);
    }

    /**
     * An empty bracket, every match is added by `addMatch()`.
     */
    public function blank(): Bracket
    {
        return (new Blank($this))->draw();
    }

    /**
     * A format by its name, for one that comes from a database.
     *
     * @param  array<string, mixed>  $settings
     */
    public function format(string $name, array $settings = []): Format
    {
        $format = $this->manager->formatNamed($name);

        return (new $format($this))->configure($settings);
    }

    /**
     * @param  array<int, mixed>  $arguments
     */
    public function __call(string $name, array $arguments): Format
    {
        return $this->format($name);
    }
}
