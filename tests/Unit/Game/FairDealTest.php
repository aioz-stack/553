<?php

use App\Game\Deck;
use App\Game\SeededRandom;

/*
 * Fair, unbiased dealing (Single Player and Multiplayer share Deck): a fresh CSPRNG seed per round,
 * a Fisher–Yates shuffle with rejection-sampled indices, all 52 cards dealt 13 per seat. These tests
 * deal thousands of rounds and check that every card is equally likely to reach every seat.
 *
 * Chi-square critical values are taken at p = 0.0001, so a fair deck fails by chance about once in
 * 10,000 runs, while a real bias of a few percent fails every time.
 */

/** Pearson chi-square of observed counts against one expected count. */
function chiSquare(array $observed, float $expected): float
{
    $x = 0.0;
    foreach ($observed as $o) {
        $x += ($o - $expected) ** 2 / $expected;
    }

    return $x;
}

test('every deal: 52 distinct cards, 13 per seat, nothing missing or duplicated, whoever deals first', function () {
    $full = Deck::ordered();
    sort($full);

    for ($i = 0; $i < 2_000; $i++) {
        $hands = Deck::deal(Deck::shuffled(Deck::newSeed()), 4, 13, ($i % 4) + 1);
        expect(array_keys($hands))->toBe([1, 2, 3, 4]);
        foreach ($hands as $cards) {
            expect($cards)->toHaveCount(13);
        }
        $all = array_merge(...array_values($hands));
        sort($all);
        expect($all)->toBe($full);
    }
});

test('every card is equally likely to be dealt to every seat (4,000 deals, chi-square)', function () {
    $n = 4_000;
    $counts = []; // card => seat => times
    foreach (Deck::ordered() as $card) {
        $counts[$card] = [1 => 0, 2 => 0, 3 => 0, 4 => 0];
    }

    for ($i = 0; $i < $n; $i++) {
        // The seat after the banker is dealt first; rotate it as the banker rotates in a match.
        foreach (Deck::deal(Deck::shuffled(Deck::newSeed()), 4, 13, ($i % 4) + 1) as $seat => $cards) {
            foreach ($cards as $card) {
                $counts[$card][$seat]++;
            }
        }
    }

    // 52 cards × 4 seats, each expected n / 4 times. df = 52 × 3 = 156; critical value at p = 0.0001 ≈ 233.
    $observed = array_merge(...array_map('array_values', array_values($counts)));
    expect(chiSquare($observed, $n / 4))->toBeLessThan(233.0);

    // No seat is favoured in strong cards either: Aces reach each seat equally (df = 3; p = 0.0001 ≈ 21.1).
    $aces = [1 => 0, 2 => 0, 3 => 0, 4 => 0];
    foreach (['AS', 'AH', 'AD', 'AC'] as $ace) {
        foreach ($counts[$ace] as $seat => $c) {
            $aces[$seat] += $c;
        }
    }
    expect(chiSquare(array_values($aces), $n))->toBeLessThan(21.1);
});

test('every deck position is equally likely to hold any card (shuffle uniformity, 5,200 shuffles)', function () {
    $n = 5_200;
    // Track the top card and the card dealt last: each of the 52 cards should appear there n / 52 times.
    $top = array_fill_keys(Deck::ordered(), 0);
    $last = array_fill_keys(Deck::ordered(), 0);
    for ($i = 0; $i < $n; $i++) {
        $deck = Deck::shuffled(Deck::newSeed());
        $top[$deck[0]]++;
        $last[$deck[51]]++;
    }

    // df = 51; critical value at p = 0.0001 ≈ 99.6.
    expect(chiSquare(array_values($top), $n / 52))->toBeLessThan(99.6)
        ->and(chiSquare(array_values($last), $n / 52))->toBeLessThan(99.6);
});

test('the shuffle index stream is uniform with no modulo bias', function () {
    $stream = new SeededRandom(Deck::newSeed());
    $counts = array_fill(0, 7, 0); // 7 does not divide 2^32: the classic modulo-bias case
    for ($i = 0; $i < 70_000; $i++) {
        $counts[$stream->intBetween(0, 6)]++;
    }

    // df = 6; critical value at p = 0.0001 ≈ 27.9.
    expect(chiSquare($counts, 10_000))->toBeLessThan(27.9);
});

test('each round gets a fresh seed and deck; a deck is a pure function of its seed (verifiable, never adjusted later)', function () {
    $seeds = [];
    $decks = [];
    for ($i = 0; $i < 500; $i++) {
        $seed = Deck::newSeed();
        $deck = Deck::shuffled($seed);
        $seeds[$seed] = true;
        $decks[implode(',', $deck)] = true;
        expect(Deck::shuffled($seed))->toBe($deck)
            ->and(Deck::verify($seed, Deck::commitment($seed, $deck)))->toBeTrue();
    }

    expect($seeds)->toHaveCount(500)->and($decks)->toHaveCount(500);
});
