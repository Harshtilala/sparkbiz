<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\EmailController;
use App\Http\Controllers\GmailController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return auth()->check()
        ? redirect()->route('emails.index')
        : redirect()->route('login');
});

// Guest authentication routes
Route::middleware('guest')->group(function (): void {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');

    Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:10,1');
});

// Authenticated routes (before approval)
Route::middleware('auth')->group(function (): void {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    Route::get('/pending-approval', [AuthController::class, 'pendingApproval'])->name('pending-approval');
});

// Approved user routes (inbox + Gmail OAuth + sync + bulk delete)
Route::middleware(['auth', 'approved'])->group(function (): void {
    Route::get('/emails', [EmailController::class, 'index'])->name('emails.index');
    Route::delete('/emails/bulk', [EmailController::class, 'bulkDestroy'])->name('emails.bulk-destroy');
    Route::post('/emails/{id}/analyze', [EmailController::class, 'analyzeOne'])->whereNumber('id')->middleware('throttle:20,1')->name('emails.analyze-one');
    Route::post('/emails/{id}/reply/draft', [EmailController::class, 'draftReply'])->whereNumber('id')->middleware('throttle:20,1')->name('emails.reply-draft');
    Route::post('/emails/{id}/reply', [EmailController::class, 'sendReply'])->whereNumber('id')->middleware('throttle:15,1')->name('emails.reply-send');
    Route::get('/emails/{id}', [EmailController::class, 'show'])->whereNumber('id')->name('emails.show');

    Route::get('/gmail/connect', [GmailController::class, 'connect'])->name('gmail.connect');
    Route::get('/gmail/callback', [GmailController::class, 'callback'])->name('gmail.callback');
    Route::post('/gmail/disconnect', [GmailController::class, 'disconnect'])->name('gmail.disconnect');
    Route::post('/gmail/sync', [GmailController::class, 'sync'])->middleware('throttle:10,1')->name('gmail.sync');
});

// Admin approval management routes
Route::middleware(['auth', 'approved', 'admin'])->prefix('admin')->name('admin.')->group(function (): void {
    Route::get('/users', [AdminController::class, 'index'])->name('users.index');
    Route::post('/users/{user}/approve', [AdminController::class, 'approve'])->name('users.approve');
    Route::post('/users/{user}/revoke', [AdminController::class, 'revoke'])->name('users.revoke');
});
