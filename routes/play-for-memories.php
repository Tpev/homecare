<?php

use App\Http\Controllers\MemoryAccountController;
use App\Http\Controllers\MemoryReportController;
use App\Http\Controllers\PlayForMemoriesController;
use App\Http\Middleware\MemoryIdentity;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'admin.email'])->get('admin/play-for-memories', MemoryReportController::class)
    ->name('admin.play-for-memories');

Route::middleware(['web', MemoryIdentity::class])->prefix('play-for-memories')
    ->controller(PlayForMemoriesController::class)->group(function (): void {
        Route::get('/', 'index')->name('play-for-memories');
        Route::get('leaderboard', 'leaderboard')->name('play-for-memories.leaderboard');
        Route::get('archive', 'archive');
        Route::post('start', 'start')->middleware('throttle:60,1,memories-start');
        Route::post('finish', 'finish')->middleware('throttle:60,1,memories-finish');
        Route::post('action', 'action')->middleware('throttle:60,1,memories-action');
        Route::controller(MemoryAccountController::class)->prefix('account')->group(function (): void {
            Route::post('code', 'code')->middleware('throttle:12,1,memories-code');
            Route::post('verify', 'verify')->middleware('throttle:20,1,memories-verify');
            Route::patch('/', 'update')->middleware('throttle:20,1,memories-profile');
            Route::post('logout', 'logout');
            Route::delete('/', 'destroy');
        });
    });
