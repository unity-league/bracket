<?php

namespace Unity\Bracket;

use Closure;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use JsonSerializable;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Unity\Bracket\Enums\MatchStatus;
use Unity\Bracket\Exceptions\BracketException;
use Unity\Bracket\Support\Seating;
use Unity\Bracket\Support\Table;

/**
 * Who plays whom, and what comes out of it.
 *
 *     $bracket = Bracket::create($teams)->singleElimination()->withThirdPlace()->draw();
 *
 * A bracket is open: every match can be moved, rewritten, added or taken out,
 * whether it was drawn or not. It never refuses a change for its consequences,
 * it only tells them, and leaves the rest to the application.
 *
 * Teams are ids of the application's own, models are taken for their keys.
 *
 * @implements Arrayable<string, mixed>
 */
class Bracket implements Arrayable, JsonSerializable
{
    public const UPPER = 'upper';

    public const LOWER = 'lower';

    /** @var array<int|string, int|string> By their key, from the strongest. */
    private array $teams = [];

    /** @var array<string, Matchup> */
    private array $matches = [];

    /** @var list<list<int|string>> Orders of level teams set by hand. */
    private array $settled = [];

    /** @var list<int|string> Who came from the bracket before, from the best. */
    private array $continuesWith = [];

    private bool $isDrawingNextRound = false;

    /**
     * @param  list<int|string>  $teams
     *
     * @internal Use `Bracket::create()`.
     */
    public function __construct(
        private Format $format,
        array $teams,
        private int $spots,
    ) {
        $this->teams = array_combine($teams, $teams);
    }

    // ------------------------------------------------------------------
    // Teams
    // ------------------------------------------------------------------

    /**
     * Whichever team is at this spot of the list, 1 for the strongest.
     */
    public function spot(int $spot): Source
    {
        return Source::spot($spot);
    }

    /**
     * All the spots there are.
     *
     * @return Collection<int, Source>
     */
    public function spots(): Collection
    {
        return collect($this->spots > 0 ? range(1, $this->spots) : [])->map($this->spot(...));
    }

    /**
     * From the strongest.
     *
     * @return Collection<int, int|string>
     */
    public function teams(): Collection
    {
        return collect(array_values($this->teams));
    }

    /**
     * Brings the teams into the matches there are. Spots left over are byes,
     * `redraw()` after it makes the matches for exactly this many.
     *
     * @param  iterable<mixed>  $teams  From the strongest.
     */
    public function fill(iterable $teams): static
    {
        $keys = self::keysOf($teams);
        $this->teams = array_combine($keys, $keys);

        return $this->changed();
    }

    /**
     * Brings the teams that went on from another bracket. The best ones are
     * kept apart as long as possible, and so are the ones who have played each
     * other there. By chance any team can get any spot, but that still holds.
     *
     * @param  bool  $keepPlaces  Teams that are here already stay where they are, the new ones take the places left.
     */
    public function continueFrom(self $previous, bool $byChance = false, bool $keepPlaces = false): static
    {
        $teams = $previous->qualified()->all();

        if ($teams === []) {
            return $this;
        }

        $this->continuesWith = $teams;

        if ($keepPlaces && count($teams) === count($this->teams)) {
            $new = array_values(array_diff($teams, $this->teams));

            return $this->fill(array_map(fn (int|string $team) => in_array($team, $teams, true) ? $team : array_shift($new), array_values($this->teams)));
        }

        $this->fill($teams);

        if (count($teams) !== $this->spots) {
            $this->redraw();
        }

        return $this->fill((new Seating($this))->order($teams, $previous->opponents(), $byChance));
    }

    /**
     * Whether it already has the teams that go on from there, in that order.
     */
    public function isUpToDateWith(self $previous): bool
    {
        return $this->continuesWith === $previous->qualified()->all();
    }

    /**
     * Puts the teams into a random order, the ones in `except` stay.
     *
     * @param  iterable<mixed>  $except
     */
    public function shuffle(iterable $except = []): static
    {
        return $this->fill(self::shuffled($this->teams()->all(), $except));
    }

    /**
     * Two teams trade places in the whole bracket. To trade only two sides of
     * matches there is `$match->home->swapWith()`.
     */
    public function swap(mixed $one, mixed $two): static
    {
        [$one, $two] = [$this->knownKey($one), $this->knownKey($two)];
        $trade = fn (int|string $team) => match ($team) {
            $one => $two,
            $two => $one,
            default => $team,
        };

        foreach ($this->matches as $match) {
            foreach ([$match->home, $match->away] as $side) {
                $side->rewrite(fn (Source $source) => $source->kind === Source::TEAM ? Source::team($trade($source->of)) : $source);
            }
        }

        return $this->fill(array_map($trade, array_keys($this->teams)));
    }

