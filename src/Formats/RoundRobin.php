<?php

namespace Unity\Bracket\Formats;

use Illuminate\Support\Collection;
use Unity\Bracket\Bracket;
use Unity\Bracket\Exceptions\BracketException;
use Unity\Bracket\Format;
use Unity\Bracket\Standing;
use Unity\Bracket\Tie;
use Unity\Bracket\Traits\BreaksTies;

/**
 * Everybody plays everybody in their group, once or more times.
 */
class RoundRobin extends Format
{
    use BreaksTies;

    private const USUAL_SIZE = 4;

    /** Null when the number follows from the teams. */
    protected ?int $groups = 1;

    protected int $groupSize = self::USUAL_SIZE;

    protected string $split = 'evenly';

    /** @var array<string, int>|null Teams in every group, when the groups are given. */
    protected ?array $sizes = null;

    protected int $meetings = 1;

    /**
     * Splits the teams into this many groups, into as many as suits them when
     * no number is given, or into the ones given with their teams:
     * `['A' => [$one, $two], 'B' => [$three, $four, $five]]`.
     *
     * @param  int|array<string, iterable<mixed>>|null  $groups
     */
    public function groups(int|array|null $groups = null): static
    {
        if (! is_array($groups)) {
            $this->groups = $groups;
            $this->groupSize = self::USUAL_SIZE;
            $this->sizes = null;

            return $this;
        }

        $groups = collect($groups)->map(fn (iterable $teams) => collect($teams)->map(Bracket::keyOf(...))->values());

        $this->sizes = $groups->map->count()->all();
        $this->groups = count($this->sizes);
        $this->teams($groups->flatten()->all());

        return $this;
    }

    /**
     * Splits the teams into groups of about this many.
     */
    public function groupsOf(int $teams): static
    {
        [$this->groups, $this->groupSize, $this->sizes] = [null, $teams, null];

        return $this;
    }

    /**
     * The strongest team of one group meets the weakest second one: A B B A.
     * Groups are split this way unless told otherwise.
     */
    public function splitEvenly(): static
    {
        return $this->split('evenly');
    }

    /**
     * One after another like cards: A B A B.
     */
    public function splitLikeCards(): static
    {
        return $this->split('cards');
    }

    /**
     * The first ones to the first group: A A B B.
     */
    public function splitInOrder(): static
    {
        return $this->split('order');
    }

    /**
     * Everybody meets everybody twice, once on each side.
     */
    public function withRematches(): static
    {
        return $this->meetings(2);
    }

    /**
     * How many times everybody meets everybody.
     */
    public function meetings(int $times): static
    {
        $this->meetings = $times;

        return $this;
    }

    public function arrange(Bracket $bracket): void
    {
        foreach ($this->spotsByGroup($bracket->spots()) as $group => $spots) {
            $round = 1;

            for ($meeting = 1; $meeting <= $this->meetings; $meeting++) {
                foreach ($this->rounds($spots->all()) as $pairs) {
                    foreach ($pairs as $pair) {
                        $bracket->addMatch(...$meeting % 2 === 1 ? $pair : array_reverse($pair))->inRound($round)->inGroup((string) $group);
                    }

                    $round++;
                }
            }
        }
    }

    public function countsByes(): bool
    {
        return false;
    }

    public function allowsDraws(): bool
    {
        return true;
    }

    /**
     * Teams with the same place in different groups are level, they never
     * played each other.
     */
    public function rank(Bracket $bracket): array
    {
        $tiers = [];

        foreach ($this->tables($bracket) as $table) {
            $place = 1;

            foreach ($table as $tier) {
                $tiers[$place] = [...$tiers[$place] ?? [], ...$tier];
                $place += count($tier);
            }
        }

        ksort($tiers);

        return array_values($tiers);
    }

