<?php

use App\Http\Controllers\Fundraising\InvestorAccessController;
use App\Http\Controllers\Fundraising\InvestorRoomController;
use App\Http\Middleware\FundraisingAccess;
use App\Services\Fundraising\FundraisingStore;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', FundraisingAccess::class])
    ->where(['roundId' => '[a-zA-Z0-9-]+'])
    ->group(function () {
        // Keep in-flight forms and asset requests working for existing tabs under the old path.
        $roomEndpoints = static function () {
            Route::get('assets/{file}', [InvestorRoomController::class, 'asset'])->name('asset');
            Route::post('access', [InvestorAccessController::class, 'send'])->middleware('throttle:10,15,fundraising-send')->name('access.send');
            Route::post('verify', [InvestorAccessController::class, 'verify'])->middleware('throttle:20,10,fundraising-verify')->name('access.verify');
            Route::post('logout', [InvestorAccessController::class, 'logout'])->name('logout');
            Route::post('actions', [InvestorRoomController::class, 'action'])->middleware('throttle:60,1,fundraising-investor')->name('action');
        };

        Route::prefix('investor/{roundId}')->name('investors.')->group(function () use ($roomEndpoints) {
            Route::get('/', [InvestorRoomController::class, 'room'])->name('room');
            $roomEndpoints();
        });

        Route::prefix('investors/{roundId}')->name('legacy.investors.')->group(function () use ($roomEndpoints) {
            Route::get('/', static function (Request $request, FundraisingStore $store, string $roundId) {
                abort_if($store->roundStatus($roundId) === 'draft', 404);
                $params = ['roundId' => $roundId];
                if ($request->query('returning') === '1') {
                    $params['returning'] = 1;
                }

                return new RedirectResponse(route('investors.room', $params, false));
            })->name('room');
            $roomEndpoints();
        });
    });

Route::middleware(['web', FundraisingAccess::class.':management'])
    ->prefix('admin/fundraising')
    ->name('fundraising.')
    ->group(function () {
        Route::get('/', [InvestorRoomController::class, 'manage'])->name('manage');
        Route::get('assets/{file}', [InvestorRoomController::class, 'managementAsset'])->name('asset');
        Route::post('actions', [InvestorRoomController::class, 'managementAction'])->middleware('throttle:120,1,fundraising-management')->name('action');
    });