    /**
     * Two teams trade their opponents of one round, the other rounds stay.
     */
    public function swapInRound(int $round, mixed $one, mixed $two): static
    {
        $sideOf = fn (mixed $team): Side => $this->round($round)
            ->flatMap(fn (Matchup $match) => [$match->home, $match->away])
            ->first(fn (Side $side) => $side->team() === $this->knownKey($team))
            ?? throw new BracketException('Team ['.self::keyOf($team)."] does not play in round {$round}.");

        $sideOf($one)->swapWith($sideOf($two));

        return $this;
    }

    /**
     * Teams that are in no match.
     *
     * @return Collection<int, int|string>
     */
    public function benched(): Collection
    {
        return $this->teams()->filter(fn (int|string $team) => $this->matches()->of($team)->isEmpty())->values();
    }

    /**
     * Teams that play more than once in one round.
     *
     * @return Collection<int, int|string>
     */
    public function doubleBooked(): Collection
    {
        return $this->teams()->filter(function (int|string $team): bool {
            $matches = $this->matches()->of($team);

            return $matches->contains(fn (Matchup $match) => $match->home->team() === $match->away->team())
                || $matches->countBy(fn (Matchup $match) => $match->round())->max() > 1;
        })->values();
    }

    // ------------------------------------------------------------------
    // Matches
    // ------------------------------------------------------------------

    public function matches(): Matches
    {
        return new Matches($this->matches);
    }

    /**
     * @param  string|int  $id  Its id or its number.
     */
    public function match(string|int $id): Matchup
    {
        $id = is_int($id) ? Matchup::idOf($id) : $id;

        return $this->matches[$id] ?? throw new BracketException("There is no match [{$id}].");
    }

    public function round(int $round): Matches
    {
        return $this->matches()->inRound($round);
    }

    /**
     * The match for the first place, the last one if it is played again.
     */
    public function final(): ?Matchup
    {
        return $this->matches()->last(fn (Matchup $match) => $match->place() === 1 && $match->status() !== MatchStatus::CANCELLED);
    }

    public function thirdPlaceMatch(): ?Matchup
    {
        return $this->matches()->first(fn (Matchup $match) => $match->place() === 3);
    }

    public function upperBracket(): Matches
    {
        return $this->matches()->in(self::UPPER);
    }

    public function lowerBracket(): Matches
    {
        return $this->matches()->in(self::LOWER);
    }

    /**
     * Adds a match by hand. A side is a team or where one comes from, and
     * stays open when left out.
     */
    public function addMatch(mixed $home = null, mixed $away = null): Matchup
    {
        $id = Matchup::idOf(collect($this->matches)->max(fn (Matchup $match) => $match->number()) + 1);
        $match = $this->matches[$id] = new Matchup($this, $id, $this->sourceOf($home), $this->sourceOf($away));

        if ($this->isDrawingNextRound) {
            $match->markDrawnLater();
        }

        $this->changed();

        return $match;
    }

    // ------------------------------------------------------------------
    // Drawing
    // ------------------------------------------------------------------

    public function format(): Format
    {
        return $this->format;
    }

    /**
     * Draws everything again for the teams there are. Results and changes by
     * hand are gone. A blank one stays as it is, there is nothing to draw it
     * from.
     *
     * @param  (Closure(Format): mixed)|null  $setup  Sets the format up another way first.
     */
    public function redraw(?Closure $setup = null): static
    {
        if ($setup !== null) {
            $setup($this->format);
        }

        if ($this->format->keepsMatches()) {
            return $this;
        }

        $this->spots = count($this->teams) ?: $this->spots;
        $this->matches = [];
        $this->settled = [];
        $this->format->arrange($this);

        return $this->changed();
    }

    /**
     * Whether everything is played and another round follows from it.
     */
    public function hasNextRound(): bool
    {
        return $this->isPlayed() && count((clone $this)->arrangeNextRound()->matches) > count($this->matches);
    }

    /**
     * Adds the round that follows from the results.
     */
    public function drawNextRound(): static
    {
        return $this->isPlayed() ? $this->arrangeNextRound() : $this;
    }

    /**
     * Takes back a round drawn from results, and the ones after it.
     */
    public function undrawRound(int $round): static
    {
        $this->matches = array_filter($this->matches, fn (Matchup $match) => ! $match->isDrawnLater() || $match->round() < $round);

        return $this->changed();
    }

