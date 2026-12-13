<?php

declare(strict_types=1);

use App\Http\Controllers\Packing\AgentApiController;
use App\Http\Middleware\AuthenticatePackingAgent;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| The packing recording service's API
|--------------------------------------------------------------------------
|
| Called by the service on the warehouse PC (packing-agent/), signed in with
| its key. No session, no cookies: just the key over HTTPS.
*/

Route::middleware([AuthenticatePackingAgent::class, 'throttle:600,1', SubstituteBindings::class])
    ->prefix('api/packing-agent')
    ->name('packing-agent.')
    ->group(function (): void {
        Route::get('config', [AgentApiController::class, 'config'])->name('config');
        Route::post('heartbeat', [AgentApiController::class, 'heartbeat'])->name('heartbeat');
        Route::get('jobs', [AgentApiController::class, 'jobs'])->name('jobs');
        Route::post('sessions/{session:uuid}/uploads', [AgentApiController::class, 'beginUpload'])->name('uploads.begin');
        Route::put('uploads/{upload}/chunks/{index}', [AgentApiController::class, 'chunk'])->whereNumber('index')->name('uploads.chunk');
        Route::post('uploads/{upload}/finish', [AgentApiController::class, 'finishUpload'])->name('uploads.finish');
        Route::post('sessions/{session:uuid}/close', [AgentApiController::class, 'closeOut'])->name('sessions.close');
        Route::post('sessions/{session:uuid}/ai', [AgentApiController::class, 'ai'])->name('sessions.ai');
        Route::post('cameras/{camera}/preview', [AgentApiController::class, 'preview'])->name('cameras.preview');
        Route::post('commands/{command}', [AgentApiController::class, 'commandDone'])->name('commands.done');
        Route::get('references', [AgentApiController::class, 'references'])->name('references');
        Route::get('references/{item}/image', [AgentApiController::class, 'referenceImage'])->name('references.image');
    });
