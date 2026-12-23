<?php

namespace Unity\Bracket;

use Closure;
use Unity\Bracket\Enums\MatchStatus;
use Unity\Bracket\Exceptions\BracketException;

/**
 * A match of the bracket: who plays, how it ended and where it belongs.
 */
class Matchup
{
    public readonly Side $home;

    public readonly Side $away;

    private int $round = 1;

    /** A group, or a part of a bracket. */
    private ?string $section = null;

    private ?int $decidesPlace = null;

    /** Played only when the away team wins this match. */
    private ?string $condition = null;

    private bool $isDrawnLater = false;

    /** @var array{scores: list<array{int|string, int|null}>, winner: int|string|null, forfeits: list<int|string>, times?: list<array{int|string, list<int>}>}|null */
    private ?array $result = null;

    /** @var array{status: MatchStatus, home: int|string|false|null, away: int|string|false|null, winner: int|string|false|null, loser: int|string|false|null, counts: bool}|null */
    private ?array $outcome = null;

    /**
     * @internal Use `Bracket::addMatch()`.
     */
    public function __construct(
        private Bracket $bracket,
        public readonly string $id,
        Source $home,
        Source $away,
    ) {
        $this->home = new Side($this, $home);
        $this->away = new Side($this, $away);
    }

    /**
     * Matches are numbered in the order they were added, `5` for the id `M5`.
     */
    public function number(): int
    {
        return self::numberOf($this->id);
    }

    /**
     * @internal
     */
    public static function idOf(int $number): string
    {
        return "M{$number}";
    }

    /**
     * @internal
     */
    public static function numberOf(string $id): int
    {
        return (int) substr($id, 1);
    }

    // ------------------------------------------------------------------
    // How it ends
    // ------------------------------------------------------------------

    /**
     * The higher score wins. A level score is a draw where one is possible.
     */
    public function score(int $home, int $away): static
    {
        [$one, $two] = $this->teamsOrFail();

        return $this->end([[$one, $home], [$two, $away]], match ($home <=> $away) {
            1 => $one,
            -1 => $two,
            0 => null,
        });
    }

    public function wonBy(mixed $team): static
    {
        [$one, $two] = $this->teamsOrFail();

        return $this->end([[$one, null], [$two, null]], $this->playing($team));
    }

    /**
     * The other team wins. When both forfeit, nobody does.
     */
    public function forfeitedBy(mixed ...$teams): static
    {
        [$one, $two] = $this->teamsOrFail();
        $forfeits = array_map($this->playing(...), array_values($teams));
        $left = array_values(array_filter([$one, $two], fn (int|string $team) => ! in_array($team, $forfeits, true)));

        return $this->end([[$one, null], [$two, null]], $left[0] ?? null, $forfeits);
    }

    /**
     * How long the games each side has won took, in seconds. Goes after the
     * result: `$match->score(2, 1)->took([1935, 1680], [2110])`.
     *
     * @param  list<int>  $home
     * @param  list<int>  $away
     */
    public function took(array $home, array $away): static
    {
        if (! $this->isFinished()) {
            throw new BracketException("Match [{$this->id}] needs a result before its times.");
        }

        [$one, $two] = $this->teamsOrFail();
        $this->result['times'] = [[$one, $home], [$two, $away]];

        return $this;
    }

    /**
     * Forgets the result, the match is to be played again.
     */
    public function reopen(): static
    {
        $this->result = null;
        $this->bracket->changed();

        return $this;
    }

    // ------------------------------------------------------------------
    // How it stands
    // ------------------------------------------------------------------

    public function status(): MatchStatus
    {
        return $this->outcome()['status'];
    }

    public function isReady(): bool
    {
        return $this->status() === MatchStatus::READY;
    }

    public function isFinished(): bool
    {
        return $this->status() === MatchStatus::FINISHED;
    }

    public function isBye(): bool
    {
        return $this->status() === MatchStatus::BYE;
    }

    /**
     * Nothing more happens here.
     */
    public function isOver(): bool
    {
        return ! in_array($this->status(), [MatchStatus::WAITING, MatchStatus::READY], true);
    }

    /**
     * Whether somebody has entered a result, also when a team of it has been
     * replaced since. It counts again if the team comes back.
     */
    public function hasResult(): bool
    {
        return $this->result !== null;
    }

    /**
     * A team can go through or out by it, unlike by the others of the round.
     */
    public function isDecisive(): bool
    {
        return $this->bracket->format()->isDecisive($this);
    }

    public function winner(): int|string|null
    {
        return $this->known($this->outcome()['winner']);
    }

    public function loser(): int|string|null
    {
        return $this->known($this->outcome()['loser']);
    }

    /**
     * The teams known so far.
     *
     * @return list<int|string>
     */
    public function teams(): array
    {
        return array_values(array_filter([$this->home->team(), $this->away->team()], fn (int|string|null $team) => $team !== null));
    }