    /**
     * A copy played to its end, by the stronger team winning unless told
     * otherwise. The bracket itself stays as it is.
     *
     * @param  (Closure(Matchup): mixed)|null  $winner
     */
    public function rehearse(?Closure $winner = null): static
    {
        $bracket = clone $this;

        if ($bracket->teams === [] && $bracket->spots > 0) {
            $bracket->fill(range(1, $bracket->spots));
        }

        $winner ??= $bracket->strongerOf(...);

        do {
            while (($ready = $bracket->matches()->ready())->isNotEmpty()) {
                $ready->each(fn (Matchup $match) => $match->wonBy($winner($match)));
            }

            $played = count($bracket->matches);
            $bracket->drawNextRound();
        } while (count($bracket->matches) > $played);

        return $bracket;
    }

    // ------------------------------------------------------------------
    // How it stands
    // ------------------------------------------------------------------

    /**
     * Nothing is left to play or to draw.
     */
    public function isFinished(): bool
    {
        return $this->isPlayed() && ! $this->hasNextRound();
    }

    /**
     * The first one of a finished bracket.
     */
    public function champion(): int|string|null
    {
        $first = $this->isFinished() ? $this->standings()->first() : null;

        return $first === null || $first->isShared() ? null : $first->team;
    }

    /**
     * Everybody from the best.
     *
     * @return Collection<int, Standing>
     */
    public function standings(): Collection
    {
        $tiers = $this->format->rank($this);
        $rest = $this->teams()->diff(array_merge(...$tiers))->values()->all();

        return $this->place($rest === [] ? $tiers : [...$tiers, $rest], $this->records());
    }

    /**
     * Names of the groups.
     *
     * @return Collection<int, string>
     */
    public function groups(): Collection
    {
        return $this->matches()->map(fn (Matchup $match) => $match->section())->filter()->unique()->values();
    }

    /**
     * The table of a group.
     *
     * @return Collection<int, Standing>
     */
    public function group(string $group): Collection
    {
        $records = $this->records($group);

        return $this->place($this->compare($records), $records);
    }

    /**
     * Teams that go on from here, from the best. Empty until the bracket is
     * finished and no tie is in the way.
     *
     * @return Collection<int, int|string>
     */
    public function qualified(): Collection
    {
        $picked = $this->isFinished() ? $this->format->pickQualified($this) : [];

        return collect($picked)->contains(fn (array|Tie $tier) => $tier instanceof Tie)
            ? collect()
            : collect($picked)->flatMap($this->fromStrongest(...));
    }

    /**
     * The tie of exactly these teams.
     *
     * @param  iterable<mixed>  $teams
     */
    public function tieOf(iterable $teams): Tie
    {
        $keys = collect(self::keysOf($teams))->sort()->values()->all();

        return $this->ties()->first(fn (Tie $tie) => collect($tie->teams)->sort()->values()->all() === $keys)
            ?? throw new BracketException('These teams do not have the same score, there is nothing to decide.');
    }

    /**
     * How many more rounds will be drawn from results, at most.
     */
    public function roundsToCome(): int
    {
        return $this->isFinished() ? 0 : $this->format->roundsToCome($this);
    }

    /**
     * Ties of a finished bracket that nobody but a person can settle.
     *
     * @return Collection<int, Tie>
     */
    public function ties(): Collection
    {
        return collect($this->isFinished() ? $this->format->pickQualified($this) : [])->whereInstanceOf(Tie::class)->values();
    }

    // ------------------------------------------------------------------
    // For formats
    // ------------------------------------------------------------------

    /**
     * What every team has done so far, by team.
     *
     * @return Collection<int|string, Standing>
     */
    public function records(?string $group = null): Collection
    {
        $positions = array_flip(array_keys($this->teams));
        $records = [];

        foreach ($group === null ? $this->matches() : $this->matches()->in($group) as $match) {
            foreach ($match->teams() as $team) {
                $records[$team] ??= new Standing($team, $positions[$team] + 1, $match->section());
                $records[$team]->add($match, $this->format);
            }
        }

        return collect($records);
    }

    /**
     * Orders records from the best: by points unless told otherwise, then by
     * the tiebreakers, then the way it was settled by hand.
     *
     * @param  Collection<int|string, Standing>  $records
     * @param  (Closure(Standing): (int|float))|null  $by
     * @param  list<string>|null  $tiebreakers
     * @return list<list<int|string>>
     */
    public function compare(Collection $records, ?Closure $by = null, ?array $tiebreakers = null): array
    {
        return (new Table($records, $tiebreakers ?? $this->format->tiebreakers(), $this->settled, $this->format->manager()))
            ->by($by ?? fn (Standing $standing) => $standing->points);
    }

