<?php

use App\Enums\AccountLinkPurpose;
use App\Http\Controllers\AccountLinkController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DemoLoginController;
use App\Http\Controllers\FirstSetupController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\PublicQueueController;
use App\Http\Controllers\QueueController;
use App\Http\Controllers\UsersController;
use App\Models\User;
use Illuminate\Support\Facades\Route;

Route::get('/', [HomeController::class, 'index'])
    ->name('home');

Route::get('/q/{virtualQueue:public_id}', [PublicQueueController::class, 'show'])
    ->name('queue.public');

Route::get('/first-setup', [FirstSetupController::class, 'show'])
    ->name('setup.show');

// "Forgot password" and the one-time links. Fortify's own password routes stay
// disabled: they tell the visitor whether an account exists.
Route::get('/forgot-password', [AccountLinkController::class, 'request'])
    ->name('password.request');

Route::middleware('throttle:30,1')->group(function () {
    foreach (AccountLinkPurpose::cases() as $purpose) {
        $prefix = $purpose === AccountLinkPurpose::Invitation ? '/invitation' : '/reset-password';

        Route::get($prefix.'/{userId}/{token}', [AccountLinkController::class, 'open'])
            ->whereNumber('userId')
            ->where('token', '[a-f0-9]{64}')
            ->defaults('purpose', $purpose->value)
            ->name($purpose->openRoute());

        Route::get($prefix.'/{userId}', [AccountLinkController::class, 'show'])
            ->whereNumber('userId')
            ->defaults('purpose', $purpose->value)
            ->name($purpose->formRoute());
    }
});

// Answers 404 everywhere except on the demo instance.
Route::post('/demo/login/{role}', [DemoLoginController::class, 'store'])
    ->middleware('throttle:30,1')
    ->name('demo.login');

Route::middleware('auth')->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])
        ->name('dashboard');

    Route::view('/account/password', 'pages.account-password')
        ->name('account.password');

    Route::get('/users', [UsersController::class, 'index'])
        ->name('users.index')
        ->middleware('can:viewAny,'.User::class);

    Route::get('/users/{user}', [UsersController::class, 'edit'])
        ->name('users.edit')
        ->middleware('can:manage,'.User::class);

    Route::view('/audit-log', 'pages.audit-log')
        ->name('audit.index')
        ->middleware('can:viewAny,'.User::class);

    Route::get('/queues/{virtualQueue}', [QueueController::class, 'show'])
        ->name('queue.show')
        ->middleware('can:view,virtualQueue');

    Route::middleware('can:update,virtualQueue')->group(function () {
        Route::get('/queues/{virtualQueue}/settings', [QueueController::class, 'settings'])->name('queue.settings');
        Route::get('/queues/{virtualQueue}/service-points', [QueueController::class, 'servicePoints'])->name('queue.service-points');
        Route::get('/queues/{virtualQueue}/access', [QueueController::class, 'access'])->name('queue.access');
        Route::get('/queues/{virtualQueue}/sessions', [QueueController::class, 'sessions'])->name('queue.sessions');
        // Scoped: a run of another queue is a 404, not somebody else's data.
        Route::get('/queues/{virtualQueue}/sessions/{session}', [QueueController::class, 'session'])
            ->scopeBindings()
            ->name('queue.session');
    });
});
