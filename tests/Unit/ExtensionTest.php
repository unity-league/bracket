<?php

use Illuminate\Database\Eloquent\Model;
use Unity\Bracket\Bracket as DrawnBracket;
use Unity\Bracket\Exceptions\BracketException;
use Unity\Bracket\Facades\Bracket;
use Unity\Bracket\Format;
use Unity\Bracket\Standing;

/**
 * The weakest two start and the winner meets the next stronger one.
 */
class Gauntlet extends Format
{
    protected int $rest = 0;

    public function withRest(int $rounds): static
    {
        $this->rest = $rounds;

        return $this;
    }

    public function arrange(DrawnBracket $bracket): void
    {
        $spots = $bracket->spots()->reverse();
        $challenger = $spots->shift();

        foreach ($spots->values() as $index => $spot) {
            $match = $bracket->addMatch($spot, $challenger)->inRound(1 + $index * (1 + $this->rest));
            $challenger = Bracket::winnerOf($match);
        }

        $match->asFinal();
    }
}

test('a format of the application is there like the others', function () {
    Bracket::extend('gauntlet', Gauntlet::class);

    $bracket = Bracket::create(['a', 'b', 'c', 'd'])->gauntlet()->withRest(1)->draw();

    expect($bracket->matches()->ready()->first()->teams())->toBe(['c', 'd'])
        ->and($bracket->final()->round())->toBe(5)
        ->and($bracket->rehearse()->standings()->pluck('team')->all())->toBe(['a', 'b', 'c', 'd'])
        ->and(Bracket::load($bracket->toArray())->format())->toBeInstanceOf(Gauntlet::class);
});

test('a tiebreaker of the application decides like the others', function () {
    Bracket::breakTiesUsing('alphabet', fn (Standing $standing) => -ord($standing->team));

    $bracket = Bracket::create(['c', 'a', 'b'])->roundRobin()->breakTiesBy('alphabet')->draw();

    expect($bracket->standings()->pluck('team')->all())->toBe(['a', 'b', 'c']);
});

test('a format from a database takes its settings by name', function () {
    $format = Bracket::create(4)->format('single_elimination', ['third_place' => true]);

    expect($format->draw()->thirdPlaceMatch())->not->toBeNull();
});

test('something that does not exist says so', function (Closure $call, string $message) {
    expect($call)->toThrow(BracketException::class, $message);
})->with([
    'a format' => [fn () => Bracket::create(4)->chess(), 'chess'],
    'a setting' => [fn () => Bracket::create(4)->format('swiss', ['third_place' => true]), 'thirdPlace'],
    'a team' => [fn () => Bracket::create(['a', 'b'])->blank()->addMatch('a', 'z'), 'z'],
]);

test('models stand for their keys', function () {
    [$one, $two] = collect(['x', 'y'])->map(fn (string $id) => (new class extends Model
    {
        protected $keyType = 'string';
    })->forceFill(['id' => $id]))->all();
    $bracket = Bracket::create([$one, $two])->singleElimination()->draw();

    $bracket->final()->wonBy($two);

    expect($bracket->champion())->toBe('y');
});

arch('the package needs nothing but Laravel')
    ->expect('Unity\Bracket')
    ->toOnlyUse(['Unity\Bracket', 'Illuminate', 'Random', 'collect']);
