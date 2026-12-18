<?php

use App\Http\Controllers\CareCleanupController;
use App\Http\Controllers\ContactCenterCardController;
use App\Http\Controllers\CustomerCareController;
use App\Http\Middleware\CareHoursPrivacyHeaders;
use App\Http\Middleware\EnsureCustomerCareAccess;
use App\Livewire\CustomerCare\ContactCenter;
use Illuminate\Support\Facades\Route;

// Dedicated CS workflow access; existing administrator billing/refund routes stay administrator-only.
Route::middleware(['auth', EnsureCustomerCareAccess::class, CareHoursPrivacyHeaders::class])
    ->prefix('admin/customer-care')->name('customer-care.')->group(function (): void {
        Route::get('/', [CustomerCareController::class, 'index'])->name('index');
        Route::get('/contact-center', ContactCenter::class)->name('contact-center');
        Route::get('/contact-center/{type}/{id}', ContactCenterCardController::class)
            ->whereIn('type', ['lead', 'caregiver'])->whereNumber('id')->name('contact-center.card');
        Route::get('/cleanup', [CareCleanupController::class, 'index'])->name('cleanup');
        Route::get('/requests/{requestId}/cleanup', [CareCleanupController::class, 'archive'])->whereNumber('requestId')->name('cleanup.archive');
        Route::post('/cleanup/preview', [CareCleanupController::class, 'preview'])->middleware('throttle:30,1')->name('cleanup.preview');
        Route::post('/cleanup/apply', [CareCleanupController::class, 'apply'])->middleware('throttle:20,1')->name('cleanup.apply');
        Route::view('/caregiver-pay-guide', 'customer-care.caregiver-pay-guide')->name('caregiver-pay-guide');
        Route::get('/roster', \App\Livewire\CustomerCare\CaregiverRosterWorkspace::class)
            ->middleware(\App\Http\Middleware\EnsureCareRosterAccess::class)->name('roster');
        Route::get('/gifts', [CustomerCareController::class, 'gifts'])->name('gifts');
        Route::post('/customers', [CustomerCareController::class, 'createCustomer'])->middleware('throttle:20,1')->name('customers.store');
        Route::get('/customers/{customer}', [CustomerCareController::class, 'customer'])->whereNumber('customer')->name('customer');
        Route::post('/customers/{customer}/care-assistance', [CustomerCareController::class, 'careAssistance'])->whereNumber('customer')->middleware('throttle:20,1')->name('care-assistance');
        Route::post('/customers/{customer}/credits', [CustomerCareController::class, 'credit'])->whereNumber('customer')->middleware('throttle:20,1')->name('credit');
        Route::get('/customers/{customer}/requests/create', [CustomerCareController::class, 'create'])->whereNumber('customer')->name('create');
        Route::post('/customers/{customer}/requests', [CustomerCareController::class, 'store'])->whereNumber('customer')->name('store');
        Route::get('/requests/{careRequest}', [CustomerCareController::class, 'show'])->whereNumber('careRequest')->name('show');
        Route::get('/requests/{careRequest}/book-again', \App\Livewire\CustomerCare\BookAgain::class)
            ->whereNumber('careRequest')->name('book-again');
        Route::get('/requests/{careRequest}/edit', [CustomerCareController::class, 'edit'])->whereNumber('careRequest')->name('edit');
        Route::post('/requests/{careRequest}', [CustomerCareController::class, 'update'])->whereNumber('careRequest')->name('update');
        Route::post('/requests/{careRequest}/actions', [CustomerCareController::class, 'action'])->whereNumber('careRequest')->middleware('throttle:60,1')->name('action');
    });
