<?php

use App\Modules\Identity\Presentation\WorkspaceController;
use Illuminate\Support\Facades\Route;

Route::get('/v1/workspaces/{workspace}', [WorkspaceController::class, 'apiShow'])->middleware('throttle:60,1');
