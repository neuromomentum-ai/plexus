<?php

use Illuminate\Support\Facades\Route;
use NeuroMomentum\Plexus\Http\Controllers\HookController;

// The webhook: one public address a caller holding a flow's token asks for a queued run at. Outside the dashboard's group.
Route::post('{slug}', HookController::class)->name('plexus-hook');
