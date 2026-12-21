<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;
use Random\Engine\Mt19937;
use Random\Randomizer;

final class MemoryPuzzles
{
    /** The health calendar advances every day, independently of the ten game types. */
    public function tip(string $date): array
    {
        return (require resource_path('memories/health.php'))[MemoryCompetition::dayIndex($date)];
    }

    /** Each appearance of a game has its own entry. No drawing from a shared question pool. */
    public function forDay(int $game, string $date): array
    {
        $slot = intdiv(MemoryCompetition::dayIndex($date), 10);
        if ($game < 1 || $game > 10 || $slot * 10 + $game > MemoryCompetition::YEAR_LENGTH) {
            throw ValidationException::withMessages(['game' => 'This challenge is unavailable.']);
        }

        return match ($game) {
            1 => (require resource_path('memories/lists.php'))[$slot],
            2 => ['questions' => $this->three('words', 'links', $slot)],
            3 => ['questions' => $this->three('history', 'historyQuiz', $slot)],
            4 => (require resource_path('memories/pairs.php'))[$slot],
            5 => (require resource_path('memories/markets.php'))[$slot],
            6 => (require resource_path('memories/words.php'))['stories'][$slot],
            7 => $this->groups($slot),
            8 => ['gardens' => (require resource_path('memories/gardens.php'))[$slot]],
            9 => ['rounds' => $this->three('history', 'rounds', $slot)],
            10 => (require resource_path('memories/postcards.php'))[$slot],
        };
    }

    private function three(string $bank, string $key, int $slot): array
    {
        return array_slice((require resource_path("memories/$bank.php"))[$key], 3 * $slot, 3);
    }

    private function groups(int $slot): array
    {
        $groups = $this->three('words', 'groups', $slot);
        $words = $slot === 0
            ? ['Bottle', 'Saw', 'Coin', 'Clock', 'Shirt', 'Zipper', 'Comb', 'Dice', 'Guitar']
            : (new Randomizer(new Mt19937($slot)))->shuffleArray(array_merge(...array_column($groups, 'words')));

        return compact('groups', 'words');
    }
}
