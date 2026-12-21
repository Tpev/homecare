<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

final class MemoryScoring
{
    public function puzzle(int $game, string $date): array
    {
        return (new MemoryPuzzles)->forDay($game, $date);
    }

    /**
     * The caller supplies the game and calendar date from the competition.
     * Only the answers and moves travel from the browser, never a point total.
     */
    public function score(int $game, string $date, array $proof): int
    {
        $puzzle = $this->puzzle($game, $date);
        $this->check(array_is_list($proof) && count($proof) <= 1000);
        if (! in_array($game, [1, 4, 10], true)) {
            $this->check(count($proof) === 3);
        }

        return 40 + match ($game) {
            1 => $this->shopping($puzzle, $proof),
            2, 3, 6 => $this->questions($puzzle['questions'], $proof),
            4 => $this->pairs($puzzle['pairs'], $proof),
            5 => $this->baskets($puzzle, $proof),
            7 => $this->groups($puzzle['groups'], $proof),
            8 => $this->gardens($puzzle['gardens'], $proof),
            9 => $this->timelines($puzzle['rounds'], $proof),
            10 => $this->postcard($puzzle['pieces'], $proof),
        };
    }

    private function shopping(array $puzzle, array $picks): int
    {
        $this->selection($picks, 5, $puzzle['shelves']);

        return 12 * count(array_intersect($puzzle['shoppingList'], $picks));
    }

    private function questions(array $questions, array $answers): int
    {
        $bonus = 0;
        foreach ($questions as $i => $question) {
            $this->check(is_int($answers[$i]) && isset($question['choices'][$answers[$i]]));
            if ($answers[$i] === $question['answer']) {
                $bonus += 20;
            }
        }

        return $bonus;
    }

    private function pairs(array $cards, array $moves): int
    {
        $this->check(count($moves) % 2 === 0);
        $misses = 0;
        foreach (array_chunk($moves, 2) as [$a, $b]) {
            $this->check(is_int($a) && is_int($b) && $a !== $b && isset($cards[$a], $cards[$b]));
            if ($cards[$a] === $cards[$b]) {
                unset($cards[$a], $cards[$b]);
            } else {
                $misses++;
            }
        }
        $this->check($cards === []);

        return max(0, 60 - 10 * max(0, $misses - 3));
    }

    private function baskets(array $puzzle, array $answers): int
    {
        $prices = $puzzle['prices'];
        $bonus = 0;
        foreach ($answers as $i => $picks) {
            $this->selection($picks, 2, array_keys($prices));
            [$a, $b] = $puzzle['baskets'][$i];
            // More than one basket can add up to the requested amount.
            if ($prices[$picks[0]] + $prices[$picks[1]] === $prices[$a] + $prices[$b]) {
                $bonus += 20;
            }
        }

        return $bonus;
    }

    private function groups(array $groups, array $answers): int
    {
        $bonus = 0;
        foreach ($answers as $picks) {
            if ($picks === null) {
                array_shift($groups); // The help button reveals the first unsolved group.

                continue;
            }
            $this->selection($picks, 3, array_merge(...array_column($groups, 'words')));
            foreach ($groups as $key => $group) {
                if (! array_diff($picks, $group['words'])) {
                    unset($groups[$key]);
                    $bonus += 20;

                    continue 2;
                }
            }
            $this->check(false);
        }

        return $bonus;
    }

    private function gardens(array $gardens, array $answers): int
    {
        $bonus = 0;
        foreach ($answers as $index => $path) {
            if ($path === null) {
                continue; // Revealed route.
            }
            $garden = $gardens[$index];
            $size = $garden['size'];
            $this->check(is_array($path) && array_is_list($path) && count($path) >= 2 && count($path) <= $size ** 2);
            $this->check($path[0] === $garden['route'][0] && end($path) === last($garden['route']));
            $seen = [];
            foreach ($path as $i => $square) {
                $this->check(is_int($square) && $square >= 0 && $square < $size ** 2 && ! isset($seen[$square]));
                if ($i > 0) {
                    $previous = $path[$i - 1];
                    $vertical = abs(intdiv($square, $size) - intdiv($previous, $size));
                    $horizontal = abs($square % $size - $previous % $size);
                    $this->check($vertical + $horizontal === 1);
                }
                $seen[$square] = true;
            }
            $this->check(! array_diff($garden['flowers'], $path));
            $bonus += 20;
        }

        return $bonus;
    }

    private function timelines(array $rounds, array $answers): int
    {
        $bonus = 0;
        foreach ($answers as $i => $picks) {
            $this->selection($picks, 3, [0, 1, 2]);
            $events = $rounds[$i]['events'];
            $years = array_map(fn ($choice) => $events[$choice]['year'], $picks);
            if ($years[0] < $years[1] && $years[1] < $years[2]) {
                $bonus += 20;
            }
        }

        return $bonus;
    }

    private function postcard(array $pieces, array $moves): int
    {
        $bonus = 60;
        $goal = array_keys($pieces);
        foreach ($moves as $move) {
            $this->check($pieces !== $goal);
            if ($move === null) {
                $a = array_key_first(array_diff_assoc($pieces, $goal));
                $b = array_search($a, $pieces, true);
                $bonus -= 10;
            } else {
                $this->selection($move, 2, $goal);
                [$a, $b] = $move;
                $this->check($pieces[$a] !== $a && $pieces[$b] !== $b);
            }
            [$pieces[$a], $pieces[$b]] = [$pieces[$b], $pieces[$a]];
        }
        $this->check($pieces === $goal);

        return $bonus;
    }

    /** Each selection must contain distinct, in-range values of the right type. */
    private function selection(mixed $picks, int $count, array $options): void
    {
        $this->check(is_array($picks) && array_is_list($picks) && count($picks) === $count);
        foreach ($picks as $pick) {
            $this->check(in_array($pick, $options, true));
        }
        $this->check(count(array_unique($picks)) === $count);
    }

    private function check(bool $valid): void
    {
        if (! $valid) {
            throw ValidationException::withMessages(['proof' => 'The moves do not match today’s challenge. Please reload and try again.']);
        }
    }
}
