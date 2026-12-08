<?php

use App\Http\Controllers\Api\VsdcBridgeController;
use App\Http\Middleware\AuthenticateVsdcBridge;
use Illuminate\Support\Facades\Route;

// CloudOne VSDC bridge agent (see bridge/README.md).

// The setup wizard has no token yet: it trades a one-time setup code for one.
Route::post('vsdc-bridge/pair', [VsdcBridgeController::class, 'pair'])
    ->middleware('throttle:10,1')
    ->name('api.vsdc-bridge.pair');

// Everything else is authenticated by the company's bridge token.
Route::middleware([AuthenticateVsdcBridge::class, 'throttle:240,1'])
    ->prefix('vsdc-bridge')
    ->name('api.vsdc-bridge.')
    ->group(function () {
        Route::get('hello', [VsdcBridgeController::class, 'hello'])->name('hello');
        Route::post('poll', [VsdcBridgeController::class, 'poll'])->name('poll');
        Route::post('jobs/{job}/result', [VsdcBridgeController::class, 'result'])->whereNumber('job')->name('result');
    });
