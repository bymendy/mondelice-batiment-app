<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

/**
 * Tâche 3.7, lot B1 : page du client, sans compte ni mot de passe. L'accès
 * se fait par le jeton du lien personnel (48 lettres et chiffres). Le nombre
 * de demandes par minute est limité.
 */
Route::middleware('throttle:30,1')->group(function () {
    Route::get('documents/{jeton}', [\App\Http\Controllers\DocumentPublicController::class, 'show'])
        ->where('jeton', '[A-Za-z0-9]{48}')->name('document.public');
    Route::post('documents/{jeton}/telecharger', [\App\Http\Controllers\DocumentPublicController::class, 'telecharger'])
        ->where('jeton', '[A-Za-z0-9]{48}')->name('document.public.telecharger');
});
