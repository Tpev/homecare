<?php

use App\Http\Controllers\PlayForMemoriesController;
use Illuminate\Support\Facades\Route;

Route::middleware('web')->prefix('play-for-memories')->controller(PlayForMemoriesController::class)
    ->group(function (): void {
        Route::get('/', 'index')->name('play-for-memories');
        Route::get('leaderboard', 'leaderboard')->name('play-for-memories.leaderboard');
        Route::post('leaderboard', 'save')->middleware('throttle:30,1,memories-save');
        Route::delete('leaderboard', 'leave')->middleware('throttle:15,1,memories-leave');
    });
