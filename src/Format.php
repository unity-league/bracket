<?php

namespace Unity\Bracket;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Support\Traits\ForwardsCalls;
use Unity\Bracket\Exceptions\BracketException;

/**
 * How the teams of a bracket play. A format sets itself up by its own methods
 * and writes the matches in `arrange()`, which is all a new one needs when
 * losing a match puts a team out.
 *
 * Its properties are its settings, they are stored with the bracket.
 *
 * @mixin Draft
 */
abstract class Format
{
    use ForwardsCalls;

    protected ?int $qualify = null;

    protected ?int $luck = null;

    /** @var array{win: int, draw: int, loss: int, bye: int, forfeit: int} */
    protected array $points = ['win' => 3, 'draw' => 1, 'loss' => 0, 'bye' => 3, 'forfeit' => 0];

    /** @var list<string> */
    protected array $tiebreakers = ['headToHead', 'scoreDifference'];

    final public function __construct(private readonly Draft $draft) {}

    /**
     * Writes the matches known from the start.
     */
    abstract public function arrange(Bracket $bracket): void;

    // ------------------------------------------------------------------
    // Setting up
    // ------------------------------------------------------------------

    /**
     * How many teams go on from here.
     */
    public function qualify(int $teams): static
    {
        $this->qualify = $teams;

        return $this;
    }

    /**
     * Every draw by chance turns out the same for the same number.
     */
    public function repeatable(int $number): static
    {
        $this->luck = $number;

        return $this;
    }

    /**
     * The teams, from the strongest.
     *
     * @param  iterable<mixed>  $teams
     */
    public function teams(iterable $teams): static
    {
        $this->draft->teams = collect($teams)->map(Bracket::keyOf(...))->values()->all();
        $this->draft->spots = count($this->draft->teams);

        return $this;
    }

    /**
     * Settings by their names, for ones that come from a database.
     *
     * @param  array<string, mixed>  $settings
     */
    public function configure(array $settings): static
    {
        foreach ($settings as $name => $value) {
            $name = Str::camel($name);

            if (! array_key_exists($name, $this->settings())) {
                throw new BracketException('Format ['.$this->name()."] has no setting [{$name}].");
            }

            $this->{$name} = $value;
        }

        return $this;
    }

    /**
     * Makes the bracket.
     */
    public function draw(): Bracket
    {
        return (new Bracket(clone $this, $this->draft->teams, $this->draft->spots))->redraw();
    }

    /**
     * What it would take, without drawing anything for real.
     */
    public function forecast(): Forecast
    {
        $bracket = $this->draw();
        $favourites = $bracket->rehearse();
        $underdogs = $bracket->rehearse(fn (Matchup $match) => $bracket->weakerOf($match));

        // Favourites and underdogs winning are the two ends of what a team
        // can go through.
        $perTeam = $favourites->teams()->flatMap(fn (int|string $team) => [
            $favourites->matches()->finished()->of($team)->count(),
            $underdogs->matches()->finished()->of($team)->count(),
        ]);

        return new Forecast(
            matches: $favourites->matches()->finished()->count(),
            rounds: $favourites->matches()->finished()->map->round()->unique()->count(),
            byes: $favourites->matches()->byes()->count(),
            fewestMatches: $perTeam->min(),
            mostMatches: $perTeam->max(),
        );
    }

    /**
     * Its settings for `configure()`.
     *
     * @return array<string, mixed>
     */
    public function settings(): array
    {
        return collect(get_object_vars($this))->except('draft')->all();
    }

    // ------------------------------------------------------------------
    // What a format can do its own way
    // ------------------------------------------------------------------

    /**
     * Writes the round that follows from the results so far. Called once
     * everything is played, writing nothing means the bracket is over.
     */
    public function arrangeNextRound(Bracket $bracket, int $round): void {}

    /**
     * Teams from the best, the level ones together: whoever is still in, then
     * the ones out, the latest first. A match that decides a place gives it
     * out.
     *
     * @return list<list<int|string>>
     */
    public function rank(Bracket $bracket): array
    {
        $in = [];
        $placed = [];
        $out = [];

        foreach ($bracket->teams() as $team) {
            $matches = $bracket->matches()->of($team);
            $next = $matches->first(fn (Matchup $match) => ! $match->isOver());
            $last = $next ?? $matches->sortBy(fn (Matchup $match) => $match->round())->last();

            if ($last === null) {
                continue;
            }

            $isWinner = $last->winner() === $team;

            match (true) {
                $last->place() !== null => $placed[$last->place() + ($next !== null || $isWinner ? 0 : 1)][] = $team,
                $next !== null || $isWinner => $in[] = $team,
                default => $out[$last->round()][] = $team,
            };
        }

        ksort($placed);
        krsort($out);

        $tiers = $in === [] ? [] : [$in];

        // A place stands once everybody above it is known. Until then its
        // teams can still end up level with the ones before them.
        foreach ($placed as $place => $teams) {
            if ($tiers === [] || array_sum(array_map(count(...), $tiers)) === $place - 1) {
                $tiers[] = $teams;
            } else {
                array_push($tiers[array_key_last($tiers)], ...$teams);
            }
        }

        $records = $bracket->records();

        // Nothing but a person can order the ones who are still level.
        return collect([...$tiers, ...array_values($out)])
            ->flatMap(fn (array $tier) => $bracket->compare($records->only($tier), fn () => 0, []))
            ->all();
    }

