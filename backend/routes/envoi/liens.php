<?php

use App\Http\Controllers\Api\EnvoiLiensHotesController;
use Illuminate\Support\Facades\Route;

// ENV-L5B : hôtes de liens surveillés (contrat liens.yaml). Lecture `users.manage`. Reprise : propriétaire, ET opérateur plateforme avec
// double authentification, vérifiés dans le contrôleur (avant de consommer un code).
Route::middleware('permission:users.manage')->group(function () {
    Route::get('/envoi/liens/hotes', [EnvoiLiensHotesController::class, 'index']);
    Route::get('/envoi/liens/hotes/{id}/controles', [EnvoiLiensHotesController::class, 'controles'])->where('id', '[0-9]{1,18}');
});
Route::post('/envoi/liens/hotes/{id}/reprise', [EnvoiLiensHotesController::class, 'reprise'])->where('id', '[0-9]{1,18}')->middleware('permission:workspaces.manage');
