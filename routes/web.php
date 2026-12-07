<?php

use App\Http\Controllers\ReadinessController;
use App\Modules\Adapters\Presentation\AdapterController;
use App\Modules\Alerts\Presentation\AlertController;
use App\Modules\Alerts\Presentation\MaintenanceController;
use App\Modules\Identity\Presentation\MemberController;
use App\Modules\Identity\Presentation\SessionController;
use App\Modules\Identity\Presentation\WorkspaceController;
use App\Modules\Ingestion\Presentation\SourceController;
use App\Modules\Scheduling\Presentation\ScheduleController;
use App\Modules\Templates\Presentation\TemplateController;
use Illuminate\Support\Facades\Route;

Route::get('/ready', ReadinessController::class)->middleware('throttle:30,1');
Route::get('/', fn () => view('welcome'));
Route::middleware('guest')->group(function (): void {
    Route::get('/login', [SessionController::class, 'create'])->name('login');
    Route::post('/login', [SessionController::class, 'store'])->middleware('throttle:5,1');
});
Route::middleware('auth')->group(function (): void {
    Route::post('/logout', [SessionController::class, 'destroy'])->name('logout');
    Route::get('/workspaces', [WorkspaceController::class, 'index'])->name('workspaces.index');
    Route::get('/workspaces/{workspace}', [WorkspaceController::class, 'show'])->name('workspaces.show');
    Route::get('/workspaces/{workspace}/schedules', [ScheduleController::class, 'index'])->name('schedules.index');
    Route::post('/workspaces/{workspace}/schedules', [ScheduleController::class, 'store'])->middleware('throttle:30,1');
    Route::post('/workspaces/{workspace}/schedules/{schedule}/toggle', [ScheduleController::class, 'toggle']);
    Route::get('/workspaces/{workspace}/sources', [SourceController::class, 'index'])->name('sources.index');
    Route::get('/workspaces/{workspace}/events/{event}', [SourceController::class, 'event'])->name('events.show');
    Route::post('/workspaces/{workspace}/sources', [SourceController::class, 'store'])->name('sources.store');
    Route::post('/workspaces/{workspace}/sources/{source}/rotate', [SourceController::class, 'rotate'])->name('sources.rotate');
    Route::post('/workspaces/{workspace}/sources/{source}/toggle', [SourceController::class, 'toggle'])->name('sources.toggle');
    Route::get('/workspaces/{workspace}/adapters', [AdapterController::class, 'index'])->name('adapters.index');
    Route::post('/workspaces/{workspace}/adapters', [AdapterController::class, 'publish'])->name('adapters.publish')->middleware('throttle:30,1');
    Route::post('/workspaces/{workspace}/adapters/preview', [AdapterController::class, 'preview'])->name('adapters.preview')->middleware('throttle:30,1');
    Route::get('/workspaces/{workspace}/adapters/{version}/export', [AdapterController::class, 'export'])->name('adapters.export');
    Route::post('/workspaces/{workspace}/sources/{source}/adapter', [AdapterController::class, 'bind'])->name('sources.adapter');
    Route::get('/workspaces/{workspace}/templates', [TemplateController::class, 'index'])->name('templates.index');
    Route::post('/workspaces/{workspace}/templates', [TemplateController::class, 'publish'])->middleware('throttle:30,1');
    Route::post('/workspaces/{workspace}/templates/preview', [TemplateController::class, 'preview'])->middleware('throttle:30,1');
    Route::get('/workspaces/{workspace}/maintenance', [MaintenanceController::class, 'index'])->name('maintenance.index');
    Route::post('/workspaces/{workspace}/maintenance', [MaintenanceController::class, 'store'])->middleware('throttle:30,1');
    Route::post('/workspaces/{workspace}/maintenance/{window}/toggle', [MaintenanceController::class, 'toggle']);
    Route::get('/workspaces/{workspace}/alerts', [AlertController::class, 'index'])->name('alerts.index');
    Route::get('/workspaces/{workspace}/alerts/{alert}', [AlertController::class, 'show'])->name('alerts.show');
    Route::post('/workspaces/{workspace}/alerts/{alert}/resolve', [AlertController::class, 'resolve'])->name('alerts.resolve');
    Route::post('/workspaces/{workspace}/alerts/{alert}/actions/{action}', [AlertController::class, 'action'])->whereIn('action', ['acknowledge', 'silence', 'unsilence'])->middleware('throttle:30,1');
    Route::post('/workspaces/{workspace}/rules', [AlertController::class, 'publish'])->middleware('throttle:30,1');
    Route::get('/workspaces/{workspace}/rules/{rule}/history', [AlertController::class, 'ruleHistory'])->name('rules.history');
    Route::post('/workspaces/{workspace}/rules/{rule}/rollback', [AlertController::class, 'rollback'])->middleware('throttle:30,1');
    Route::post('/workspaces/{workspace}/rules/{rule}/toggle', [AlertController::class, 'toggleRule']);
    Route::post('/workspaces/{workspace}/destinations', [AlertController::class, 'destination'])->middleware('throttle:30,1');
    Route::post('/workspaces/{workspace}/destinations/{destination}/toggle', [AlertController::class, 'toggleDestination']);
    Route::post('/workspaces/{workspace}/members', [MemberController::class, 'store'])->name('members.store');
    Route::delete('/workspaces/{workspace}/members/{member}', [MemberController::class, 'destroy'])->whereNumber('member')->name('members.destroy');
    Route::post('/workspaces/{workspace}/keys', [WorkspaceController::class, 'issue'])->name('keys.issue')->middleware('throttle:10,1');
    Route::delete('/workspaces/{workspace}/keys/{key}', [WorkspaceController::class, 'revoke'])->name('keys.revoke');
});
