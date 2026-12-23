<?php

use Unity\Bracket\Bracket as DrawnBracket;
use Unity\Bracket\Enums\MatchStatus;
use Unity\Bracket\Exceptions\BracketException;
use Unity\Bracket\Facades\Bracket;
use Unity\Bracket\Format;
use Unity\Bracket\Formats\RoundRobin;
use Unity\Bracket\Formats\SingleElimination;
use Unity\Bracket\Matchup;
use Unity\Bracket\Standing;

function places(DrawnBracket $bracket): array
{
    return $bracket->standings()->mapWithKeys(fn (Standing $standing) => [
        $standing->team => $standing->isShared() ? "{$standing->place}-{$standing->lastPlace}" : (string) $standing->place,
    ])->all();
}

function meetings(DrawnBracket $bracket): array
{
    return $bracket->matches()->finished()->countBy(fn (Matchup $match) => collect($match->teams())->sort()->implode('-'))->all();
}

test('the strongest teams meet as late as possible', function () {
    $bracket = Bracket::create(range(1, 8))->singleElimination()->draw();

    expect($bracket->round(1)->map->teams()->values()->all())->toBe([[1, 8], [4, 5], [2, 7], [3, 6]]);
});

test('six teams get a preliminary round and the best two skip it', function () {
    $bracket = Bracket::create(range(1, 6))->singleElimination()->draw();

    expect($bracket->matches()->byes()->map->winner()->values()->all())->toBe([1, 2])
        ->and($bracket->matches()->ready()->map->teams()->values()->all())->toBe([[4, 5], [3, 6]]);
});

test('single elimination places everybody', function () {
    $bracket = Bracket::create(range(1, 8))->singleElimination()->draw()->rehearse();

    expect(places($bracket))->toBe([1 => '1', 2 => '2', 3 => '3-4', 4 => '3-4', 5 => '5-8', 6 => '5-8', 7 => '5-8', 8 => '5-8'])
        ->and($bracket->champion())->toBe(1);
});

test('a third place match tells the semifinal losers apart', function () {
    $bracket = Bracket::create(range(1, 4))->singleElimination()->withThirdPlace()->draw();
    [$one, $two] = $bracket->round(1)->values();

    $one->wonBy(1);
    expect(places($bracket))->toBe([1 => '1-4', 2 => '1-4', 3 => '1-4', 4 => '1-4']);

    $two->wonBy(2);
    $bracket->thirdPlaceMatch()->wonBy(4);
    expect(places($bracket))->toBe([1 => '1-2', 2 => '1-2', 4 => '3', 3 => '4'])
        ->and($bracket->champion())->toBeNull();

    $bracket->final()->wonBy(2);
    expect(places($bracket))->toBe([2 => '1', 1 => '2', 4 => '3', 3 => '4']);
});

test('a single elimination can stop once enough teams are left', function () {
    $bracket = Bracket::create(range(1, 8))->singleElimination()->qualify(2)->draw()->rehearse();

    expect($bracket->qualified()->all())->toBe([1, 2])
        ->and($bracket->matches())->toHaveCount(6);
});

test('a single elimination cannot end with three teams', function () {
    Bracket::create(range(1, 8))->singleElimination()->qualify(3)->draw();
})->throws(BracketException::class);

test('double elimination takes two losses', function () {
    $bracket = Bracket::create(range(1, 4))->doubleElimination()->draw();

    $bracket->upperBracket()->inRound(1)->each(fn (Matchup $match) => $match->wonBy(min($match->teams())));
    $bracket->upperBracket()->inRound(2)->first()->wonBy(2);
    $bracket->lowerBracket()->inRound(2)->first()->wonBy(4);
    $bracket->lowerBracket()->inRound(3)->first()->wonBy(1);
    $bracket->final()->wonBy(1);

    expect(places($bracket))->toBe([1 => '1', 2 => '2', 4 => '3', 3 => '4']);
});

test('the grand final is played again only when the lower bracket wins it', function (int $winner, bool $isPlayedAgain) {
    $bracket = Bracket::create(range(1, 4))->doubleElimination()->withGrandFinalRematch()->draw();
    [$grandFinal, $rematch] = $bracket->matches()->filter(fn (Matchup $match) => $match->place() === 1)->values();

    while (! $grandFinal->isReady()) {
        $bracket->matches()->ready()->each(fn (Matchup $match) => $match->wonBy(min($match->teams())));
    }

    $grandFinal->wonBy($winner);

    expect($rematch->status())->toBe($isPlayedAgain ? MatchStatus::READY : MatchStatus::CANCELLED)
        ->and($bracket->final())->toBe($isPlayedAgain ? $rematch : $grandFinal)
        ->and($bracket->isFinished())->toBe(! $isPlayedAgain);
})->with([
    'the upper team wins' => [1, false],
    'the lower team wins' => [2, true],
]);

