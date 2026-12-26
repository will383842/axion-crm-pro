<?php

use App\Http\Controllers\Api\EnvoiReponsesController;
use App\Http\Controllers\Api\EnvoiValidationsController;
use Illuminate\Support\Facades\Route;

// R12 : réponses (contrat reponses.yaml). Lecture `users.manage` ; gestes `workspaces.manage` (owner seul).
// « raccourcis » avant « {id} ». `repondre` passe par toutes les portes d'envoi : éteint (défaut), 409 `envoi_ferme_palier_0`.
Route::middleware('permission:users.manage')->group(function () {
    Route::get('/envoi/reponses', [EnvoiReponsesController::class, 'index']);
    Route::get('/envoi/reponses/raccourcis', [EnvoiReponsesController::class, 'raccourcis']);
    Route::get('/envoi/reponses/{id}', [EnvoiReponsesController::class, 'show']);
});
Route::middleware('permission:workspaces.manage')->group(function () {
    Route::post('/envoi/reponses/{id}/classer', [EnvoiReponsesController::class, 'classer']);
    Route::post('/envoi/reponses/{id}/annuler', [EnvoiReponsesController::class, 'annuler']);
    Route::post('/envoi/reponses/{id}/rattacher', [EnvoiReponsesController::class, 'rattacher']);
    Route::post('/envoi/reponses/{id}/creer-fiche', [EnvoiReponsesController::class, 'creerFiche']);
    Route::post('/envoi/reponses/{id}/repondre', [EnvoiReponsesController::class, 'repondre']);
});

// Messages retenus par un filtre anti-spam, à valider à la main. Droits des campagnes : lecture `users.manage`, gestes `workspaces.manage`.
Route::get('/envoi/validations', [EnvoiValidationsController::class, 'index'])->middleware('permission:users.manage');
Route::post('/envoi/validations/{id}/valider', [EnvoiValidationsController::class, 'valider'])->where('id', '[0-9]{1,18}')->middleware('permission:workspaces.manage');
Route::post('/envoi/validations/{id}/abandonner', [EnvoiValidationsController::class, 'abandonner'])->where('id', '[0-9]{1,18}')->middleware('permission:workspaces.manage');
Route::post('/envoi/validations/{id}/reponse', [EnvoiValidationsController::class, 'reponse'])->where('id', '[0-9]{1,18}')->middleware('permission:workspaces.manage');
