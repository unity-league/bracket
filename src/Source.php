<?php

namespace Unity\Bracket;

use Unity\Bracket\Exceptions\BracketException;

/**
 * Where a side of a match gets its team from. `Bracket::winnerOf()` and
 * the methods next to it make one.
 */
final readonly class Source
{
    public const SPOT = 'spot';

    public const TEAM = 'team';

    public const WINNER = 'winner';

    public const LOSER = 'loser';

    public const GROUP = 'group';

    public const NOBODY = 'nobody';

    public const OPEN = 'open';

    /**
     * @param  self::*  $kind
     * @param  int|string|null  $of  The spot, the team, the match or the group.
     * @param  int|null  $place  The place in the group.
     */
    public function __construct(
        public string $kind,
        public int|string|null $of = null,
        public ?int $place = null,
    ) {}

    public static function spot(int $spot): self
    {
        return new self(self::SPOT, $spot);
    }

    public static function team(int|string $team): self
    {
        return new self(self::TEAM, $team);
    }

    public static function winnerOf(Matchup $match): self
    {
        return new self(self::WINNER, $match->id);
    }

    public static function loserOf(Matchup $match): self
    {
        return new self(self::LOSER, $match->id);
    }

    public static function group(string $group, int $place): self
    {
        return new self(self::GROUP, $group, $place);
    }

    public static function nobody(): self
    {
        return new self(self::NOBODY);
    }

    public static function open(): self
    {
        return new self(self::OPEN);
    }

    public function isOpen(): bool
    {
        return $this->kind === self::OPEN;
    }

    /**
     * The match the team comes from, if it comes from one.
     */
    public function fromMatch(): ?string
    {
        return in_array($this->kind, [self::WINNER, self::LOSER], true) ? (string) $this->of : null;
    }

    /**
     * The group the team comes from, if it comes from one.
     */
    public function fromGroup(): ?string
    {
        return $this->kind === self::GROUP ? (string) $this->of : null;
    }

    /**
     * Reads what `toString()` has written.
     */
    public static function parse(string $source): self
    {
        [$kind, $of, $place] = [...explode(':', $source), null, null];

        return match ($kind) {
            self::SPOT => self::spot((int) $of),
            self::WINNER, self::LOSER => new self($kind, Matchup::idOf((int) $of)),
            self::GROUP => self::group((string) $of, (int) $place),
            self::TEAM => self::team((string) $of),
            self::NOBODY => self::nobody(),
            self::OPEN => self::open(),
            default => throw new BracketException("A team cannot come from [{$source}]."),
        };
    }

    /**
     * In short: `spot:3`, `winner:5` and `loser:5` of a match by its number,
     * `group:A:2`, `team:{id}`, `nobody` or `open`.
     */
    public function toString(): string
    {
        return match ($this->kind) {
            self::WINNER, self::LOSER => $this->kind.':'.Matchup::numberOf((string) $this->of),
            self::GROUP => "group:{$this->of}:{$this->place}",
            self::SPOT, self::TEAM => "{$this->kind}:{$this->of}",
            default => $this->kind,
        };
    }

    /**
     * @return array{kind: string, of: int|string|null, place: int|null}
     */
    public function toArray(): array
    {
        return ['kind' => $this->kind, 'of' => $this->of, 'place' => $this->place];
    }
}