    /**
     * Chance, or the same every time for a `repeatable()` format.
     */
    public function luck(): Randomizer
    {
        $number = $this->format->settings()['luck'];

        return new Randomizer($number === null ? null : new Mt19937($number + count($this->matches)));
    }

    // ------------------------------------------------------------------
    // Storing
    // ------------------------------------------------------------------

    /**
     * Everything `Bracket::load()` needs to go on.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'format' => $this->format->name(),
            'settings' => $this->format->settings(),
            'spots' => $this->spots,
            'teams' => array_values($this->teams),
            'matches' => array_values(array_map(fn (Matchup $match) => $match->toArray(), $this->matches)),
            'settled' => $this->settled,
            'continuesWith' => $this->continuesWith,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    public function __clone()
    {
        $this->format = clone $this->format;
        $this->matches = array_map(fn (Matchup $match) => $match->copyFor($this), $this->matches);
    }

    // ------------------------------------------------------------------
    // Inside
    // ------------------------------------------------------------------

    /**
     * Teams are compared the way PHP keys an array, so 5 is the same as "5"
     * that came back from a request.
     *
     * @internal
     */
    public static function keyOf(mixed $team): int|string
    {
        return array_key_first([($team instanceof Model ? $team->getKey() : $team) => true]);
    }

    /**
     * @param  list<int|string>  $teams
     * @param  iterable<mixed>  $except
     * @return list<int|string>
     *
     * @internal
     */
    public static function shuffled(array $teams, iterable $except): array
    {
        [$staying, $moving] = collect($teams)->partition(fn (int|string $team) => in_array($team, self::keysOf($except), true));

        $moving = $moving->shuffle();

        return array_map(fn (int $index) => $staying[$index] ?? $moving->shift(), array_keys($teams));
    }

    /**
     * @internal
     */
    public function sourceOf(mixed $team): Source
    {
        return match (true) {
            $team === null => Source::open(),
            $team instanceof Source => $team,
            default => Source::team($this->knownKey($team)),
        };
    }

    /**
     * The team a source leads to: its key, false for nobody, null when it is
     * not known yet.
     *
     * @internal
     */
    public function follow(Source $source): int|string|false|null
    {
        return match ($source->kind) {
            Source::SPOT => $this->teams === []
                ? ($source->of <= $this->spots ? null : false)
                : (array_keys($this->teams)[$source->of - 1] ?? false),
            Source::TEAM => isset($this->teams[$source->of]) ? $source->of : null,
            Source::WINNER => $this->match($source->of)->outcome()['winner'],
            Source::LOSER => $this->match($source->of)->outcome()['loser'],
            Source::GROUP => $this->followGroup($source->fromGroup(), $source->place),
            Source::NOBODY => false,
            Source::OPEN => null,
        };
    }

    /**
     * @param  array<string, mixed>  $stored
     *
     * @internal Use `Bracket::load()`.
     */
    public function restore(array $stored): static
    {
        foreach ($stored['matches'] as $match) {
            $this->matches[$match['id']] = (new Matchup($this, $match['id'], Source::open(), Source::open()))->fromArray($match);
        }

        $this->settled = $stored['settled'];
        $this->continuesWith = $stored['continuesWith'] ?? [];

        foreach ($this->matches as $match) {
            $this->guardAgainstLoop($match);
        }

        return $this->changed();
    }

    /**
     * @internal
     */
    public function changed(): static
    {
        foreach ($this->matches as $match) {
            $match->forgetOutcome();
        }

        return $this;
    }

    /**
     * @param  iterable<mixed>  $teams
     *
     * @internal Use `Tie::settle()`.
     */
    public function settle(iterable $teams): static
    {
        $this->settled[] = self::keysOf($teams);

        return $this->changed();
    }

    /**
     * @internal
     */
    public function withoutMatch(Matchup $match): static
    {
        unset($this->matches[$match->id]);

        foreach ($this->matches as $other) {
            $other->forgetMatch($match->id);
        }

        return $this->changed();
    }

    /**
     * Who has played whom.
     *
     * @return array<int|string, array<int|string, true>>
     *
     * @internal
     */
    public function opponents(): array
    {
        $opponents = [];

        foreach ($this->matches()->finished() as $match) {
            [$one, $two] = $match->teams();
            $opponents[$one][$two] = $opponents[$two][$one] = true;
        }

        return $opponents;
    }