    /**
     * Who goes on from a finished bracket, a tie in the place of teams it
     * cannot tell apart.
     *
     * @return list<list<int|string>|Tie>
     */
    public function pickQualified(Bracket $bracket): array
    {
        return $this->pick($bracket, $this->rank($bracket), $this->qualify ?? 1);
    }

    /**
     * The place a match decides when nobody said so.
     */
    public function placeOf(Matchup $match): ?int
    {
        return null;
    }

    /**
     * What to call the round of a match that decides no place. Counted from
     * the start, a bracket that narrows down counts from its end.
     */
    public function roundKey(Matchup $match): string
    {
        return 'round-'.$match->round();
    }

    /**
     * How many more rounds can follow from the results.
     */
    public function roundsToCome(Bracket $bracket): int
    {
        return 0;
    }

    /**
     * Whether its matches stay when it is drawn again.
     */
    public function keepsMatches(): bool
    {
        return false;
    }

    /**
     * Whether a team can go through or out by this match while others of the
     * same round only go on.
     */
    public function isDecisive(Matchup $match): bool
    {
        return false;
    }

    /**
     * Whether a team without an opponent wins.
     */
    public function countsByes(): bool
    {
        return true;
    }

    /**
     * Whether a match nobody waits for can end without a winner.
     */
    public function allowsDraws(): bool
    {
        return false;
    }

    /**
     * Spots worth about the same, so their teams can trade without giving
     * anybody an easier way: the first, the second, the next two, four…
     *
     * @return list<list<int>>
     */
    public function bands(Bracket $bracket): array
    {
        $bands = [[1]];

        for ($size = 1; $size < $bracket->spots()->count(); $size *= 2) {
            $bands[] = range($size + 1, $size * 2);
        }

        return $bands;
    }

    /**
     * Ways to set it up that are worth offering for this many teams.
     *
     * @return list<static>
     */
    public function suggest(int $teams): array
    {
        return [];
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * Takes teams from the top until the places run out.
     *
     * @param  list<list<int|string>>  $tiers
     * @return list<list<int|string>|Tie>
     */
    protected function pick(Bracket $bracket, array $tiers, int $places): array
    {
        $picked = [];

        foreach ($tiers as $tier) {
            if ($places <= 0) {
                break;
            }

            $picked[] = count($tier) > $places ? new Tie($bracket, $tier, $places) : $tier;
            $places -= count($tier);
        }

        return $picked;
    }

    /**
     * Spots in an order that keeps the strongest apart as long as possible
     * (1 v 8, 4 v 5, 2 v 7, 3 v 6), with nobody in the ones left over.
     *
     * @return Collection<int, Source>
     */
    protected function spread(Bracket $bracket): Collection
    {
        $order = [1];

        while (count($order) < $bracket->spots()->count()) {
            $sum = count($order) * 2 + 1;
            $order = array_merge(...array_map(fn (int $spot) => [$spot, $sum - $spot], $order));
        }

        return collect($order)->map(fn (int $spot) => $bracket->spot($spot));
    }

    public function __clone()
    {
        // Set up on its own from now on, but for the same teams.
        $this->draft = clone $this->draft;
    }

    /**
     * The name it is registered and stored under.
     */
    public function name(): string
    {
        return $this->manager()->nameOf($this);
    }

    /**
     * @internal
     */
    public function manager(): Manager
    {
        return $this->draft->manager;
    }

    /**
     * @internal
     */
    public function pointsFor(string $outcome): int
    {
        return $this->points[$outcome];
    }

    /**
     * @return list<string>
     *
     * @internal
     */
    public function tiebreakers(): array
    {
        return $this->tiebreakers;
    }

    /**
     * @param  array<int, mixed>  $arguments
     */
    public function __call(string $method, array $arguments): mixed
    {
        return $this->forwardDecoratedCallTo($this->draft, $method, $arguments);
    }
}
