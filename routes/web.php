<?php

use App\Modules\Identity\Presentation\SessionController;
use App\Modules\Identity\Presentation\WorkspaceController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => view('welcome'));
Route::middleware('guest')->group(function (): void {
    Route::get('/login', [SessionController::class, 'create'])->name('login');
    Route::post('/login', [SessionController::class, 'store'])->middleware('throttle:5,1');
});
Route::middleware('auth')->group(function (): void {
    Route::post('/logout', [SessionController::class, 'destroy'])->name('logout');
    Route::get('/workspaces', [WorkspaceController::class, 'index'])->name('workspaces.index');
    Route::get('/workspaces/{workspace}', [WorkspaceController::class, 'show'])->name('workspaces.show');
    Route::post('/workspaces/{workspace}/keys', [WorkspaceController::class, 'issue'])->name('keys.issue')->middleware('throttle:10,1');
    Route::delete('/workspaces/{workspace}/keys/{key}', [WorkspaceController::class, 'revoke'])->name('keys.revoke');
});
