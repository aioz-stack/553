<?php

namespace App\Game;

use Closure;

/**
 * Medium-difficulty Single Player bots: competitive, beatable, and not all alike.
 *
 * A medium bot only decides how to ARRANGE the 13 cards it was dealt. It never sees, picks or
 * changes cards: the deck is shuffled and dealt before any bot runs (Deck::shuffled / Deck::deal),
 * and nothing here reads the deck, other hands, the tier or earlier results.
 *
 * How a medium bot arranges:
 *  1. Like the expert search (BotArranger::arrange), it looks at every valid Back / Middle / Front
 *     split (never a foul) and the chance of each lane beating an opponent's (BotStrength).
 *  2. It usually plays its top split. Its PERSONALITY tilts what it values a little (± a few hundredths
 *     of a bet per lane), which only changes close calls.
 *  3. At its MISTAKE rate it misreads the hand and plays a noticeably weaker but still reasonable split:
 *     one whose expected result is MISTAKE_MIN to MISTAKE_MAX bets below its best (if there is none, the
 *     best). WHICH weaker split follows its personality, like a person's habits: the gambler over-stacks
 *     the Back, the front-runner over-builds the Front, the steady bot slips anywhere. Never absurd, never
 *     a foul, never perfect.
 *
 * The mistake dice come from the OS CSPRNG (random_int), separate from the deck's seed stream, so a bot's
 * choice can never feed back into what is dealt. Tests pass their own dice.
 */
final class MediumBot
{
    /** A mistake costs between these many bets of expected result (vs one opponent) compared with the best split. */
    public const MISTAKE_MIN = 0.10;

    public const MISTAKE_MAX = 0.40;

    /**
     * Personalities by Single Player seat (PracticeService::BOTS):
     *  - bias: added to each lane's win chance weight (front, middle, back) when ranking splits;
     *  - mistake: chance per round of playing a weaker (but reasonable) split;
     *  - slip: which weaker split a mistake favours ('back' = strongest Back, 'front' = strongest Front, 'any').
     */
    public const PERSONALITIES = [
        // LuckyBot — "the gambler": loves a big Back, slips most often.
        2 => ['name' => 'gambler', 'bias' => [-0.02, 0.0, 0.06], 'mistake' => 0.25, 'slip' => 'back'],
        // CardBot — "steady": plays the numbers, fewest slips.
        3 => ['name' => 'steady', 'bias' => [0.0, 0.0, 0.0], 'mistake' => 0.18, 'slip' => 'any'],
        // AceBot — "front-runner": values winning the Front.
        4 => ['name' => 'front-runner', 'bias' => [0.06, 0.0, -0.02], 'mistake' => 0.22, 'slip' => 'front'],
    ];

    /**
     * @param  list<string>  $cards  the 13 cards this bot was dealt
     * @param  Closure(int, int): int|null  $dice  random int in [min, max] (default random_int)
     */
    public static function arrange(array $cards, int $seat, ?Closure $dice = null): Arrangement
    {
        $cards = array_values($cards);
        $persona = self::PERSONALITIES[$seat] ?? self::PERSONALITIES[3];
        $dice ??= static fn (int $min, int $max): int => random_int($min, $max);

        if (count($cards) !== 13) {
            return AutoArranger::arrange($cards);
        }

        $tables = self::tables($cards);
        $best = null;
        self::scan($tables, function (array $masks, float $ev, float $pF, float $pM, float $pB) use (&$best, $persona) {
            $utility = $ev + $persona['bias'][0] * $pF + $persona['bias'][1] * $pM + $persona['bias'][2] * $pB;
            if ($best === null || $utility > $best['utility']) {
                $best = ['masks' => $masks, 'ev' => $ev, 'utility' => $utility];
            }
        });
        if ($best === null) {
            return AutoArranger::arrange($cards);
        }

        $choice = $best;
        // Mistake roll on a 1..10,000 scale (0.01 % steps).
        if ($dice(1, 10_000) <= (int) round($persona['mistake'] * 10_000)) {
            $weaker = self::slipOptions($tables, self::weaker($tables, $best['ev']), $persona['slip']);
            if ($weaker !== []) {
                $choice = ['masks' => $weaker[$dice(0, count($weaker) - 1)]];
            }
        }

        [$front, $middle, $back] = $choice['masks'];

        return new Arrangement(self::pick($cards, $front), self::pick($cards, $middle), self::pick($cards, $back));
    }

    /**
     * The weaker splits a slip picks from, by habit: 'back' / 'front' keep the quarter with the strongest
     * Back / Front (all of them tied at the cut stay in); 'any' keeps them all.
     *
     * @param  array<string, mixed>  $tables
     * @param  list<array{0: int, 1: int, 2: int}>  $weaker
     * @return list<array{0: int, 1: int, 2: int}>
     */
    public static function slipOptions(array $tables, array $weaker, string $habit): array
    {
        if ($habit === 'any' || count($weaker) < 4) {
            return $weaker;
        }
        $lane = $habit === 'front' ? 0 : 2;
        $strength = fn (array $m) => $lane === 0 ? $tables['threeS'][$m[0]] : $tables['fiveS'][$m[2]];
        $all = array_map($strength, $weaker);
        rsort($all);
        $cut = $all[intdiv(count($all) - 1, 4)];

        return array_values(array_filter($weaker, fn (array $m) => $strength($m) >= $cut));
    }

