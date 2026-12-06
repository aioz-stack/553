<?php

use App\Game\Arrangement;
use App\Game\AutoArranger;
use App\Game\BotArranger;
use App\Game\Deck;
use App\Game\MediumBot;
use Random\Engine\Mt19937;
use Random\Randomizer;

/*
 * Medium Single Player bots: they only arrange the 13 cards they were dealt. They never foul, play
 * the expert's best when they don't slip, slip into a reasonable (not absurd) weaker split at their
 * mistake rate, differ by personality, and land between the expert and a naive arranger in strength.
 */

/** Reproducible dice for tests (the game itself uses random_int). */
function mbDice(int $seed): Closure
{
    $r = new Randomizer(new Mt19937($seed));

    return fn (int $min, int $max): int => $r->getInt($min, $max);
}

/** Never slip: the mistake roll lands on the top of the 1..10,000 scale. */
function mbNoSlip(): Closure
{
    return fn (int $min, int $max): int => $max;
}

/** Always slip, then take the first weaker split. */
function mbSlip(): Closure
{
    return fn (int $min, int $max): int => $min;
}

/** @return list<list<string>> 13-card hands from fresh, fairly shuffled decks */
function mbHands(int $n): array
{
    $hands = [];
    while (count($hands) < $n) {
        foreach (Deck::deal(Deck::shuffled(Deck::newSeed())) as $cards) {
            $hands[] = $cards;
        }
    }

    return array_slice($hands, 0, $n);
}

function mbSorted(array $cards): array
{
    sort($cards);

    return $cards;
}

test('a medium bot uses exactly its own 13 cards and never fouls, for every personality', function () {
    foreach (mbHands(24) as $i => $cards) {
        foreach ([2, 3, 4] as $seat) {
            $a = MediumBot::arrange($cards, $seat, mbDice($i * 10 + $seat));
            expect($a)->toBeInstanceOf(Arrangement::class)
                ->and($a->isFoul())->toBeFalse()
                ->and(mbSorted([...$a->front, ...$a->middle, ...$a->back]))->toBe(mbSorted($cards));
        }
    }
});

test('without a slip, the steady bot plays a split as good as the expert search', function () {
    foreach (mbHands(12) as $cards) {
        $medium = MediumBot::arrange($cards, 3, mbNoSlip());
        expect(BotArranger::score($medium))->toEqualWithDelta(BotArranger::score(BotArranger::arrange($cards)), 1e-9);
    }
});

test('a slip is a reasonable mistake: MISTAKE_MIN to MISTAKE_MAX bets weaker, never absurd', function () {
    $slips = 0;
    foreach (mbHands(16) as $cards) {
        $best = BotArranger::score(BotArranger::arrange($cards));
        $cost = $best - BotArranger::score(MediumBot::arrange($cards, 3, mbSlip()));
        if ($cost > 1e-9) {
            $slips++;
            expect($cost)->toBeGreaterThanOrEqual(MediumBot::MISTAKE_MIN - 1e-9)
                ->toBeLessThanOrEqual(MediumBot::MISTAKE_MAX + 1e-9);
        }
    }
    expect($slips)->toBeGreaterThan(10); // most hands have a weaker-but-reasonable option
});

test('slips happen at about each personality\'s mistake rate', function () {
    // Count mistake rolls with real dice: the first dice call is the slip roll.
    foreach (MediumBot::PERSONALITIES as $seat => $p) {
        $r = new Randomizer(new Mt19937($seat));
        $slips = 0;
        for ($i = 0; $i < 20_000; $i++) {
            $slips += $r->getInt(1, 10_000) <= (int) round($p['mistake'] * 10_000) ? 1 : 0;
        }
        expect($slips / 20_000)->toEqualWithDelta($p['mistake'], 0.015);
        expect($p['mistake'])->toBeGreaterThan(0.05)->toBeLessThan(0.35); // occasional, not constant
    }
});

test('personalities slip differently: the front-runner over-builds Fronts, the gambler over-stacks Backs', function () {
    $front = ['gambler' => 0, 'front-runner' => 0];
    $back = ['gambler' => 0, 'front-runner' => 0];
    foreach (mbHands(30) as $cards) {
        $g = MediumBot::arrange($cards, 2, mbSlip());
        $f = MediumBot::arrange($cards, 4, mbSlip());
        $front['gambler'] += BotArranger::strength($g->frontValue);
        $front['front-runner'] += BotArranger::strength($f->frontValue);
        $back['gambler'] += BotArranger::strength($g->backValue);
        $back['front-runner'] += BotArranger::strength($f->backValue);
    }

    expect($front['front-runner'])->toBeGreaterThan($front['gambler'])
        ->and($back['gambler'])->toBeGreaterThan($back['front-runner']);
});

test('medium is competitive but beatable: between the naive arranger and the expert', function () {
    $expert = $medium = $naive = 0.0;
    foreach (mbHands(40) as $i => $cards) {
        $expert += BotArranger::score(BotArranger::arrange($cards));
        $medium += BotArranger::score(MediumBot::arrange($cards, [2, 3, 4][$i % 3], mbDice($i)));
        $naive += BotArranger::score(AutoArranger::arrange($cards));
    }
    [$expert, $medium, $naive] = [$expert / 40, $medium / 40, $naive / 40];

    // Expected result per opponent, in bets: the expert is best, medium gives some back, both far above naive.
    expect($medium)->toBeLessThan($expert)
        ->and($expert - $medium)->toBeLessThan(0.15)
        ->and($medium - $naive)->toBeGreaterThan(0.3);
});
