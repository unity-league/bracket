<?php

use Unity\Bracket\Enums\MatchStatus;
use Unity\Bracket\Exceptions\BracketException;
use Unity\Bracket\Facades\Bracket;
use Unity\Bracket\Matchup;

/**
 * Semifinals 1 v 4 and 2 v 3, and the final.
 *
 * @return array{Bracket, Matchup, Matchup, Matchup}
 */
function fourTeams(): array
{
    $bracket = Bracket::create(range(1, 4))->singleElimination()->draw();

    return [$bracket, ...$bracket->round(1)->values(), $bracket->final()];
}

test('a corrected result reaches the next match and the old one there stops counting', function () {
    [$bracket, $one, $two, $final] = fourTeams();
    $one->wonBy(1);
    $two->wonBy(2);
    $final->wonBy(1);

    expect($one->affects()->all())->toBe([$final->id => $final]);

    $one->wonBy(4);
    expect($final->home->team())->toBe(4)
        ->and($final->isReady())->toBeTrue()
        ->and($final->isFinished())->toBeFalse();

    $one->wonBy(1);
    expect($final->winner())->toBe(1)
        ->and($final->isFinished())->toBeTrue();
});

test('a swiss match affects the rounds drawn after it', function () {
    $bracket = Bracket::create(range(1, 8))->swiss()->draw();
    $bracket->matches()->each(fn (Matchup $match) => $match->wonBy($match->home->team()));

    expect($bracket->hasNextRound())->toBeTrue();
    $bracket->drawNextRound();

    expect($bracket->round(1)->first()->affects()->all())->toBe($bracket->round(2)->all())
        ->and($bracket->hasNextRound())->toBeFalse()
        ->and($bracket->undrawRound(2)->matches())->toHaveCount(4)
        ->and($bracket->hasNextRound())->toBeTrue();
});

test('a bracket made for more teams gives byes to the ones who came', function () {
    $bracket = Bracket::create(8)->singleElimination()->draw();
    expect($bracket->round(1)->first()->status())->toBe(MatchStatus::WAITING);

    $bracket->fill(['a', 'b', 'c', 'd', 'e']);
    expect($bracket->matches()->byes())->toHaveCount(3);

    $bracket->fill(['a', 'b', 'c', 'd'])->redraw();
    expect($bracket->matches())->toHaveCount(3)->and($bracket->matches()->byes())->toBeEmpty();
});

test('a redraw can set the format up another way', function () {
    $bracket = Bracket::create(range(1, 6))->roundRobin()->draw();

    expect($bracket->redraw(fn ($format) => $format->groups(2))->groups()->all())->toBe(['A', 'B']);
});

test('two teams trade places in the whole bracket', function () {
    [$bracket, $one, $two] = fourTeams();
    $bracket->swap(1, 3);

    expect($one->teams())->toBe([3, 4])->and($two->teams())->toBe([2, 1]);
});

test('two sides trade who comes there', function () {
    [, $one, $two] = fourTeams();
    $one->away->swapWith($two->away);

    expect($one->teams())->toBe([1, 3])->and($two->teams())->toBe([2, 4]);
});

test('an assigned team stays until the side is restored', function () {
    [, $one, , $final] = fourTeams();
    $final->home->assign(4);
    $one->wonBy(1);

    expect($final->home->team())->toBe(4)->and($final->home->isAssigned())->toBeTrue();

    $final->home->restore();
    expect($final->home->team())->toBe(1);
});

test('a shuffle leaves the excepted teams where they are', function () {
    $draft = Bracket::create(range(1, 30))->shuffle(except: [1, 2]);
    $bracket = $draft->singleElimination()->draw();

    expect($bracket->teams()->take(2)->all())->toBe([1, 2])
        ->and($bracket->teams()->all())->not->toBe(range(1, 30))
        ->and($bracket->shuffle(except: [30])->teams()->sort()->values()->all())->toBe(range(1, 30));
});

test('a bracket written from blank runs like a drawn one', function () {
    $bracket = Bracket::create(['a', 'b', 'c'])->blank();
    $playIn = $bracket->addMatch('b', 'c');
    $final = $bracket->addMatch('a', Bracket::winnerOf($playIn))->inRound(2)->asFinal();

    $playIn->wonBy('c');
    $final->wonBy('c');

    expect($bracket->champion())->toBe('c')
        ->and($bracket->standings()->pluck('team')->all())->toBe(['c', 'a', 'b'])
        ->and($bracket->redraw()->matches())->toHaveCount(2);
});

