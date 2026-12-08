<?php

use App\Modules\Alerts\Presentation\AlertController;
use App\Modules\Delivery\Presentation\ReceiptController;
use App\Modules\Developer\Presentation\DeveloperController;
use App\Modules\Developer\Presentation\ManagementController;
use App\Modules\Identity\Presentation\WorkspaceController;
use App\Modules\Ingestion\Presentation\IngressController;
use App\Modules\Reporting\Presentation\ReportController;
use App\Modules\Simulator\Presentation\SimulatorController;
use Illuminate\Support\Facades\Route;

Route::post('/v1/provider-receipts/{provider}', [ReceiptController::class, 'receive'])->middleware('throttle:120,1');
Route::get('/v1/workspaces/{workspace}', [WorkspaceController::class, 'apiShow'])->middleware('throttle:60,1');

Route::post('/v1/events/{source}', [IngressController::class, 'native'])->middleware('throttle:120,1');
Route::post('/v1/telegram-updates/{source}', [IngressController::class, 'telegram'])->middleware('throttle:120,1');
Route::post('/v1/inbound/{channel}/{source}', [IngressController::class, 'inbound'])->whereIn('channel', ['email', 'telegram', 'bale', 'sms'])->middleware('throttle:120,1');
Route::post('/v1/webhooks/{source}', [IngressController::class, 'webhook'])->middleware('throttle:120,1');

Route::get('/v1/workspaces/{workspace}/reports', [ReportController::class, 'api'])->middleware('throttle:10,1');
Route::get('/v1/workspaces/{workspace}/retention', [ReportController::class, 'apiRetention'])->middleware('throttle:10,1');
Route::post('/v1/workspaces/{workspace}/retention/content', [ReportController::class, 'apiContent'])->middleware('throttle:10,1');
Route::get('/v1/workspaces/{workspace}/reports/rollups', [ReportController::class, 'apiRollups'])->middleware('throttle:10,1');
Route::post('/v1/workspaces/{workspace}/reports/rollups', [ReportController::class, 'apiRefresh'])->middleware('throttle:5,1');
Route::get('/v1/workspaces/{workspace}/reports/{dataset}', [ReportController::class, 'history'])->whereIn('dataset', ['alerts', 'deliveries', 'attempts', 'audit'])->middleware('throttle:30,1');
Route::post('/v1/workspaces/{workspace}/simulator/live', [SimulatorController::class, 'apiLive'])->middleware('throttle:5,1');
Route::get('/v1/workspaces/{workspace}/simulator/live/{id}', [SimulatorController::class, 'apiLiveStatus'])->middleware('throttle:30,1');
Route::post('/v1/workspaces/{workspace}/simulator/replay', [SimulatorController::class, 'apiReplay'])->middleware('throttle:5,1');
Route::post('/v1/workspaces/{workspace}/simulator', [SimulatorController::class, 'api'])->middleware('throttle:10,1');
Route::get('/v1/workspaces/{workspace}/alerts', [AlertController::class, 'apiIndex'])->middleware('throttle:60,1');
Route::get('/v1/workspaces/{workspace}/alerts/{alert}', [AlertController::class, 'apiShow'])->middleware('throttle:60,1');

Route::prefix('/v1/workspaces/{workspace}')->middleware('throttle:60,1')->group(function (): void {
    Route::get('/rules/{rule}/versions', [DeveloperController::class, 'ruleVersions']);
    Route::post('/sources', [DeveloperController::class, 'createSource']);
    Route::post('/sources/{source}/manual', [DeveloperController::class, 'manual']);
    Route::post('/rules', [DeveloperController::class, 'publishRule']);
    Route::post('/alerts/{alert}/actions/{action}', [DeveloperController::class, 'action'])->whereIn('action', ['resolve', 'acknowledge', 'silence', 'unsilence']);
    Route::get('/provider-catalog', [ManagementController::class, 'catalog']);
    Route::get('/members', [ManagementController::class, 'members']);
    Route::get('/{resource}/{id}/versions', [ManagementController::class, 'versions'])->whereIn('resource', ['adapters', 'templates']);
    Route::post('/{resource}/preview', [ManagementController::class, 'preview'])->whereIn('resource', ['adapters', 'templates']);
    Route::post('/{resource}', [ManagementController::class, 'create'])->whereIn('resource', ['adapters', 'templates', 'destinations', 'providers', 'schedules', 'contacts', 'groups', 'rotations', 'maintenance', 'api-keys', 'members', 'retention']);
    Route::post('/{resource}/{id}/{operation}', [ManagementController::class, 'change'])->whereIn('resource', ['sources', 'rules', 'schedules', 'destinations', 'providers', 'maintenance', 'contacts', 'groups', 'rotations', 'api-keys', 'members'])->whereIn('operation', ['enabled', 'rotate', 'adapter', 'rollback', 'configure', 'receipt-token', 'assign-provider', 'probe', 'verify', 'update', 'overrides', 'revoke', 'remove']);
    Route::get('/{resource}', [DeveloperController::class, 'index'])->whereIn('resource', ['sources', 'events', 'rules', 'destinations', 'providers', 'schedules', 'contacts', 'groups', 'rotations', 'templates', 'adapters', 'maintenance', 'overrides', 'deliveries', 'attempts', 'api-keys']);
    Route::get('/{resource}/{id}', [DeveloperController::class, 'show'])->whereIn('resource', ['sources', 'events', 'rules', 'destinations', 'providers', 'schedules', 'contacts', 'groups', 'rotations', 'templates', 'adapters', 'maintenance', 'overrides', 'deliveries', 'attempts', 'api-keys']);
});
