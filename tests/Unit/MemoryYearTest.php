<?php

namespace Tests\Unit;

use App\Services\MemoryCompetition;
use App\Services\MemoryPuzzles;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class MemoryYearTest extends TestCase
{
    public function test_calendar_uses_the_entire_year_before_starting_over(): void
    {
        $calendar = new MemoryCompetition;
        $bank = new MemoryPuzzles;
        $start = CarbonImmutable::parse(MemoryCompetition::FIRST_DAY, MemoryCompetition::ZONE);
        $tips = require resource_path('memories/health.php');
        $this->assertCount(365, $tips);
        $counts = [];
        foreach ($tips as $i => $tip) {
            $date = $start->addDays($i);
            $this->assertSame($i, MemoryCompetition::dayIndex($date->toDateString()));
            $this->assertSame($tip, $bank->tip($date->toDateString()));
            $this->source($tip['source']);
            $this->assertNotEmpty($tip['sourceLabel']);
            $game = $calendar->game($date);
            $counts[$game] = ($counts[$game] ?? 0) + 1;
        }
        $this->assertSame([1 => 37, 37, 37, 37, 37, 36, 36, 36, 36, 36], $counts);
        $this->uniqueText(array_column($tips, 'tip'), 365);
        $this->uniqueText(array_column($tips, 'advice'), 365);
        $next = $start->addDays(365);
        $this->assertSame(1, $calendar->game($next));
        $this->assertSame($tips[0], $bank->tip($next->toDateString()));
        $this->assertSame($bank->forDay(1, $start->toDateString()), $bank->forDay(1, $next->toDateString()));
    }

    public function test_questions_clues_stories_and_events_do_not_repeat(): void
    {
        $words = require resource_path('memories/words.php');
        $history = require resource_path('memories/history.php');
        $this->assertCount(111, $words['links']);
        $this->assertCount(111, $history['historyQuiz']);
        $this->uniqueText(array_column($words['stories'], 'text'), 36);
        $this->uniqueText(array_column($words['stories'], 'title'), 36);
        $recall = array_merge(...array_column($words['stories'], 'questions'));
        $this->assertCount(108, $recall);

        $questions = array_merge($words['links'], $history['historyQuiz'], $recall);
        $this->uniqueText(array_column($questions, 'prompt'), 330);
        foreach ($questions as $question) {
            $this->uniqueText($question['choices'], 3);
            $this->assertArrayHasKey($question['answer'], $question['choices']);
            $this->assertNotEmpty($question['explanation']);
        }
        $links = $compounds = [];
        foreach ($words['links'] as $question) {
            $links[] = $word = $question['choices'][$question['answer']];
            $this->assertCount(3, $question['clues']);
            foreach ($question['clues'] as $clue) {
                $this->assertSame(1, substr_count($clue, '___'));
                $compounds[] = str_replace('___', $word, $clue);
            }
        }
        $this->uniqueText($links, 111);
        $this->uniqueText($compounds, 333);
        $this->uniqueText(array_column($words['groups'], 'name'), 108);
        $this->uniqueText(array_merge(...array_column($words['groups'], 'words')), 324);

        $answers = [];
        foreach ($history['historyQuiz'] as $question) {
            $this->source($question['source']);
            $answers[] = $question['choices'][$question['answer']];
        }
        $this->uniqueText($answers, 111);
        $this->uniqueText(array_column($history['rounds'], 'title'), 108);
        $events = [];
        foreach ($history['rounds'] as $round) {
            $this->assertCount(3, $round['events']);
            $this->assertCount(3, array_unique(array_column($round['events'], 'year')));
            foreach ($round['events'] as $event) {
                $this->source($event['source']);
                $events[] = $event['label'];
            }
        }
        $this->uniqueText($events, 324);
    }

    public function test_distinct_lists_card_sets_and_store_problems_with_one_solution(): void
    {
        $lists = require resource_path('memories/lists.php');
        $boards = require resource_path('memories/pairs.php');
        $markets = require resource_path('memories/markets.php');
        $targets = $pairs = $totals = $baskets = $objects = [];
        foreach ($lists as $list) {
            $this->assertCount(9, array_unique($list['shelves']));
            $this->assertCount(5, array_unique($list['shoppingList']));
            $this->assertSame([], array_diff($list['shoppingList'], $list['shelves']));
            $targets[] = $this->setKey($list['shoppingList']);
            $objects = array_merge($objects, $list['shelves']);
        }
        foreach ($boards as $board) {
            $counts = array_count_values($board['pairs']);
            $this->assertCount(6, $counts);
            $this->assertSame([2], array_unique(array_values($counts)));
            $pairs[] = $this->setKey(array_keys($counts));
            $objects = array_merge($objects, array_keys($counts));
        }
        $this->uniqueText($targets, 37);
        $this->uniqueText($pairs, 37);
        foreach ($markets as $market) {
            $prices = $market['prices'];
            $this->assertCount(6, $prices);
            $this->assertCount(3, $market['baskets']);
            $objects = array_merge($objects, array_keys($prices));
            $solutions = [];
            foreach ($prices as $a => $first) {
                foreach ($prices as $b => $second) {
                    if ($a < $b) {
                        $solutions[(int) round(100 * ($first + $second))][] = $this->setKey([$a, $b]);
                    }
                }
            }
            foreach ($market['baskets'] as [$a, $b]) {
                $totals[] = $cents = (int) round(100 * ($prices[$a] + $prices[$b]));
                $baskets[] = $pair = $this->setKey([$a, $b]);
                $this->assertSame([$pair], $solutions[$cents], $market['title']);
            }
        }
        $this->assertCount(111, array_unique($totals));
        $this->uniqueText($baskets, 111);
        foreach (array_unique($objects) as $item) {
            $asset = strtolower(str_replace(' ', '-', $item));
            $this->assertFileExists(public_path("memories/art/$asset.webp"));
        }
    }

    public function test_unique_garden_layouts_and_postcard_illustrations(): void
    {
        $gardens = array_merge(...(require resource_path('memories/gardens.php')));
        $this->uniqueText(array_column($gardens, 'title'), 108);
        $this->assertCount(108, array_unique(array_map($this->gardenKey(...), $gardens)));
        $cards = require resource_path('memories/postcards.php');
        $this->uniqueText(array_column($cards, 'title'), 36);
        $pictures = $layouts = [];
        foreach ($cards as $card) {
            $path = public_path("memories/art/{$card['image']}.webp");
            $this->assertFileExists($path);
            $pictures[] = hash_file('sha256', $path);
            $this->uniqueText($card['scenes'], 6);
            $this->assertEqualsCanonicalizing(range(0, 5), $card['pieces']);
            $layouts[] = implode(',', $card['pieces']);
        }
        $this->assertCount(36, array_unique($layouts));
        $this->assertCount(36, array_unique($pictures));
    }

    // Treat reflected, rotated and reversed gardens as the same board.
    private function gardenKey(array $garden): string
    {
        $n = $garden['size'];
        $ends = [$garden['route'][0], last($garden['route'])];
        $cells = array_merge($ends, $garden['flowers']);
        $keys = [];
        for ($i = 0; $i < 4; $i++) {
            $mirror = array_map(fn ($p) => $p + $n - 1 - 2 * ($p % $n), $cells);
            foreach ([$cells, $mirror] as $variant) {
                $keys[] = $n.':'.$this->setKey(array_slice($variant, 0, 2)).':'.$this->setKey(array_slice($variant, 2));
            }
            $cells = array_map(fn ($p) => ($p % $n) * $n + $n - 1 - intdiv($p, $n), $cells);
        }

        return min($keys);
    }

    private function setKey(array $items): string
    {
        sort($items);

        return implode('|', $items);
    }

    private function source(string $url): void
    {
        $this->assertStringStartsWith('https://', $url);
        $this->assertNotFalse(filter_var($url, FILTER_VALIDATE_URL));
    }

    private function uniqueText(array $values, int $count): void
    {
        $this->assertCount($count, $values);
        $seen = [];
        foreach ($values as $text) {
            $key = preg_replace('/[^\p{L}\p{N}|]+/u', '', mb_strtolower($text));
            $this->assertNotSame('', $key);
            $this->assertArrayNotHasKey($key, $seen, "Repeated content: $text");
            $seen[$key] = true;
        }
    }
}
