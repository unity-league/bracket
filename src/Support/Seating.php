<?php

namespace Unity\Bracket\Support;

use Unity\Bracket\Bracket;
use Unity\Bracket\Matchup;
use Unity\Bracket\Side;
use Unity\Bracket\Source;

/**
 * Finds a spot for every team that has come from another bracket. Whatever the
 * format, the later two teams should meet, the later their spots do: the ones
 * who have already played each other, and the better they both are.
 *
 * @internal
 */
final class Seating
{
    /** @var array<int, array<int, int>> The first round two spots can meet in. */
    private array $meetings = [];

    /** @var array<int, array<int, array{int, int}>> By the ranks of two teams: whether they have met, how strong a pair they are. */
    private array $reasons = [];

    private readonly int $rounds;

    /** @var array<string, array{list<int>, list<int>}> */
    private array $reached = [];

    public function __construct(private readonly Bracket $bracket)
    {
        $this->rounds = $bracket->matches()->max(fn (Matchup $match) => $match->round()) ?? 0;

        foreach ($bracket->matches() as $match) {
            [$home, $away] = $this->spotsOf($match);

            foreach ($home as $one) {
                foreach ($away as $two) {
                    if ($one !== $two) {
                        $this->meetings[$one][$two] = $this->meetings[$two][$one] = min($this->meetings[$one][$two] ?? PHP_INT_MAX, $match->round());
                    }
                }
            }
        }
    }

    /**
     * The teams in the order of the spots they should have.
     *
     * @param  list<int|string>  $teams  From the best.
     * @param  array<int|string, array<int|string, true>>  $met  Who has played whom.
     * @param  bool  $byChance  Any team can have any spot, not only one worth the same.
     * @return list<int|string>
     */
    public function order(array $teams, array $met, bool $byChance): array
    {
        $this->weigh($teams, $met);

        $bands = $this->bands(count($teams), $byChance);
        $best = null;

        // Trading only two at a time can end in a dead end, chance starts elsewhere.
        for ($try = 0; $try < ($byChance ? 5 : 1); $try++) {
            $ranks = range(1, count($teams));

            if ($byChance) {
                foreach ($bands as $band) {
                    $shuffled = $this->bracket->luck()->shuffleArray($band);

                    foreach ($band as $index => $spot) {
                        $ranks[$spot - 1] = $shuffled[$index];
                    }
                }
            }

            $ranks = $this->settle($ranks, $bands);
            $cost = $this->cost($ranks);

            if ($best === null || $cost < $best[0]) {
                $best = [$cost, $ranks];
            }
        }

        return array_map(fn (int $rank) => $teams[$rank - 1], $best[1]);
    }

    /**
     * Trades spots within the bands as long as it helps.
     *
     * @param  list<int>  $ranks  The rank of the team on every spot.
     * @param  list<list<int>>  $bands
     * @return list<int>
     */
    private function settle(array $ranks, array $bands): array
    {
        do {
            $isBetter = false;

            foreach ($bands as $band) {
                foreach ($band as $index => $one) {
                    foreach (array_slice($band, $index + 1) as $two) {
                        $traded = $ranks;
                        [$traded[$one - 1], $traded[$two - 1]] = [$ranks[$two - 1], $ranks[$one - 1]];

                        if ($this->cost($traded, [$one, $two]) < $this->cost($ranks, [$one, $two])) {
                            $ranks = $traded;
                            $isBetter = true;
                        }
                    }
                }
            }
        } while ($isBetter);

        return $ranks;
    }

    /**
     * What is wrong with the spots, the worst first: how many pairs that should
     * not can meet at all, how early the best two do, then how many pairs in
     * the first round, in the second one…
     *
     * @param  list<int>  $ranks
     * @param  list<int>|null  $spots  Only the pairs of these.
     * @return list<int>
     */
    private function cost(array $ranks, ?array $spots = null): array
    {
        $cost = array_fill(0, 2 * $this->rounds + 3, 0);

        foreach ($spots ?? range(1, count($ranks)) as $one) {
            foreach ($this->meetings[$one] ?? [] as $two => $round) {
                if ($two > count($ranks)) {
                    continue;
                }

                [$haveMet, $strength] = $this->reasons[$ranks[$one - 1]][$ranks[$two - 1]];

                $cost[0] += $haveMet;
                $cost[1] += $strength;
                $cost[2] += $ranks[$one - 1] + $ranks[$two - 1] === 3 ? $this->rounds - $round : 0;
                $cost[2 * $round + 1] += $haveMet;
                $cost[2 * $round + 2] += $strength;
            }
        }

        return $cost;
    }

    /**
     * A pair is as strong as many times both are in the better half: of all,
     * of that half, and so on to the best two.
     *
     * @param  list<int|string>  $teams
     * @param  array<int|string, array<int|string, true>>  $met
     */
    private function weigh(array $teams, array $met): void
    {
        foreach ($teams as $one => $team) {
            foreach ($teams as $two => $other) {
                $strength = 0;

                for ($half = intdiv(count($teams), 2); $half >= 2; $half = intdiv($half, 2)) {
                    $strength += (int) (max($one, $two) < $half);
                }

                $this->reasons[$one + 1][$two + 1] = [(int) isset($met[$team][$other]), $strength];
            }
        }
    }

    /**
     * Spots whose teams can trade. A spot with a bye stays with the best ones.
     *
     * @return list<list<int>>
     */
    private function bands(int $teams, bool $byChance): array
    {
        $bands = $byChance ? [range(1, $teams)] : $this->bracket->format()->bands($this->bracket);
        $byes = $this->bracket->matches()
            ->filter(fn (Matchup $match) => in_array(Source::NOBODY, [$match->home->source()->kind, $match->away->source()->kind], true) || $match->isBye())
            ->flatMap(fn (Matchup $match) => array_merge(...$this->spotsOf($match)))
            ->all();

        return collect($bands)
            ->map(fn (array $band) => array_filter($band, fn (int $spot) => $spot <= $teams))
            ->flatMap(fn (array $band) => [array_values(array_intersect($band, $byes)), array_values(array_diff($band, $byes))])
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Spots whose teams can come to each side of the match.
     *
     * @return array{list<int>, list<int>}
     */
    private function spotsOf(Matchup $match): array
    {
        return $this->reached[$match->id] ??= array_map(fn (Side $side) => match ($side->source()->kind) {
            Source::SPOT => [(int) $side->source()->of],
            Source::WINNER, Source::LOSER => array_merge(...$this->spotsOf($this->bracket->match((string) $side->source()->of))),
            Source::GROUP => $this->bracket->matches()->in((string) $side->source()->of)
                ->flatMap(fn (Matchup $other) => array_merge(...$this->spotsOf($other)))->unique()->values()->all(),
            default => [],
        }, [$match->home, $match->away]);
    }
}