test('winners of groups can meet in a final', function () {
    $bracket = Bracket::create(['a', 'b', 'c', 'd'])->blank();
    $groupA = $bracket->addMatch('a', 'b')->inGroup('A');
    $groupB = $bracket->addMatch('c', 'd')->inGroup('B');
    $final = $bracket->addMatch(Bracket::winnerOfGroup('A'), Bracket::winnerOfGroup('B'))->inRound(2)->asFinal();

    $groupA->wonBy('b');
    expect($final->status())->toBe(MatchStatus::WAITING);

    $groupB->wonBy('c');
    expect($final->teams())->toBe(['b', 'c'])->and($groupA->affects()->all())->toBe([$final->id => $final]);
});

test('removing a match leaves the sides that waited for it open', function () {
    [$bracket, $one, , $final] = fourTeams();
    $one->remove();

    expect($bracket->matches()->incomplete()->all())->toBe([$final->id => $final])
        ->and($bracket->benched()->all())->toBe([1, 4]);
});

test('a match cannot wait for its own result', function () {
    [, $one, , $final] = fourTeams();

    expect(fn () => $one->home->assign(Bracket::winnerOf($final)))->toThrow(BracketException::class)
        ->and($one->home->team())->toBe(1);
});

test('a team that plays twice in a round is double booked', function () {
    [$bracket, , $two] = fourTeams();
    $two->home->assign(1);

    expect($bracket->doubleBooked()->all())->toBe([1])->and($bracket->benched()->all())->toBe([2]);
});

test('a team against itself waits for another one', function () {
    [$bracket, $one] = fourTeams();
    $one->away->assign(1);

    expect($one->isReady())->toBeFalse()
        ->and($bracket->doubleBooked()->all())->toBe([1])
        ->and($bracket->rehearse()->isFinished())->toBeFalse();
});

test('a result has to make sense', function (Closure $play) {
    $play(...fourTeams());
})->with([
    'the teams are not known yet' => [fn ($bracket, $one, $two, $final) => $final->score(1, 0)],
    'the team plays another match' => [fn ($bracket, $one) => $one->wonBy(2)],
    'a semifinal without a winner' => [fn ($bracket, $one) => $one->score(1, 1)],
])->throws(BracketException::class);

test('a forfeit sends the other team on, and nobody when both forfeit', function () {
    [$bracket, $one, $two, $final] = fourTeams();
    $one->forfeitedBy(1);
    $two->forfeitedBy(2, 3);

    expect($one->winner())->toBe(4)
        ->and($final->isBye())->toBeTrue()
        ->and($bracket->champion())->toBe(4);
});

test('somebody can settle a final nobody won', function () {
    [$bracket, $one, $two, $final] = fourTeams();
    $one->wonBy(1);
    $two->wonBy(2);
    $final->forfeitedBy(1, 2);

    expect($bracket->champion())->toBeNull();

    $bracket->ties()->sole()->settle([2, 1]);
    expect($bracket->champion())->toBe(2)->and($bracket->qualified()->all())->toBe([2]);
});

test('a reopened match is to be played again', function () {
    [, $one, , $final] = fourTeams();
    $one->score(home: 2, away: 1);
    expect([$one->home->score(), $one->away->score()])->toBe([2, 1])->and($final->home->team())->toBe(1);

    $one->reopen();
    expect($one->isReady())->toBeTrue()->and($final->home->team())->toBeNull();
});

test('head to head decides before the score', function () {
    $bracket = Bracket::create(['a', 'b', 'c', 'd'])->blank();
    $bracket->addMatch('a', 'b')->score(1, 0);
    $bracket->addMatch('c', 'a')->score(1, 0);
    $bracket->addMatch('a', 'd')->score(1, 0);
    $bracket->addMatch('b', 'c')->score(3, 0);
    $bracket->addMatch('b', 'd')->score(3, 0);
    $bracket->addMatch('d', 'c')->score(1, 0);

    expect($bracket->standings()->pluck('team')->all())->toBe(['a', 'b', 'd', 'c']);
});

test('a tie over the line waits for somebody to settle it', function () {
    $bracket = Bracket::create(['a', 'b', 'c'])->roundRobin()->qualify(1)->draw();
    $winners = ['a-b' => 'a', 'b-c' => 'b', 'a-c' => 'c'];
    $bracket->matches()->each(fn (Matchup $match) => $match->wonBy($winners[collect($match->teams())->sort()->implode('-')]));

    $tie = $bracket->ties()->sole();

    expect($bracket->qualified())->toBeEmpty()
        ->and($tie)->teams->toBe(['a', 'b', 'c'])->places->toBe(1);

    $tie->settle(['c', 'a', 'b']);
    expect($bracket->qualified()->all())->toBe(['c'])->and($bracket->ties())->toBeEmpty();
});