    /**
     * Every valid split (masks front, middle, back) whose expected result is MISTAKE_MIN..MISTAKE_MAX below $bestEv.
     *
     * @param  array<string, mixed>  $tables
     * @return list<array{0: int, 1: int, 2: int}>
     */
    public static function weaker(array $tables, float $bestEv): array
    {
        $out = [];
        self::scan($tables, function (array $masks, float $ev) use (&$out, $bestEv) {
            $cost = $bestEv - $ev;
            if ($cost >= self::MISTAKE_MIN && $cost <= self::MISTAKE_MAX) {
                $out[] = $masks;
            }
        });

        return $out;
    }

    /**
     * Strength and lane win chance of every 5-card and 3-card hand in these 13 cards (computed once per arrange).
     *
     * @param  list<string>  $cards
     * @return array<string, mixed>
     */
    public static function tables(array $cards): array
    {
        $parsed = array_map(fn (string $c) => Card::fromString($c), array_values($cards));
        $t = ['fiveS' => [], 'fiveMid' => [], 'fiveBack' => [], 'threeS' => [], 'threeP' => [], 'payoff' => self::payoff()];
        foreach (self::masks(13, 5) as $mask) {
            $s = BotArranger::strength(HandEvaluator::evaluate(self::pick($parsed, $mask)));
            $t['fiveS'][$mask] = $s;
            $t['fiveMid'][$mask] = BotStrength::chance('middle', $s);
            $t['fiveBack'][$mask] = BotStrength::chance('back', $s);
        }
        foreach (self::masks(13, 3) as $mask) {
            $s = BotArranger::strength(HandEvaluator::evaluate(self::pick($parsed, $mask)));
            $t['threeS'][$mask] = $s;
            $t['threeP'][$mask] = BotStrength::chance('front', $s);
        }

        return $t;
    }

    /**
     * Visit every valid (never fouled) split: $visit([front, middle, back masks], ev, pFront, pMiddle, pBack).
     *
     * @param  array<string, mixed>  $t
     * @param  Closure(array{0: int, 1: int, 2: int}, float, float, float, float): void  $visit
     */
    public static function scan(array $t, Closure $visit): void
    {
        [$fiveS, $fiveMid, $fiveBack, $threeS, $threeP] = [$t['fiveS'], $t['fiveMid'], $t['fiveBack'], $t['threeS'], $t['threeP']];
        [$w0, $w1, $w2, $w3] = [$t['payoff'][0], $t['payoff'][1], $t['payoff'][2], $t['payoff'][3]];
        $patterns = self::patterns();
        $full = (1 << 13) - 1;

        foreach ($fiveS as $backMask => $backS) {
            $pB = $fiveBack[$backMask];
            $qB = 1 - $pB;
            $restBits = [];
            for ($i = 0, $rest = $full & ~$backMask; $i < 13; $i++) {
                if ($rest & (1 << $i)) {
                    $restBits[] = 1 << $i;
                }
            }

            foreach ($patterns as $p) {
                $midMask = $restBits[$p[0]] | $restBits[$p[1]] | $restBits[$p[2]] | $restBits[$p[3]] | $restBits[$p[4]];
                $midS = $fiveS[$midMask];
                if ($midS > $backS) {
                    continue; // Middle above Back: a foul
                }
                $frontMask = $rest & ~$midMask;
                if ($threeS[$frontMask] > $midS) {
                    continue; // Front above Middle: a foul
                }

                // BotArranger::expected(), unrolled (same eight outcomes).
                $pF = $threeP[$frontMask];
                $pM = $fiveMid[$midMask];
                $qF = 1 - $pF;
                $qM = 1 - $pM;
                $ev = $qF * $qM * $qB * $w0 + $qF * $qM * $pB * $w1 + $qF * $pM * $qB * $w1 + $qF * $pM * $pB * $w2
                    + $pF * $qM * $qB * $w1 + $pF * $qM * $pB * $w2 + $pF * $pM * $qB * $w2 + $pF * $pM * $pB * $w3;

                $visit([$frontMask, $midMask, $backMask], $ev, $pF, $pM, $pB);
            }
        }
    }

    /** @return array<int, float> lanes won (0-3) => multiple of the bet */
    private static function payoff(): array
    {
        $default = ['3-0-0' => 2, '2-1-0' => 1, '1-2-0' => -1, '0-3-0' => -2];
        $table = function_exists('app') && app()->bound('config') ? (array) config('pusoy.banker.settlement', $default) : $default;
        $out = [];
        foreach ([0, 1, 2, 3] as $wins) {
            $key = "{$wins}-".(3 - $wins).'-0';
            $out[$wins] = (float) ($table[$key] ?? $default[$key]);
        }

        return $out;
    }

    /**
     * @template T
     *
     * @param  list<T>  $items
     * @return list<T>
     */
    private static function pick(array $items, int $mask): array
    {
        $out = [];
        foreach ($items as $i => $item) {
            if ($mask & (1 << $i)) {
                $out[] = $item;
            }
        }

        return $out;
    }

    /** @var array<string, list<int>> */
    private static array $maskCache = [];

    /** @return list<int> every $k-bit mask of $n bits */
    private static function masks(int $n, int $k): array
    {
        return self::$maskCache["{$n}:{$k}"] ??= array_values(array_filter(range(0, (1 << $n) - 1), fn (int $m) => substr_count(decbin($m), '1') === $k));
    }

    /** @var list<list<int>>|null */
    private static ?array $patternCache = null;

    /** @return list<list<int>> every 5-of-8 index pattern */
    private static function patterns(): array
    {
        return self::$patternCache ??= array_map(function (int $m) {
            $idx = [];
            for ($i = 0; $i < 8; $i++) {
                if ($m & (1 << $i)) {
                    $idx[] = $i;
                }
            }

            return $idx;
        }, self::masks(8, 5));
    }
}
