<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class PlayForMemoriesBoard
{
    public const LIFETIME_MINUTES = 30 * 24 * 60;

    public function standings(?string $id): array
    {
        return $this->board($id);
    }

    public function save(string $id, string $name, array $scores): array
    {
        return $this->board($id, function (array &$players) use ($id, $name, $scores): void {
            foreach ($players as $key => $player) {
                if ($key !== $id && mb_strtolower($player['name']) === mb_strtolower($name)) {
                    throw ValidationException::withMessages(['name' => 'That nickname is in use. Try adding a number.']);
                }
            }

            // Older profiles only have the first seven days. Treat added games as unplayed.
            $previous = array_pad($players[$id]['scores'] ?? [], count($scores), null);
            $players[$id] = [
                'name' => $name,
                'scores' => array_map('max', $scores, $previous),
                'expires' => now()->addMinutes(self::LIFETIME_MINUTES)->timestamp,
            ];
        });
    }

    public function leave(?string $id): array
    {
        return $this->board(null, function (array &$players) use ($id): void {
            unset($players[$id]);
        });
    }

    private function board(?string $id, ?callable $change = null): array
    {
        $file = 'play-for-memories-'.app()->environment().'.json';
        $path = Storage::disk('local')->path($file);

        // Keep read-modify-write atomic across local browser sessions, including ties.
        $players = Cache::store('file')->lock($file, 10)->block(3, function () use ($path, $change): array {
            $saved = File::exists($path) ? File::json($path, JSON_THROW_ON_ERROR) : [];
            $now = now()->timestamp;
            $players = array_filter($saved, static fn ($row) => $row['expires'] > $now);
            if ($change) {
                $change($players);
            }
            if ($players !== $saved) {
                File::ensureDirectoryExists(dirname($path));
                File::replace($path, json_encode($players, JSON_THROW_ON_ERROR), 0600);
            }

            return $players;
        });

        return $this->rank($players, $id);
    }

    private function rank(array $players, ?string $id): array
    {
        $entries = [];
        foreach ($players as $key => $player) {
            $scores = array_filter($player['scores']);
            rsort($scores);
            $entries[] = [
                'name' => $player['name'],
                'points' => array_sum(array_slice($scores, 0, 5)),
                'days' => count($scores),
                'me' => $key === $id,
            ];
        }
        usort($entries, static fn ($a, $b) => $b['points'] <=> $a['points'] ?: strcasecmp($a['name'], $b['name']));

        $me = null;
        foreach ($entries as $i => $entry) {
            $entries[$i]['rank'] = $i && $entries[$i - 1]['points'] === $entry['points']
                ? $entries[$i - 1]['rank']
                : $i + 1;
            if ($entry['me']) {
                $me = $entries[$i];
                unset($me['me']);
            }
        }

        return ['entries' => $entries, 'me' => $me];
    }
}