test('a place left over goes to the best of the next ones across the groups', function () {
    $bracket = Bracket::create(range(1, 8))->roundRobin()->groups(2)->qualify(3)->draw();

    foreach ($bracket->matches() as $match) {
        $margin = $match->has(3) ? 5 : 1;
        $match->score(...$match->home->team() < $match->away->team() ? [$margin, 0] : [0, $margin]);
    }

    expect($bracket->group('A')->pluck('team')->all())->toBe([1, 4, 5, 8])
        // Of the two winners the one with the better score is first.
        ->and($bracket->qualified()->all())->toBe([2, 1, 3]);
});

test('a stored bracket goes on where it stopped', function () {
    $bracket = Bracket::create(['10', 'x', 3, 4])->roundRobin()->withRematches()->qualify(2)->breakTiesByWins()->draw();
    $bracket->round(1)->first()->score(2, 1)->home->assign('x');

    $loaded = Bracket::load(json_decode(json_encode($bracket), true));

    expect($loaded->toArray())->toEqual($bracket->toArray())
        ->and($loaded->rehearse()->qualified()->all())->toEqual($bracket->rehearse()->qualified()->all());
});

test('a copy does not change the bracket it was made from', function () {
    [$bracket, $one] = fourTeams();
    (clone $bracket)->match($one->id)->wonBy(4);

    expect($one->isReady())->toBeTrue();
});

test('teams level on points are told apart by how they won', function (string $tiebreaker, array $order) {
    $bracket = Bracket::create(['a', 'b', 'c'])->roundRobin()->breakTiesBy($tiebreaker)->draw();
    $match = fn (string $one, string $two) => $bracket->matches()->first(fn ($match) => $match->has($one) && $match->has($two));
    $beats = function (string $one, string $two, int $seconds) use ($match): void {
        $isHome = $match($one, $two)->home->team() === $one;
        $match($one, $two)->score((int) $isHome, (int) ! $isHome)->took($isHome ? [$seconds] : [], $isHome ? [] : [$seconds]);
    };

    $beats('a', 'b', 2400);
    $beats('b', 'c', 1500);
    $beats('c', 'a', 1800);

    if ($tiebreaker === 'walkovers') {
        $match('a', 'b')->forfeitedBy('b');
    }

    expect(Bracket::load($bracket->toArray())->standings()->pluck('team')->all())->toBe($order);
})->with([
    'the fastest wins' => ['winTime', ['b', 'c', 'a']],
    'a win nobody played for counts less' => ['walkovers', ['b', 'c', 'a']],
]);

test('times decide only when all of them are known', function () {
    $bracket = Bracket::create(['a', 'b', 'c'])->roundRobin()->breakTiesByWinTime()->draw();
    $bracket->matches()->each(fn ($match) => $match->wonBy(['ab' => 'a', 'bc' => 'b', 'ac' => 'c'][collect($match->teams())->sort()->implode('')]));

    expect($bracket->ties())->toHaveCount(1);
});

test('teams from the same group meet again as late as they can', function (int $groups, int $qualify, bool $byChance, string $format) {
    $previous = Bracket::create($groups * 4)->roundRobin()->groups($groups)->qualify($qualify)->draw()->rehearse();
    $best = $previous->qualified();
    $groupOf = $previous->standings()->pluck('group', 'team');

    $bracket = Bracket::create($qualify)->format($format)->draw()->continueFrom($previous, $byChance);
    $first = $bracket->round(1)->filter(fn ($match) => count($match->teams()) === 2);

    expect($bracket->teams()->sort()->values()->all())->toBe($best->sort()->values()->all())
        ->and($first->filter(fn ($match) => $groupOf[$match->teams()[0]] === $groupOf[$match->teams()[1]]))->toBeEmpty()
        ->and($first->every(fn ($match) => $best->take(intdiv($qualify, 2))->intersect($match->teams())->count() === 1))->toBeTrue();

    // The best two win everything, so they can only meet at the very end.
    $end = $bracket->rehearse(fn ($match) => $best->first(fn (int $team) => $match->has($team)));
    expect(collect($end->final()?->teams() ?? $best->take(2))->sort()->values()->all())->toBe($best->take(2)->sort()->values()->all());
})->with([
    'two groups, two from each' => [2, 4],
    'two groups, all of them' => [2, 8],
    'four groups, two from each' => [4, 8],
])->with(['the best apart' => false, 'by chance' => true])->with(['single_elimination', 'double_elimination']);
