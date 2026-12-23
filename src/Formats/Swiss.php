<?php

namespace Unity\Bracket\Formats;

use Illuminate\Support\Collection;
use Random\Randomizer;
use Unity\Bracket\Bracket;
use Unity\Bracket\Format;
use Unity\Bracket\Matchup;
use Unity\Bracket\Source;
use Unity\Bracket\Standing;
use Unity\Bracket\Traits\BreaksTies;

/**
 * Teams with the same record play each other, round after round, and the same
 * two never twice when it can be avoided.
 */
class Swiss extends Format
{
    use BreaksTies;

    protected int $wins = 3;

    protected int $losses = 3;

    protected ?int $rounds = null;

    protected string $pairing = 'random';

    /** @var list<string> */
    protected array $tiebreakers = ['opponents'];

    /**
     * A team plays until it is through by this many wins or out by this many
     * losses.
     */
    public function until(int $wins, int $losses): static
    {
        [$this->wins, $this->losses, $this->rounds] = [$wins, $losses, null];

        return $this;
    }

    /**
     * Everybody plays this many rounds, whatever their record.
     */
    public function forRounds(int $rounds): static
    {
        $this->rounds = $rounds;

        return $this;
    }

    public function pairRandomly(): static
    {
        return $this->pair('random');
    }

    /**
     * The strongest of the teams with the same record meets the weakest.
     */
    public function pairBestWithWorst(): static
    {
        return $this->pair('best_with_worst');
    }

    /**
     * The strongest meets the second strongest.
     */
    public function pairNeighbours(): static
    {
        return $this->pair('neighbours');
    }

    public function arrange(Bracket $bracket): void
    {
        $spots = range(1, $bracket->spots()->count());

        foreach ($this->pairs([$spots], $bracket->luck()) as [$home, $away]) {
            $bracket->addMatch($bracket->spot($home), $away === null ? Source::nobody() : $bracket->spot($away));
        }
    }

    public function arrangeNextRound(Bracket $bracket, int $round): void
    {
        $records = $bracket->records();

        $pools = $records
            ->filter(fn (Standing $standing) => $this->rounds === null ? $this->isPlaying($standing) : $round <= $this->rounds)
            ->sortBy([fn (Standing $one, Standing $two) => [$two->wins, $one->losses, $one->position] <=> [$one->wins, $two->losses, $two->position]])
            ->groupBy(fn (Standing $standing) => "{$standing->wins}-{$standing->losses}")
            ->map(fn (Collection $pool) => $pool->pluck('team')->all())
            ->values()
            ->all();

        foreach ($this->pairs($pools, $bracket->luck(), $records) as [$home, $away]) {
            $bracket->addMatch($home, $away ?? Source::nobody())->inRound($round);
        }
    }

    /**
     * The better half plays the other one first, who exactly is no advantage.
     */
    public function bands(Bracket $bracket): array
    {
        $spots = $bracket->spots()->count();

        return array_chunk(range(1, $spots), max(1, (int) ceil($spots / 2)));
    }

    public function roundsToCome(Bracket $bracket): int
    {
        $rounds = $this->rounds ?? $this->wins + $this->losses - 1;

        return max($rounds - ($bracket->matches()->max(fn (Matchup $match) => $match->round()) ?? $rounds), 0);
    }

    /**
     * One win from going through, or one loss from going out.
     */
    public function isDecisive(Matchup $match): bool
    {
        if ($this->rounds !== null || $match->isBye()) {
            return false;
        }

        return collect($match->teams())->contains(function (int|string $team) use ($match): bool {
            $before = $match->bracket()->matches()->of($team)->filter(fn (Matchup $other) => $other->round() < $match->round());

            return $before->filter(fn (Matchup $other) => $other->winner() === $team)->count() >= $this->wins - 1
                || $before->filter(fn (Matchup $other) => $other->isFinished() && $other->winner() !== $team)->count() >= $this->losses - 1;
        });
    }

    public function allowsDraws(): bool
    {
        return $this->rounds !== null;
    }

    /**
     * The ones through first, then the ones still playing, then the ones out,
     * each by their record.
     */
    public function rank(Bracket $bracket): array
    {
        return $bracket->compare($bracket->records(), fn (Standing $standing) => match (true) {
            $this->rounds !== null => $standing->points,
            $this->isThrough($standing) => 2_000_000 - $standing->losses,
            $this->isPlaying($standing) => 1_000_000 + 1_000 * $standing->wins - $standing->losses,
            default => $standing->wins,
        });
    }

    /**
     * Whoever has enough wins, unless it is said how many.
     */
    public function pickQualified(Bracket $bracket): array
    {
        $through = $this->rounds === null ? $bracket->records()->filter($this->isThrough(...))->count() : 1;

        return $this->pick($bracket, $this->rank($bracket), $this->qualify ?? $through);
    }

    public function suggest(int $teams): array
    {
        return $teams < 8 ? [] : [(clone $this)->pairBestWithWorst()];
    }

    private function pair(string $pairing): static
    {
        $this->pairing = $pairing;

        return $this;
    }

    private function isThrough(Standing $standing): bool
    {
        return $standing->wins >= $this->wins;
    }

    private function isPlaying(Standing $standing): bool
    {
        return $standing->wins < $this->wins && $standing->losses < $this->losses;
    }

    /**
     * Pairs the pools, the best one first. One with an odd number sends its
     * last team down to the next pool. The last odd team of all has a bye,
     * nobody a second one while somebody has had none.
     *
     * @param  list<list<int|string>>  $pools
     * @param  Collection<int|string, Standing>|null  $records
     * @return list<array{int|string, int|string|null}>
     */
    private function pairs(array $pools, Randomizer $luck, ?Collection $records = null): array
    {
        $pairs = [];
        $byes = [];
        $down = [];

        foreach ($pools as $index => $pool) {
            $pool = [...$down, ...$pool];
            $down = [];

            if (count($pool) % 2 === 1 && $index < count($pools) - 1) {
                $down[] = array_pop($pool);
            } elseif (count($pool) % 2 === 1) {
                $sitting = collect($pool)->reverse()->first(fn (int|string $team) => ($records[$team]->byes ?? 0) === 0) ?? end($pool);
                $byes[] = [$sitting, null];
                $pool = array_values(array_diff($pool, [$sitting]));
            }

            array_push($pairs, ...$this->withoutRematch($pool, $luck, $records) ?? array_chunk($pool, 2));
        }

        return [...$pairs, ...$byes];
    }

    /**
     * @param  list<int|string>  $pool
     * @param  Collection<int|string, Standing>|null  $records
     * @return list<array{int|string, int|string}>|null
     */
    private function withoutRematch(array $pool, Randomizer $luck, ?Collection $records): ?array
    {
        if ($pool === []) {
            return [];
        }

        $first = array_shift($pool);

        $opponents = match ($this->pairing) {
            'random' => $luck->shuffleArray($pool),
            'best_with_worst' => array_reverse($pool),
            'neighbours' => $pool,
        };

        foreach ($opponents as $opponent) {
            if (isset($records[$first]->pointsAgainst[$opponent])) {
                continue;
            }

            $rest = $this->withoutRematch(array_values(array_diff($pool, [$opponent])), $luck, $records);

            if ($rest !== null) {
                return [[$first, $opponent], ...$rest];
            }
        }

        return null;
    }
}