    public function has(mixed $team): bool
    {
        return in_array(Bracket::keyOf($team), [$this->outcome()['home'], $this->outcome()['away']], true);
    }

    public function isForfeitedBy(mixed $team): bool
    {
        return $this->isFinished() && in_array(Bracket::keyOf($team), $this->result['forfeits'], true);
    }

    /**
     * Later matches a change of this one can reach.
     */
    public function affects(): Matches
    {
        return $this->bracket->matchesAfter($this);
    }

    // ------------------------------------------------------------------
    // Where it belongs
    // ------------------------------------------------------------------

    public function round(): int
    {
        return $this->round;
    }

    /**
     * Rounds after this one in the same part of the bracket, 0 for the last.
     */
    public function roundsLeft(): int
    {
        return $this->bracket->matches()->in($this->section)->max(fn (self $match) => $match->round) - $this->round;
    }

    /**
     * The group or the part of the bracket: `A`, `upper`, `lower`.
     */
    public function section(): ?string
    {
        return $this->section;
    }

    /**
     * The place its winner takes, the loser takes the one after it.
     */
    public function place(): ?int
    {
        return $this->decidesPlace ?? $this->bracket->format()->placeOf($this);
    }

    /**
     * A name of the round that stays the same however many teams come: `final`,
     * `third_place`, or one the format gives it.
     */
    public function roundKey(): string
    {
        return match ($this->place()) {
            1 => 'final',
            3 => 'third_place',
            default => $this->bracket->format()->roundKey($this),
        };
    }

    public function isDrawnLater(): bool
    {
        return $this->isDrawnLater;
    }

    public function inRound(int $round): static
    {
        return $this->guard(fn () => $this->round = $round);
    }

    public function inGroup(?string $group): static
    {
        return $this->guard(fn () => $this->section = $group);
    }

    public function inUpperBracket(): static
    {
        return $this->inGroup(Bracket::UPPER);
    }

    public function inLowerBracket(): static
    {
        return $this->inGroup(Bracket::LOWER);
    }

    public function asFinal(): static
    {
        return $this->decidesPlace(1);
    }

    public function asThirdPlaceMatch(): static
    {
        return $this->decidesPlace(3);
    }

    /**
     * The winner takes this place and the loser the next one, null for a match
     * that decides none.
     */
    public function decidesPlace(?int $place): static
    {
        return $this->guard(fn () => $this->decidesPlace = $place);
    }

    public function onlyIfAwayWins(self $match): static
    {
        return $this->guard(fn () => $this->condition = $match->id);
    }

    /**
     * Takes the match out. Sides that waited for it are left open.
     */
    public function remove(): Bracket
    {
        return $this->bracket->withoutMatch($this);
    }

    public function bracket(): Bracket
    {
        return $this->bracket;
    }

    // ------------------------------------------------------------------
    // Inside
    // ------------------------------------------------------------------

    /**
     * Ids of the matches that have to end before this one is known.
     *
     * @return list<string>
     *
     * @internal
     */
    public function waitsFor(): array
    {
        return array_values(array_filter([$this->home->source()->fromMatch(), $this->away->source()->fromMatch(), $this->condition]));
    }

    /**
     * @return list<string>
     *
     * @internal
     */
    public function waitsForGroups(): array
    {
        return array_values(array_filter([$this->home->source()->fromGroup(), $this->away->source()->fromGroup()], fn (?string $group) => $group !== null));
    }

    /**
     * Makes a change and takes it back when it makes no sense.
     *
     * @internal
     */
    public function guard(Closure $change): static
    {
        $before = $this->toArray();

        $change();

        try {
            $this->bracket->guardAgainstLoop($this);
        } catch (BracketException $exception) {
            $this->fromArray($before);

            throw $exception;
        } finally {
            $this->bracket->changed();
        }

        return $this;
    }

    /**
     * @internal
     */
    public function teamOn(Side $side): int|string|null
    {
        return $this->known($this->outcome()[$side === $this->home ? 'home' : 'away']);
    }

    /**
     * @internal
     */
    public function scoreOf(Side $side): ?int
    {
        $outcome = $this->outcome();
        $team = $outcome[$side === $this->home ? 'home' : 'away'];

        return $outcome['counts'] ? collect($this->result['scores'])->firstWhere(fn (array $score) => $score[0] === $team)[1] : null;
    }

    /**
     * @return list<int>
     *
     * @internal
     */
    public function timesOf(int|string $team): array
    {
        return $this->isFinished() ? collect($this->result['times'] ?? [])->firstWhere(fn (array $times) => $times[0] === $team)[1] ?? [] : [];
    }

    /**
     * Who plays and what comes out of it. A team is its key, false is nobody
     * and null is not known yet.
     *
     * @return array{status: MatchStatus, home: int|string|false|null, away: int|string|false|null, winner: int|string|false|null, loser: int|string|false|null, counts: bool}
     *
     * @internal
     */
    public function outcome(): array
    {
        return $this->outcome ??= $this->workOut();
    }

