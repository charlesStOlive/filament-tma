<?php

use CharlesStOlive\FilamentTma\Http\Controllers\MediaController;
use CharlesStOlive\FilamentTma\Http\Controllers\ObserveClientController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth'])
    ->get('tma/media/{media}', MediaController::class)
    ->name('filament-tma.media');

Route::middleware(['web', 'auth'])
    ->post('tma/hosted/observe', ObserveClientController::class)
    ->name('filament-tma.hosted.observe');
