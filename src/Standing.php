<?php

namespace Unity\Bracket;

/**
 * Where a team stands and what it has done to get there. Teams that are level
 * share their places, e.g. 5 to 8 for the losers of the quarterfinals.
 */
class Standing
{
    public int $place = 0;

    public int $lastPlace = 0;

    /** Matches played, a bye is not one. */
    public int $played = 0;

    /** Byes included. */
    public int $wins = 0;

    public int $draws = 0;

    public int $losses = 0;

    public int $byes = 0;

    public int $forfeits = 0;

    /** Wins over a team that forfeited. */
    public int $walkovers = 0;

    public int $points = 0;

    public int $scored = 0;

    public int $conceded = 0;

    /** @var list<int> Seconds of the games it won, only the ones known. */
    public array $winTimes = [];

    /** @var array<int|string, int> Points taken from every opponent. */
    public array $pointsAgainst = [];

    /**
     * @param  int  $position  In the list of teams the bracket was drawn from.
     */
    public function __construct(
        public readonly int|string $team,
        public readonly int $position,
        public readonly ?string $group = null,
    ) {}

    public function isShared(): bool
    {
        return $this->place !== $this->lastPlace;
    }

    public function difference(): int
    {
        return $this->scored - $this->conceded;
    }

    /**
     * @internal
     */
    public function add(Matchup $match, Format $format): void
    {
        if ($match->isBye()) {
            $this->wins++;
            $this->byes++;
            $this->points += $format->pointsFor('bye');

            return;
        }

        if (! $match->isFinished()) {
            return;
        }

        [$mine, $theirs] = $match->home->team() === $this->team ? [$match->home, $match->away] : [$match->away, $match->home];

        $outcome = match (true) {
            $match->isForfeitedBy($this->team) => 'forfeit',
            $match->winner() === null => 'draw',
            default => $match->winner() === $this->team ? 'win' : 'loss',
        };

        $points = $format->pointsFor($outcome);

        $this->played++;
        $this->wins += (int) ($outcome === 'win');
        $this->draws += (int) ($outcome === 'draw');
        $this->losses += (int) in_array($outcome, ['loss', 'forfeit'], true);
        $this->forfeits += (int) ($outcome === 'forfeit');
        $this->walkovers += (int) ($outcome === 'win' && $match->isForfeitedBy($theirs->team()));
        $this->points += $points;
        array_push($this->winTimes, ...$match->timesOf($this->team));
        $this->scored += $mine->score() ?? 0;
        $this->conceded += $theirs->score() ?? 0;
        $this->pointsAgainst[$theirs->team()] = ($this->pointsAgainst[$theirs->team()] ?? 0) + $points;
    }
}
