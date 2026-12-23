[![Unity League](https://raw.githubusercontent.com/unity-league/.github/main/profile/assets/unity-league-banner.png)](https://github.com/unity-league)

**Unity Bracket** is an engine that draws and runs **tournament brackets for Laravel.**

It knows **who plays whom, what a result changes and who goes on** — and it **advises, never refuses.** Every match can be moved, rewritten or corrected by hand, and the rest of the bracket follows.

This package is designed primarily for:

- tournament and league platforms
- organizers who need to step in when reality does not follow the plan
- applications that want their own database, rights and UI around a bracket
- anybody who needs groups, Swiss and playoffs to work together

## Installation

```bash
composer require unity-league/bracket
```

## Why Bracket?

Drawing a bracket is the easy part. Then the tournament starts:

- a result was entered the wrong way round and the next match is already played
- a team did not show up
- eleven teams came instead of sixteen
- three teams ended with the same score and only two go on
- the winners of the groups must not meet in the first round

**Unity Bracket does not treat a bracket as a finished picture.**
It treats it as a set of **matches that know where their teams come from.** Change one and everything after it is right again.

> [!NOTE]
> The package has no tables, models or routes. A bracket is an object that turns into an array. Storing it, showing it and deciding who may change it is up to your application.

## Quick start

```php
use Unity\Bracket\Facades\Bracket;

$bracket = Bracket::create(['Wolves', 'Bears', 'Roses', 'Blades'])
    ->singleElimination()
    ->draw();

foreach ($bracket->matches()->ready() as $match) {
    $match->wonBy($match->home->team());
}

$bracket->final()->score(3, 1);

$bracket->champion(); // 'Wolves'
```

## Core Concepts

| Object     | What it is                                                                     |
| ---------- | ------------------------------------------------------------------------------ |
| `Draft`    | The teams, before you choose how they play                                     |
| `Format`   | How they play: single elimination, groups, Swiss…                              |
| `Bracket`  | The drawn matches and everything that comes out of them                        |
| `Matchup`  | One match with two sides, `home` and `away`                                    |
| `Side`     | One side of a match: which team is there and where it comes from               |
| `Source`   | Where a team comes from: a spot, the winner of a match, a place in a group…    |
| `Standing` | Where a team stands and what it has done to get there                          |
| `Tie`      | Teams with the same score when not all of them can go on                       |

### Teams

Teams are ids of your own, ordered **from the strongest one.** Eloquent models are taken for their keys.

```php
Bracket::create([7, 12, 3, 9]);
Bracket::create($uuids);
Bracket::create($tournament->teams);
```

When you do not know them yet, make room for a number of teams and bring them later:

```php
$bracket = Bracket::create(8)->singleElimination()->draw();

$bracket->fill($teams);
```

`shuffle()` puts them into a random order, `shuffle(except: [...])` leaves some of them where they are.

### Spots and sources

A side of a match does not store a team, it stores **where the team comes from.** The first round takes teams from the spots of your list, the later ones from the matches before them.

This is what makes corrections work. A result belongs to the two teams who played it: when a correction brings another team into the match, the result stops counting. When the team comes back, so does the result.

---

## Formats

```php
Bracket::create($teams)->singleElimination()->draw();
Bracket::create($teams)->doubleElimination()->draw();
Bracket::create($teams)->roundRobin()->draw();
Bracket::create($teams)->swiss()->draw();
Bracket::create($teams)->blank();
```

`qualify()` says how many teams go on from any of them:

```php
Bracket::create($teams)->singleElimination()->qualify(4)->draw(); // stops once four teams are left
```

### Single elimination

Lose once and you are out. The strongest teams meet as late as possible, and when the number of teams does not come out even, they skip the first round.

```php
Bracket::create($teams)
    ->singleElimination()
    ->withThirdPlace()
    ->draw();
```

It can end with 1, 2, 4, 8… teams.

### Double elimination

A loss drops a team to the lower bracket, a second one knocks it out.

```php
Bracket::create($teams)
    ->doubleElimination()
    ->withGrandFinalRematch() // both teams have to lose twice
    ->draw();
```

It can end with 1 or 2 teams.

### Round robin

Everybody plays everybody in their group.

```php
Bracket::create($teams)->roundRobin()->draw();                       // one group
Bracket::create($teams)->roundRobin()->groups(2)->draw();            // two groups
Bracket::create($teams)->roundRobin()->groupsOf(4)->draw();          // as many groups of four as it takes
Bracket::create($teams)->roundRobin()->groups()->draw();             // whatever suits the number of teams
Bracket::create($teams)->roundRobin()->withRematches()->draw();      // everybody twice
Bracket::create($teams)->roundRobin()->meetings(3)->draw();          // everybody three times
```

How the teams are split:

| Method             | Split     | Meaning                                              |
| ------------------ | --------- | ---------------------------------------------------- |
| `splitEvenly()`    | `A B B A` | Every group gets strong and weak teams *(default)*   |
| `splitLikeCards()` | `A B A B` | One team to each group after another                 |
| `splitInOrder()`   | `A A B B` | The strongest teams play in the first group          |

Or say yourself who is where:

```php
$bracket = Bracket::create([])
    ->roundRobin()
    ->groups(['A' => [1, 4, 5], 'B' => [2, 3, 6]])
    ->draw();
```

### Swiss

Teams with the same record play each other, round after round, and nobody meets the same team twice when it can be avoided.

```php
Bracket::create($teams)->swiss()->until(wins: 3, losses: 3)->draw(); // through by three wins, out by three losses
Bracket::create($teams)->swiss()->forRounds(5)->qualify(4)->draw();  // everybody plays five rounds, the best four go on
```

| Method                | Who meets within the same record              |
| --------------------- | --------------------------------------------- |
| `pairRandomly()`      | Chance decides *(default)*                    |
| `pairBestWithWorst()` | The strongest meets the weakest               |
| `pairNeighbours()`    | The strongest meets the second strongest      |

Only the first round is drawn at the start. The others follow from the results, see [Playing](#playing).

### Blank

Nothing is drawn, you write the matches yourself. Once they lead one to another it is a bracket and its final is found on its own, otherwise it is a table.

```php
$bracket = Bracket::create(['Wolves', 'Bears', 'Roses'])->blank();

$playIn = $bracket->addMatch('Bears', 'Roses');
$bracket->addMatch('Wolves', Bracket::winnerOf($playIn))->inRound(2);
```

---

### Not sure what to play?

```php
foreach (Bracket::suggest(12) as $format) {
    $format->name();     // 'round_robin'
    $format->settings(); // ['groups' => 3, ...]

    $forecast = $format->forecast();

    $forecast->matches;
    $forecast->rounds;
    $forecast->byes;
    $forecast->fewestMatches; // of one team
    $forecast->mostMatches;
}
```

Formats without byes and with fewer matches come first. Call `draw()` on the one you like.

## Playing

```php
$match = $bracket->matches()->ready()->first();

$match->score(2, 1);              // the higher score wins
$match->wonBy($team);             // without a score
$match->forfeitedBy($team);       // the other team goes on
$match->forfeitedBy($team, $other); // nobody does
$match->reopen();                 // to be played again
```

After the last result of a Swiss round, draw the next one:

```php
$bracket->drawNextRound();
```

It does nothing when there is nothing to draw, so it is safe to call after every result. `hasNextRound()` tells ahead, `undrawRound(3)` takes a round back with the ones after it.

### Correcting a result

Enter it again. Every match the change reaches follows, and `affects()` tells you ahead which ones they are:

```php
$played = $match->affects()->finished();

if ($played->isNotEmpty()) {
    // ask before you take somebody's result away
}

$match->score(1, 2);
```

### Times

```php
$match->score(2, 1)->took([1935, 1680], [2110]);
```

Seconds of the games each side has won. They are used by the `winTime` tiebreaker.

## Finding matches

```php
$bracket->matches();              // all of them, a Laravel collection
$bracket->matches()->ready();     // can be played now
$bracket->matches()->finished();
$bracket->matches()->byes();
$bracket->matches()->of($team);
$bracket->matches()->in('A');     // of a group

$bracket->round(2);
$bracket->upperBracket();
$bracket->lowerBracket();
$bracket->final();
$bracket->thirdPlaceMatch();

$bracket->match(5);               // by its number
```

What a match knows:

```php
$match->number();
$match->round();
$match->roundKey();    // 'final', 'main-1', 'round-3' — the same however many teams come
$match->section();     // 'A', 'upper', 'lower'
$match->status();      // MatchStatus::READY

$match->home->team();
$match->away->score();
$match->winner();
$match->loser();

$match->isReady();
$match->isFinished();
$match->isBye();
$match->isDecisive();  // a team goes through or out by it, in a Swiss
```

| Status      | Meaning                                                 |
| ----------- | ------------------------------------------------------- |
| `WAITING`   | Waits for a team or for another match                   |
| `READY`     | Both teams are known, it can be played                  |
| `FINISHED`  | Has a result                                            |
| `BYE`       | Only one team came, it goes on without playing          |
| `CANCELLED` | Is not played, nobody came or nobody needs it           |

## Results

```php
$bracket->isFinished();
$bracket->champion();
$bracket->qualified();   // teams that go on, from the best
$bracket->standings();   // everybody from the best
$bracket->group('A');    // the table of a group
```

```php
foreach ($bracket->standings() as $standing) {
    $standing->team;
    $standing->place;        // 5
    $standing->lastPlace;    // 8, teams that are level share their places
    $standing->wins;
    $standing->losses;
    $standing->points;
    $standing->difference(); // games won minus games lost
}
```

`qualified()` is empty until everything is played and no tie is in the way.

## Ties

Tiebreakers decide between teams with the same points. They apply in the order you call them and replace the ones the format comes with.

```php
Bracket::create($teams)
    ->roundRobin()
    ->points(win: 3, draw: 1, loss: 0)
    ->breakTiesByHeadToHead()
    ->breakTiesByScoreDifference()
    ->breakTiesByWinTime()
    ->draw();
```

| Method                         | Who is better                                                                |
| ------------------------------ | ---------------------------------------------------------------------------- |
| `breakTiesByHeadToHead()`      | Took more points in the matches the level teams played against each other    |
| `breakTiesByScoreDifference()` | Has a better difference of games won and lost                                |
| `breakTiesByScore()`           | Has won more games                                                           |
| `breakTiesByWins()`            | Has won more matches                                                         |
| `breakTiesByOpponents()`       | Had stronger opponents, known as Buchholz                                    |
| `breakTiesByWinTime()`         | Wins faster on average, skipped while a time is missing                      |
| `breakTiesByFewestWalkovers()` | Has fewer wins over teams that forfeited                                     |

Round robin comes with head to head and score difference, Swiss with opponents.

---

### When no rule decides

The engine does not toss a coin. It waits for a person:

```php
foreach ($bracket->ties() as $tie) {
    $tie->teams;  // [4, 7, 9]
    $tie->places; // 2 of them go on

    $tie->settle([7, 4, 9]);
}
```

> [!IMPORTANT]
> A settled order holds only while the teams are level. When a correction tells them apart, the result decides again.

## Changing it by hand

```php
$bracket->swap($one, $two);              // they trade places in the whole bracket
$bracket->swapInRound(2, $one, $two);    // only their opponents of one round
$bracket->fill($teams);                  // another order, or other teams
$bracket->redraw();                      // from the start, results are gone
```

### Sides

```php
$match->home->assign($team);                      // stays whatever happens before it
$match->home->assign(Bracket::winnerOf($other));  // or let it come from somewhere else
$match->home->restore();                          // back to what was drawn
$match->home->swapWith($other->away);
```

### Matches

```php
$bracket->addMatch($one, $two)
    ->inRound(2)
    ->inGroup('A');

$bracket->addMatch(Bracket::winnerOfGroup('A'), Bracket::fromGroup('B', place: 2))
    ->inRound(4)
    ->asFinal();

$match->remove(); // sides that waited for it are left open
```

### What looks wrong

```php
$bracket->benched();                 // teams in no match
$bracket->doubleBooked();            // teams that play twice in one round
$bracket->matches()->incomplete();   // matches with a side nobody comes to
```

These never stop you. Only a change that makes no sense throws a `BracketException`, for example a match that would wait for its own result.

## From one stage to the next

Groups first, playoffs after them. Draw both at the start, so everybody knows what is coming:

```php
$groups = Bracket::create($teams)->roundRobin()->groups(2)->qualify(4)->draw();
$playoffs = Bracket::create(4)->singleElimination()->draw();
```

And once the groups are played:

```php
$playoffs->continueFrom($groups);
```

The teams are not just poured in. Whatever the format:

- teams who have already played each other meet again as late as possible
- the better half starts against the weaker one
- the best two can meet only at the very end

| Argument           | Effect                                                                            |
| ------------------ | --------------------------------------------------------------------------------- |
| `byChance: true`   | Any team can get any place, the rules above still hold                            |
| `keepPlaces: true` | Teams that are there already stay, only the new ones take the places left         |

`isUpToDateWith($groups)` tells whether the playoffs already have the right teams, for example after a correction in the groups.

## Trying it out

`rehearse()` gives a copy played to its end. The bracket itself stays as it is.

```php
$bracket->rehearse();                                        // the stronger team always wins
$bracket->rehearse(fn ($match) => $match->away->team());     // or say who does
```

## Storing

```php
$tournament->update(['bracket' => $bracket->toArray()]);

$bracket = Bracket::load($tournament->bracket);
```

The array holds everything, a loaded bracket goes on where it stopped. A format can be built from stored settings too:

```php
Bracket::create($teams)
    ->format('single_elimination', ['third_place' => true])
    ->draw();
```

## Extending

### Formats

A format writes its matches in `arrange()`. When losing a match puts a team out, that is all it needs.

```php
use Unity\Bracket\Bracket as DrawnBracket;
use Unity\Bracket\Facades\Bracket;
use Unity\Bracket\Format;

/**
 * The weakest two start and the winner meets the next stronger one.
 */
class Gauntlet extends Format
{
    public function arrange(DrawnBracket $bracket): void
    {
        $spots = $bracket->spots()->reverse();
        $challenger = $spots->shift();

        foreach ($spots->values() as $index => $spot) {
            $match = $bracket->addMatch($spot, $challenger)->inRound($index + 1);
            $challenger = Bracket::winnerOf($match);
        }

        $match->asFinal();
    }
}
```

Register it in a service provider and it is there like the others:

```php
Bracket::extend('gauntlet', Gauntlet::class);

Bracket::create($teams)->gauntlet()->draw();
```

Protected properties of a format are its settings, they are stored with the bracket. Formats that do not follow from who lost can also override:

| Method               | Decides                                                       |
| -------------------- | ------------------------------------------------------------- |
| `arrangeNextRound()` | Which matches follow from the results                         |
| `rank()`             | The order of the teams                                        |
| `pickQualified()`    | Who goes on                                                   |
| `allowsDraws()`      | Whether a match can end without a winner                      |
| `countsByes()`       | Whether a team without an opponent wins                       |
| `suggest()`          | How to set it up for a number of teams                        |

### Tiebreakers

```php
use Unity\Bracket\Standing;

Bracket::breakTiesUsing('fairPlay', fn (Standing $standing) => -$standing->forfeits);

Bracket::create($teams)->swiss()->breakTiesBy('fairPlay')->draw();
```

The callback returns a number, more is better. It also gets the teams level with this one and everybody in the table.

## Testing

Draws by chance can turn out the same every time:

```php
Bracket::create($teams)->swiss()->pairRandomly()->repeatable(42)->draw();
```

To run the tests of the package itself:

```bash
composer test
```

## Requirements

- PHP 8.3 or newer
- Laravel 12 or 13

## License

Unity Bracket is open-source under the [MIT license](/LICENCE), allowing you to freely use, modify, and distribute it with minimal restrictions.

It was made for the tournaments of Unity League.

**Questions or feedback?**

Feel free to open an issue or contribute with a pull request. Good luck and have fun!
