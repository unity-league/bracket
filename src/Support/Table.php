<?php

namespace Unity\Bracket\Support;

use Closure;
use Illuminate\Support\Collection;
use Unity\Bracket\Bracket;
use Unity\Bracket\Manager;
use Unity\Bracket\Standing;

/**
 * Orders teams by one number and breaks what stays level.
 *
 * Once a tiebreaker splits the level teams, each smaller group starts again
 * from the first one, so head to head counts only the matches among those who
 * are still level.
 *
 * @internal
 */
final class Table
{
    /**
     * @param  Collection<int, Standing>  $standings
     * @param  list<string>  $tiebreakers
     * @param  list<list<int|string>>  $settled  Orders set by hand, the last resort.
     */
    public function __construct(
        private readonly Collection $standings,
        private readonly array $tiebreakers,
        private readonly array $settled,
        private readonly Manager $manager,
    ) {}

    /**
     * Teams from the best, the level ones together.
     *
     * @param  Closure(Standing): (int|float)  $by
     * @return list<list<int|string>>
     */
    public function by(Closure $by): array
    {
        return collect($this->split($this->standings->sortBy('position'), $by))
            ->flatMap($this->breakTie(...))
            ->map(fn (Collection $level) => $level->pluck('team')->all())
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, Standing>  $level
     * @return list<Collection<int, Standing>>
     */
    private function breakTie(Collection $level): array
    {
        if ($level->count() < 2) {
            return [$level];
        }

        foreach ($this->tiebreakers as $tiebreaker) {
            $parts = $this->split($level, fn (Standing $standing) => $this->measure($tiebreaker, $standing, $level));

            if (count($parts) > 1) {
                return array_merge(...array_map($this->breakTie(...), $parts));
            }
        }

        foreach (array_reverse($this->settled) as $order) {
            if ($level->every(fn (Standing $standing) => in_array(Bracket::keyOf($standing->team), $order, true))) {
                return $level->sortBy(fn (Standing $standing) => array_search(Bracket::keyOf($standing->team), $order, true))->map(fn (Standing $standing) => collect([$standing]))->values()->all();
            }
        }

        return [$level];
    }

    /**
     * @param  Collection<int, Standing>  $level
     */
    private function measure(string $tiebreaker, Standing $standing, Collection $level): int|float
    {
        return match ($tiebreaker) {
            'headToHead' => collect($standing->pointsAgainst)->only($level->pluck('team'))->sum(),
            'scoreDifference' => $standing->difference(),
            'score' => $standing->scored,
            'wins' => $standing->wins,
            'walkovers' => -$standing->walkovers,
            'winTime' => $this->winTime($standing, $level),
            // How strong the opponents were, by the wins they have.
            'opponents' => $this->standings->filter(fn (Standing $other) => isset($standing->pointsAgainst[$other->team]))->sum('wins'),
            'averagePoints' => $standing->points / max($standing->played, 1),
            'averageScoreDifference' => $standing->difference() / max($standing->played, 1),
            default => $this->manager->tiebreakerNamed($tiebreaker)($standing, $level, $this->standings),
        };
    }

    /**
     * The average time of a won game, shorter is better. It says something only
     * when all the games the level teams have won have their time.
     *
     * @param  Collection<int, Standing>  $level
     */
    private function winTime(Standing $standing, Collection $level): float
    {
        $isKnown = $level->every(fn (Standing $standing) => $standing->winTimes !== [] && count($standing->winTimes) === $standing->scored);

        return $isKnown ? -array_sum($standing->winTimes) / count($standing->winTimes) : 0;
    }

    /**
     * @param  Collection<int, Standing>  $standings
     * @return list<Collection<int, Standing>>
     */
    private function split(Collection $standings, Closure $by): array
    {
        return $standings->groupBy(fn (Standing $standing) => sprintf('%.6F', $by($standing)))->sortKeysDesc(SORT_NUMERIC)->values()->all();
    }
}