    /**
     * @internal
     */
    public function forgetOutcome(): void
    {
        $this->outcome = null;
    }

    /**
     * @internal
     */
    public function markDrawnLater(): void
    {
        $this->isDrawnLater = true;
    }

    /**
     * @internal
     */
    public function forgetMatch(string $id): void
    {
        foreach ([$this->home, $this->away] as $side) {
            $side->rewrite(fn (Source $source) => $source->fromMatch() === $id ? Source::open() : $source);
        }

        $this->condition = $this->condition === $id ? null : $this->condition;
    }

    /**
     * @internal
     */
    public function copyFor(Bracket $bracket): self
    {
        $copy = clone $this;
        $copy->bracket = $bracket;
        $copy->outcome = null;

        return $copy;
    }

    public function __clone()
    {
        $this->home = $this->home->copyFor($this);
        $this->away = $this->away->copyFor($this);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'home' => $this->home->toArray(),
            'away' => $this->away->toArray(),
            'round' => $this->round,
            'section' => $this->section,
            'decidesPlace' => $this->decidesPlace,
            'condition' => $this->condition,
            'isDrawnLater' => $this->isDrawnLater,
            'result' => $this->result,
        ];
    }

    /**
     * @param  array<string, mixed>  $match
     *
     * @internal
     */
    public function fromArray(array $match): static
    {
        $this->home->fromArray($match['home']);
        $this->away->fromArray($match['away']);

        foreach (['round', 'section', 'decidesPlace', 'condition', 'isDrawnLater', 'result'] as $property) {
            $this->{$property} = $match[$property];
        }

        return $this;
    }

    /**
     * @return array{status: MatchStatus, home: int|string|false|null, away: int|string|false|null, winner: int|string|false|null, loser: int|string|false|null, counts: bool}
     */
    private function workOut(): array
    {
        $isNeeded = $this->isNeeded();
        $home = $isNeeded === true ? $this->bracket->follow($this->home->source()) : null;
        $away = $isNeeded === true ? $this->bracket->follow($this->away->source()) : null;

        $counts = $this->result !== null
            && $home !== $away
            && in_array($home, array_column($this->result['scores'], 0), true)
            && in_array($away, array_column($this->result['scores'], 0), true);

        $status = match (true) {
            $isNeeded === false, $home === false && $away === false => MatchStatus::CANCELLED,
            $home === null || $away === null => MatchStatus::WAITING,
            // A team cannot play itself, somebody has to put another one in.
            $home === $away => MatchStatus::WAITING,
            $home === false || $away === false => $this->bracket->format()->countsByes() ? MatchStatus::BYE : MatchStatus::CANCELLED,
            default => $counts ? MatchStatus::FINISHED : MatchStatus::READY,
        };

        [$winner, $loser] = match ($status) {
            MatchStatus::FINISHED => $this->result['winner'] === null
                ? [false, false]
                : [$this->result['winner'], $this->result['winner'] === $home ? $away : $home],
            MatchStatus::BYE => [$home === false ? $away : $home, false],
            MatchStatus::CANCELLED => [false, false],
            // Whoever comes against nobody goes on, and nobody loses to them.
            MatchStatus::WAITING => [null, $home === false || $away === false ? false : null],
            MatchStatus::READY => [null, null],
        };

        return ['status' => $status, 'home' => $home, 'away' => $away, 'winner' => $winner, 'loser' => $loser, 'counts' => $counts];
    }

    /**
     * Whether its condition was met, null while that is not known.
     */
    private function isNeeded(): ?bool
    {
        if ($this->condition === null) {
            return true;
        }

        $match = $this->bracket->match($this->condition);

        return $match->isOver() ? $match->winner() !== null && $match->winner() === $match->away->team() : null;
    }

    /**
     * @return array{int|string, int|string}
     */
    private function teamsOrFail(): array
    {
        $teams = array_map(Bracket::keyOf(...), $this->teams());

        return count(array_unique($teams)) === 2 ? $teams : throw new BracketException("Match [{$this->id}] needs two teams before it has a result.");
    }

    private function playing(mixed $team): int|string
    {
        return $this->has($team) ? Bracket::keyOf($team) : throw new BracketException('Team ['.Bracket::keyOf($team)."] does not play match [{$this->id}].");
    }

    private function known(int|string|false|null $team): int|string|null
    {
        return $team === false ? null : $team;
    }

    /**
     * @param  list<array{int|string, int|null}>  $scores
     * @param  list<int|string>  $forfeits
     */
    private function end(array $scores, int|string|null $winner, array $forfeits = []): static
    {
        $isDraw = $winner === null && $forfeits === [];

        if ($isDraw && ($this->place() !== null || $this->bracket->isWaitingFor($this) || ! $this->bracket->format()->allowsDraws())) {
            throw new BracketException("Match [{$this->id}] needs a winner.");
        }

        $this->result = ['scores' => $scores, 'winner' => $winner, 'forfeits' => $forfeits];
        $this->bracket->changed();

        return $this;
    }
}
