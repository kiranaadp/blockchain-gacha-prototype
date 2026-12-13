<?php

use App\Http\Controllers\Web\PlayerAuthController;
use App\Http\Controllers\Web\PlayerController;
use Illuminate\Support\Facades\Route;

// Public Entry & Audit Pages
Route::get('/', [PlayerController::class, 'splash'])->name('player.splash');
Route::get('/onboarding', [PlayerController::class, 'onboarding'])->name('player.onboarding');
Route::get('/verify', [PlayerController::class, 'audit'])->name('player.verify');

// Guest Authentication Routes
Route::middleware('guest')->group(function (): void {
    Route::get('/login', [PlayerAuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [PlayerAuthController::class, 'login'])->name('player.login.submit');
    Route::get('/register', [PlayerAuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [PlayerAuthController::class, 'register'])->name('player.register.submit');
});

// Authenticated Player Application Routes
Route::middleware('auth')->group(function (): void {
    Route::post('/logout', [PlayerAuthController::class, 'logout'])->name('player.logout');
    Route::get('/dashboard', [PlayerController::class, 'dashboard'])->name('player.dashboard');
    Route::get('/wallet', [PlayerController::class, 'wallet'])->name('player.wallet');
    Route::get('/scan', [PlayerController::class, 'scan'])->name('player.scan');
    Route::get('/pull/confirmation', [PlayerController::class, 'pullConfirmation'])->name('player.pull.confirmation');
    Route::get('/pulls/{pull_id}/receipt', [PlayerController::class, 'receipt'])->name('player.pulls.receipt');
    Route::get('/pulls/{pull_id}/result', [PlayerController::class, 'drawResult'])->name('player.pulls.result');
    Route::get('/history', [PlayerController::class, 'history'])->name('player.history');
    Route::get('/profile', [PlayerController::class, 'profile'])->name('player.profile');
});
