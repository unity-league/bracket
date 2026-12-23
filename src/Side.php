<?php

namespace Unity\Bracket;

/**
 * One side of a match: which team is there, where it comes from, and the way
 * to put another one in.
 */
class Side
{
    /** Set by hand, in force instead of the original source. */
    private ?Source $assigned = null;

    public function __construct(
        private readonly Matchup $match,
        private Source $source,
    ) {}

    /**
     * The team, or null while nobody is known.
     */
    public function team(): int|string|null
    {
        return $this->match->teamOn($this);
    }

    public function score(): ?int
    {
        return $this->match->scoreOf($this);
    }

    public function source(): Source
    {
        return $this->assigned ?? $this->source;
    }

    public function isAssigned(): bool
    {
        return $this->assigned !== null;
    }

    /**
     * Puts a team here by hand, or lets it come from somewhere else. It stays
     * whatever happens in the matches before.
     */
    public function assign(mixed $team): Matchup
    {
        return $this->match->guard(fn () => $this->assigned = $this->match->bracket()->sourceOf($team));
    }

    /**
     * Takes back what was set by hand.
     */
    public function restore(): Matchup
    {
        return $this->match->guard(fn () => $this->assigned = null);
    }

    /**
     * Trades whoever comes here with another side, the rest stays.
     */
    public function swapWith(self $other): Matchup
    {
        [$mine, $theirs] = [$this->source(), $other->source()];

        $other->assign($mine);

        return $this->assign($theirs);
    }

    /**
     * Rewrites the source itself, e.g. when its match is gone.
     *
     * @param  callable(Source): Source  $callback
     *
     * @internal
     */
    public function rewrite(callable $callback): void
    {
        $this->source = $callback($this->source);
        $this->assigned = $this->assigned === null ? null : $callback($this->assigned);
    }

    /**
     * @internal
     */
    public function copyFor(Matchup $match): self
    {
        $copy = new self($match, $this->source);
        $copy->assigned = $this->assigned;

        return $copy;
    }

    /**
     * @return array{source: array<string, mixed>, assigned: array<string, mixed>|null}
     */
    public function toArray(): array
    {
        return ['source' => $this->source->toArray(), 'assigned' => $this->assigned?->toArray()];
    }

    /**
     * @param  array{source: array<string, mixed>, assigned: array<string, mixed>|null}  $side
     *
     * @internal
     */
    public function fromArray(array $side): void
    {
        $this->source = new Source(...$side['source']);
        $this->assigned = $side['assigned'] === null ? null : new Source(...$side['assigned']);
    }
}
