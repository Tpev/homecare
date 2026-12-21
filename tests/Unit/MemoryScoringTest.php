<?php

namespace Tests\Unit;

use App\Services\MemoryCompetition;
use App\Services\MemoryScoring;
use DateTimeImmutable;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class MemoryScoringTest extends TestCase
{
    private const FIRST = '2026-12-21';

    private const PAIRS = [0, 7, 1, 9, 2, 4, 3, 10, 5, 8, 6, 11];

    private const POSTCARD = [[0, 2], [1, 5], [2, 5], [3, 4], [4, 5]];

    public function test_perfect_moves_for_the_launch_set(): void
    {
        $perfect = [
            1 => ['Apple', 'Bread', 'Milk', 'Carrots', 'Cheese'],
            2 => [1, 0, 2],
            3 => [2, 1, 0],
            4 => self::PAIRS,
            5 => [['Apple', 'Bread'], ['Milk', 'Cheese'], ['Eggs', 'Grapes']],
            6 => [0, 2, 1],
            7 => [['Comb', 'Saw', 'Zipper'], ['Shirt', 'Guitar', 'Bottle'], ['Clock', 'Coin', 'Dice']],
            8 => [
                [0, 1, 2, 5, 4, 7, 8],
                [12, 8, 4, 0, 1, 2, 3, 7, 6, 10, 11, 15],
                [9, 5, 1, 0, 4, 8, 12, 13, 14, 15, 11, 7, 3, 2, 6],
            ],
            9 => [[2, 0, 1], [1, 2, 0], [2, 1, 0]],
            10 => self::POSTCARD,
        ];
        $scoring = new MemoryScoring;
        foreach ($perfect as $game => $proof) {
            $date = '2026-12-'.(20 + $game);
            $this->assertSame(100, $scoring->score($game, $date, $proof), "Game $game");
        }
    }

    public function test_incorrect_answers_and_assistance_affect_bonus_only(): void
    {
        $scoring = new MemoryScoring;
        $attempts = [
            [1, ['Eggs', 'Bread', 'Milk', 'Carrots', 'Cheese'], 88],
            [2, [1, 1, 2], 80],
            [3, [0, 0, 2], 40],
            [4, [0, 1, 0, 1, 0, 1, ...self::PAIRS], 100],
            [4, [0, 1, 0, 1, 0, 1, 0, 1, ...self::PAIRS], 90],
            [4, [...array_merge(...array_fill(0, 10, [0, 1])), ...self::PAIRS], 40],
            [5, [['Apple', 'Grapes'], ['Cheese', 'Milk'], ['Eggs', 'Grapes']], 80],
            [6, [1, 2, 2], 60],
            [7, [['Clock', 'Coin', 'Dice'], null, ['Shirt', 'Bottle', 'Guitar']], 80],
            [8, [[0, 3, 4, 1, 2, 5, 8], null, null], 60],
            [8, [null, null, null], 40],
            [9, [[2, 0, 1], [0, 1, 2], [2, 1, 0]], 80],
            [10, [null, [1, 5], [2, 5], [3, 4], [4, 5]], 90],
            [10, [null, null, null, null, null], 50],
        ];
        foreach ($attempts as [$game, $proof, $score]) {
            $this->assertSame($score, $scoring->score($game, self::FIRST, $proof), "Game $game");
        }
    }

    public function test_invalid_incomplete_or_impossible_moves_cannot_score(): void
    {
        $scoring = new MemoryScoring;
        $invalid = [
            [0, []],
            [11, [100]],
            [1, ['Eggs', 'Eggs', 'Milk', 'Carrots', 'Cheese']],
            [1, ['Potato', 'Bread', 'Milk', 'Carrots', 'Cheese']],
            [2, ['1', 0, 2]],
            [2, [1 => 1, 2 => 0, 3 => 2]],
            [3, [1, 0, 3]],
            [4, [0, 0, ...self::PAIRS]],
            [4, [0, 7, ...self::PAIRS]],
            [4, [0, 7]],
            [4, [0, 7, 1]],
            [5, [['Apple', 'Apple'], ['Milk', 'Cheese'], ['Eggs', 'Grapes']]],
            [5, [['Apple', 'Bread'], ['Milk', []], ['Eggs', 'Grapes']]],
            [6, [0, null, 2]],
            [7, [null, ['Comb', 'Saw', 'Zipper'], null]],
            [7, [null, ['Dice', 'Shirt', 'Guitar'], null]],
            [8, [[0, 2, 4, 8], null, null]],
            [8, [[0, 1, 2, 3, 4, 7, 8], null, null]],
            [8, [[0, 1, 2, 5, 4, 5, 8], null, null]],
            [8, [[0, 1, 2, 5, 8], null, null]],
            [9, [[0, 0, 1], [1, 2, 0], [2, 1, 0]]],
            [10, [[0, 0], ...self::POSTCARD]],
            [10, [[0, 2], [0, 2], ...self::POSTCARD]],
            [10, [...self::POSTCARD, null]],
            [10, [null]],
        ];
        foreach ($invalid as $i => [$game, $proof]) {
            try {
                $scoring->score($game, self::FIRST, $proof);
                $this->fail("Accepted case $i in game $game");
            } catch (ValidationException $e) {
                $this->assertSame(422, $e->status);
            }
        }
    }

    public function test_daily_variations_are_repeatable_and_solvable_for_a_full_year(): void
    {
        $scoring = new MemoryScoring;
        $start = new DateTimeImmutable(self::FIRST);
        $seen = [];
        for ($i = -10; $i < 365; $i++) {
            $day = $start->modify("$i days")->format('Y-m-d');
            $index = MemoryCompetition::dayIndex($day);
            $this->assertSame($i < 0 ? $i + 365 : $i, $index);
            if ($i === 0) {
                $seen = [];
            }
            $game = 1 + $index % 10;
            $puzzle = $scoring->puzzle($game, $day);
            $this->assertSame($puzzle, $scoring->puzzle($game, $day));
            $this->assertNotContains($puzzle, $seen[$game] ?? [], "Repeated game $game on $day");
            $seen[$game][] = $puzzle;
            $proof = match ($game) {
                1 => $puzzle['shoppingList'],
                2, 3, 6 => array_column($puzzle['questions'], 'answer'),
                4 => $this->pairs($puzzle['pairs']),
                5 => $puzzle['baskets'],
                7 => array_column($puzzle['groups'], 'words'),
                8 => array_column($puzzle['gardens'], 'route'),
                9 => array_map(function ($round) {
                    $years = array_column($round['events'], 'year');
                    asort($years);

                    return array_keys($years);
                }, $puzzle['rounds']),
                10 => $this->swaps($puzzle['pieces']),
            };
            $this->assertSame(100, $scoring->score($game, $day, $proof), "Game $game on $day");
        }
    }

    private function pairs(array $cards): array
    {
        asort($cards);

        return array_keys($cards);
    }

    private function swaps(array $pieces): array
    {
        $moves = [];
        foreach (array_keys($pieces) as $i) {
            if ($pieces[$i] !== $i) {
                $j = array_search($i, $pieces, true);
                $moves[] = [$i, $j];
                [$pieces[$i], $pieces[$j]] = [$pieces[$j], $pieces[$i]];
            }
        }

        return $moves;
    }
}
