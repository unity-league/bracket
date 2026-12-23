<?php

namespace Unity\Bracket\Facades;

use Illuminate\Support\Facades\Facade;
use Unity\Bracket\Manager;

/**
 * @method static \Unity\Bracket\Draft create(iterable|int $teams)
 * @method static \Unity\Bracket\Bracket load(array $stored)
 * @method static \Illuminate\Support\Collection<int, \Unity\Bracket\Format> suggest(iterable|int $teams)
 * @method static \Unity\Bracket\Source winnerOf(\Unity\Bracket\Matchup $match)
 * @method static \Unity\Bracket\Source loserOf(\Unity\Bracket\Matchup $match)
 * @method static \Unity\Bracket\Source winnerOfGroup(string $group)
 * @method static \Unity\Bracket\Source fromGroup(string $group, int $place)
 * @method static \Unity\Bracket\Source nobody()
 * @method static \Unity\Bracket\Manager extend(string $name, string $format)
 * @method static \Unity\Bracket\Manager breakTiesUsing(string $name, \Closure $tiebreaker)
 *
 * @see Manager
 */
class Bracket extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'unity.bracket';
    }
}