test('every format ends and places everybody whatever the number of teams', function (Closure $format) {
    foreach ([...range(4, 17), 32] as $teams) {
        $bracket = $format(Bracket::create($teams))->repeatable(7)->draw()->rehearse();

        expect($bracket->isFinished())->toBeTrue("{$teams} teams")
            ->and($bracket->standings()->pluck('team')->sort()->values()->all())->toBe(range(1, $teams));
    }
})->with([
    'single elimination' => [fn ($draft) => $draft->singleElimination()->withThirdPlace()],
    'double elimination' => [fn ($draft) => $draft->doubleElimination()->withGrandFinalRematch()],
    'one group' => [fn ($draft) => $draft->roundRobin()],
    'two groups' => [fn ($draft) => $draft->roundRobin()->groups(2)],
    'swiss' => [fn ($draft) => $draft->swiss()],
    'swiss for four rounds' => [fn ($draft) => $draft->swiss()->forRounds(4)],
]);

test('everybody meets everybody in a group', function (int $teams, int $times) {
    $bracket = Bracket::create($teams)->roundRobin()->meetings($times)->draw()->rehearse();

    expect(meetings($bracket))->toHaveCount($teams * ($teams - 1) / 2)
        ->and(array_unique(array_values(meetings($bracket))))->toBe([$times])
        ->and($bracket->doubleBooked())->toBeEmpty();
})->with([[4, 1], [5, 1], [4, 2], [5, 2]]);

test('teams are split into groups', function (Closure $split, array $groupA) {
    $bracket = $split(Bracket::create(range(1, 8))->roundRobin()->groups(2))->draw();

    expect($bracket->group('A')->pluck('team')->sort()->values()->all())->toBe($groupA);
})->with([
    'evenly' => [fn (RoundRobin $format) => $format->splitEvenly(), [1, 4, 5, 8]],
    'like cards' => [fn (RoundRobin $format) => $format->splitLikeCards(), [1, 3, 5, 7]],
    'in order' => [fn (RoundRobin $format) => $format->splitInOrder(), [1, 2, 3, 4]],
    'by hand' => [fn (RoundRobin $format) => $format->groups(['A' => [2, 6, 7], 'B' => [1, 3, 4, 5, 8]]), [2, 6, 7]],
]);

test('the number of groups follows from the teams', function (int $teams, array $sizes) {
    $bracket = Bracket::create($teams)->roundRobin()->groups()->draw()->rehearse();

    expect($bracket->groups()->map(fn (string $group) => $bracket->group($group)->count())->all())->toBe($sizes);
})->with([
    [5, [5]],
    [6, [3, 3]],
    [8, [4, 4]],
    [10, [3, 3, 4]],
    [16, [4, 4, 4, 4]],
]);

test('groups can be of a given size and grow with the teams', function () {
    $bracket = Bracket::create(9)->roundRobin()->groupsOf(3)->draw();

    expect($bracket->groups())->toHaveCount(3)
        ->and($bracket->fill(range(1, 12))->redraw()->groups())->toHaveCount(4);
});

test('swiss sends on whoever reaches the wins and nobody meets twice', function (Closure $pairing) {
    $bracket = $pairing(Bracket::create(16)->swiss())->repeatable(3)->draw()->rehearse();

    expect($bracket->qualified())->toHaveCount(8)
        ->and(max(meetings($bracket)))->toBe(1);
})->with([
    'randomly' => [fn ($format) => $format->pairRandomly()],
    'best with worst' => [fn ($format) => $format->pairBestWithWorst()],
    'neighbours' => [fn ($format) => $format->pairNeighbours()],
]);

test('swiss gives a bye to somebody else every round', function () {
    $byes = Bracket::create(7)->swiss()->forRounds(4)->repeatable(1)->draw()->rehearse()->matches()->byes()->map->winner();

    expect($byes)->toHaveCount(4)->and($byes->duplicates())->toBeEmpty();
});

test('a repeatable draw turns out the same', function () {
    $draw = fn (int $number) => Bracket::create(16)->swiss()->repeatable($number)->draw()->rehearse()->toArray()['matches'];

    expect($draw(1))->toBe($draw(1))->not->toBe($draw(2));
});

test('a suggestion can be looked at and drawn', function () {
    $format = Bracket::suggest(6)->first(fn (Format $format) => $format instanceof SingleElimination);

    expect((array) $format->forecast())->toBe(['matches' => 5, 'rounds' => 3, 'byes' => 2, 'fewestMatches' => 1, 'mostMatches' => 3])
        ->and($format->draw()->spots())->toHaveCount(6)
        ->and(Bracket::suggest(6)->first())->toBeInstanceOf(RoundRobin::class);
});