    /**
     * The same number goes on from every group. Places left over go to the
     * best of the next ones, compared across the groups.
     */
    public function pickQualified(Bracket $bracket): array
    {
        $tables = $this->tables($bracket);
        $fromEach = intdiv($this->qualify ?? 1, max($tables->count(), 1));
        $left = ($this->qualify ?? 1) % max($tables->count(), 1);

        $picked = [];
        $next = [];

        foreach ($tables as $table) {
            $place = 1;

            foreach ($table as $tier) {
                $last = $place + count($tier) - 1;

                if ($last <= $fromEach) {
                    $picked[$place] = [...$picked[$place] ?? [], ...$tier];
                } elseif ($place <= $fromEach) {
                    $ties[] = new Tie($bracket, $tier, $fromEach - $place + 1);
                } elseif ($left > 0 && $place === $fromEach + 1) {
                    count($tier) === 1 ? $next[] = $tier[0] : $ties[] = new Tie($bracket, $tier, 1);
                }

                $place = $last + 1;
            }
        }

        ksort($picked);

        // Groups can differ in size, so only averages are fair across them.
        $across = fn (array $teams) => $bracket->compare(
            $bracket->records()->only($teams),
            fn (Standing $standing) => $standing->points / max($standing->played, 1),
            ['averageScoreDifference'],
        );

        if (isset($ties)) {
            return [...array_values($picked), ...$ties];
        }

        return [...collect($picked)->flatMap($across), ...$this->pick($bracket, $across($next), $left)];
    }

    /**
     * As many as there are groups, one team of each band goes to each.
     */
    public function bands(Bracket $bracket): array
    {
        return array_chunk(range(1, $bracket->spots()->count()), max($bracket->groups()->count(), 1));
    }

    public function suggest(int $teams): array
    {
        $suggestions = $teams >= 3 && $teams <= 8 ? [$this] : [];

        for ($groups = 2; $groups <= intdiv($teams, 3); $groups++) {
            if ((int) ceil($teams / $groups) <= 6) {
                $suggestions[] = (clone $this)->groups($groups);
            }
        }

        return $suggestions;
    }

    private function split(string $split): static
    {
        $this->split = $split;

        return $this;
    }

    /**
     * @return Collection<string, list<list<int|string>>>
     */
    private function tables(Bracket $bracket): Collection
    {
        return $bracket->records()->groupBy('group')->sortKeys()->map(fn (Collection $records) => $bracket->compare($records));
    }

    /**
     * @return Collection<string, Collection>
     */
    private function spotsByGroup(Collection $spots): Collection
    {
        if ($this->sizes !== null) {
            return collect($this->sizes)->map(fn (int $size) => $spots->splice(0, $size)->values());
        }

        $groups = $this->groups ?? max(1, (int) round($spots->count() / $this->groupSize));

        if ($groups < 1 || $spots->count() < 2 * $groups) {
            throw new BracketException("{$spots->count()} teams cannot make {$groups} groups of at least 2.");
        }

        $names = collect(range(1, $groups))->reduce(function (array $names): array {
            $last = end($names);

            return [...$names, $last === false ? 'A' : ++$last];
        }, []);

        return $spots->groupBy(fn ($spot, int $index) => $names[match ($this->split) {
            'evenly' => intdiv($index, $groups) % 2 === 0 ? $index % $groups : $groups - 1 - $index % $groups,
            'cards' => $index % $groups,
            'order' => intdiv($index * $groups, $spots->count()),
        }])->sortKeys();
    }

    /**
     * The circle method: the first one stays, the others rotate around. With
     * an odd number somebody sits every round out.
     *
     * @template TSpot
     *
     * @param  list<TSpot>  $spots
     * @return list<list<array{TSpot, TSpot}>>
     */
    private function rounds(array $spots): array
    {
        if (count($spots) % 2 === 1) {
            $spots[] = null;
        }

        $count = count($spots);
        $rounds = [];

        for ($round = 1; $round < $count; $round++) {
            $pairs = [];

            for ($index = 0; $index < $count / 2; $index++) {
                $pairs[] = [$spots[$index], $spots[$count - 1 - $index]];
            }

            $rounds[] = array_filter($pairs, fn (array $pair) => ! in_array(null, $pair, true));
            $spots = [$spots[0], $spots[$count - 1], ...array_slice($spots, 1, $count - 2)];
        }

        return $rounds;
    }
}