    /**
     * @internal
     */
    public function isWaitingFor(Matchup $match): bool
    {
        return $this->matches()->contains(fn (Matchup $other) => in_array($match->id, $other->waitsFor(), true));
    }

    /**
     * @internal
     */
    public function matchesAfter(Matchup $match): Matches
    {
        $reached = [$match->id => $match];

        do {
            $count = count($reached);

            foreach ($this->matches as $other) {
                $isReached = collect($reached)->contains(
                    fn (Matchup $from) => in_array($from->id, $other->waitsFor(), true)
                        || in_array($from->section(), $other->waitsForGroups(), true)
                        || ($other->isDrawnLater() && $from->round() < $other->round()),
                );

                if ($isReached) {
                    $reached[$other->id] = $other;
                }
            }
        } while (count($reached) > $count);

        return $this->matches()->only(array_keys($reached))->except($match->id);
    }

    /**
     * A match that waits for its own result would never be known.
     *
     * @internal
     */
    public function guardAgainstLoop(Matchup $match): void
    {
        $seen = [];
        $queue = [$match];

        while ($current = array_pop($queue)) {
            $groups = $current->waitsForGroups();
            $before = [
                ...array_map($this->match(...), $current->waitsFor()),
                ...$groups === [] ? [] : array_filter($this->matches, fn (Matchup $other) => in_array($other->section(), $groups, true)),
            ];

            foreach ($before as $other) {
                if ($other->id === $match->id) {
                    throw new BracketException("Match [{$match->id}] would wait for its own result.");
                }

                if (! isset($seen[$other->id])) {
                    $seen[$other->id] = true;
                    $queue[] = $other;
                }
            }
        }
    }

    /**
     * @internal
     */
    public function strongerOf(Matchup $match): int|string
    {
        return $this->fromStrongest($match->teams())[0];
    }

    /**
     * @internal
     */
    public function weakerOf(Matchup $match): int|string
    {
        $teams = $match->teams();

        return $this->teams === [] ? max($teams) : $this->fromStrongest($teams)[1];
    }

    private function isPlayed(): bool
    {
        return $this->teams !== [] && $this->matches !== [] && $this->matches()->every->isOver();
    }

    private function arrangeNextRound(): static
    {
        $this->isDrawingNextRound = true;

        try {
            $this->format->arrangeNextRound($this, $this->matches()->max(fn (Matchup $match) => $match->round()) + 1);
        } finally {
            $this->isDrawingNextRound = false;
        }

        return $this;
    }

    private function followGroup(string $group, int $place): int|string|false|null
    {
        $matches = $this->matches()->in($group);

        if ($matches->isEmpty() || ! $matches->every->isOver()) {
            return null;
        }

        $standing = $this->group($group)->first(fn (Standing $standing) => $standing->place <= $place && $place <= $standing->lastPlace);

        return match (true) {
            $standing === null => false,
            $standing->isShared() => null,
            default => $standing->team,
        };
    }

    private function knownKey(mixed $team): int|string
    {
        $key = self::keyOf($team);

        return isset($this->teams[$key]) ? $key : throw new BracketException("Team [{$key}] is not in the bracket.");
    }

    /**
     * @param  iterable<mixed>  $teams
     * @return list<int|string>
     *
     * @internal
     */
    public static function keysOf(iterable $teams): array
    {
        $keys = collect($teams)->map(self::keyOf(...))->values();

        return $keys->duplicates()->isEmpty() ? $keys->all() : throw new BracketException('Every team can be in the bracket only once.');
    }

    /**
     * Teams that are level stay in the order of the list.
     *
     * @param  list<int|string>  $teams
     * @return list<int|string>
     */
    private function fromStrongest(array $teams): array
    {
        return array_values(array_intersect(array_keys($this->teams), $teams));
    }

    /**
     * @param  list<list<int|string>>  $tiers
     * @param  Collection<int|string, Standing>  $records
     * @return Collection<int, Standing>
     */
    private function place(array $tiers, Collection $records): Collection
    {
        $placed = collect();

        foreach ($tiers as $tier) {
            $place = $placed->count() + 1;

            foreach ($this->fromStrongest($tier) as $team) {
                $standing = $records[$team] ?? new Standing($team, array_search($team, array_keys($this->teams), true) + 1);
                $standing->place = $place;
                $standing->lastPlace = $place + count($tier) - 1;

                $placed->push($standing);
            }
        }

        return $placed;
    }
}
