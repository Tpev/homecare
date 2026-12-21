<?php

namespace App\Http\Controllers;

use App\Services\PlayForMemoriesBoard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PlayForMemoriesController extends Controller
{
    private const COOKIE = 'memories_player';

    private const PATH = '/play-for-memories';

    // Each game awards 40 for completion, plus up to 60 in these increments.
    private const SCORE_STEPS = [12, 20, 20, 10, 20, 20, 20, 20, 20, 10];

    private const HEADERS = [
        'X-Robots-Tag' => 'noindex, nofollow',
        'Cache-Control' => 'no-store, private',
        'Referrer-Policy' => 'no-referrer',
    ];

    public function index(): Response
    {
        // Keep the original cache key so existing previews keep their first day.
        $start = Cache::store(app()->runningUnitTests() ? 'array' : 'file')
            ->rememberForever('memories-week-one-'.app()->environment(), fn () => today());
        $day = 1 + (int) $start->diffInDays(today(), true) % count(self::SCORE_STEPS);

        return response()->view('play-for-memories', ['day' => $day], 200, self::HEADERS);
    }

    public function leaderboard(Request $request, PlayForMemoriesBoard $board): JsonResponse
    {
        return response()->json($board->standings($request->cookie(self::COOKIE)), 200, self::HEADERS);
    }

    public function save(Request $request, PlayForMemoriesBoard $board): JsonResponse
    {
        $rules = [
            'name' => ['bail', 'required', 'string', 'max:24', "regex:/^[\p{L}\p{N}][\p{L}\p{M}\p{N} .’'-]*$/uD"],
            'scores' => ['required', 'list', 'size:'.count(self::SCORE_STEPS)],
        ];
        foreach (self::SCORE_STEPS as $day => $step) {
            $rules["scores.$day"] = ['bail', 'nullable', 'integer:strict', Rule::in(range(40, 100, $step))];
        }

        $data = $request->validate($rules, [
            'name.regex' => 'Start with a letter or number. You can also use spaces, periods, hyphens and apostrophes.',
        ]);
        if (! array_filter($data['scores'])) {
            throw ValidationException::withMessages(['scores' => 'Finish a challenge before joining the leaderboard.']);
        }

        $id = $request->cookie(self::COOKIE) ?? Str::random(40);
        $standings = $board->save($id, Str::squish($data['name']), $data['scores']);

        return response()->json($standings, 200, self::HEADERS)
            ->cookie(self::COOKIE, $id, PlayForMemoriesBoard::LIFETIME_MINUTES, self::PATH, null, $request->isSecure(), true, false, 'lax');
    }

    public function leave(Request $request, PlayForMemoriesBoard $board): JsonResponse
    {
        return response()->json($board->leave($request->cookie(self::COOKIE)), 200, self::HEADERS)
            ->withoutCookie(self::COOKIE, self::PATH);
    }
}
