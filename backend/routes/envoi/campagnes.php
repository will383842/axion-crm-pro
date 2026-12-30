<?php

use App\Http\Controllers\Api\EnvoiCampagnesController;
use App\Http\Controllers\Api\EnvoiForcageLiensController;
use App\Http\Controllers\Api\EnvoiTableauCampagneController;
use App\Http\Controllers\Envoi\CreationController;
use Illuminate\Support\Facades\Route;

// R09 : suivi et gestes des campagnes (contrat campagnes.yaml). Lecture `users.manage` (owner, admin) ; gestes `workspaces.manage` (owner seul).
// Aucune URI ne porte « temoin », « tout-arreter », « reprendre » ni « armer ». R11 y ajoutera `annuler-validation` (série R09 puis R11).
Route::middleware('permission:users.manage')->group(function () {
    Route::get('/envoi/campagnes', [EnvoiCampagnesController::class, 'index']);
    Route::get('/envoi/campagnes/calendrier', [EnvoiCampagnesController::class, 'calendrier']);
    Route::get('/envoi/campagnes/{id}', [EnvoiCampagnesController::class, 'show'])->whereUuid('id');
    Route::get('/envoi/campagnes/{id}/destinataires', [EnvoiCampagnesController::class, 'destinataires'])->whereUuid('id');
    // ENV-L5B (écran) : messages retenus par le contrôle des liens et autorisations passées, lecture seule.
    Route::get('/envoi/campagnes/{id}/liens', [EnvoiForcageLiensController::class, 'lire'])->whereUuid('id');
    // Tableau de campagne : passages de la famille, nouvelles entreprises (à la demande), journal.
    foreach (['passages', 'nouveaux', 'journal'] as $lecture) {
        Route::get("/envoi/campagnes/{id}/{$lecture}", [EnvoiTableauCampagneController::class, $lecture])->whereUuid('id')->middleware('throttle:scraper-list');
    }
    // Export des destinataires : les droits des autres exports qui portent des adresses.
    Route::get('/envoi/campagnes/{id}/destinataires/export', [EnvoiTableauCampagneController::class, 'exporter'])->whereUuid('id')
        ->middleware(['throttle:origines-export', 'permission:data.export', 'permission:contacts.view_pii', 'delai-sql:300']);
});
Route::middleware('permission:workspaces.manage')->group(function () {
    foreach (['arreter', 'pause', 'terminer', 'dupliquer', 'date'] as $geste) {
        Route::post("/envoi/campagnes/{id}/{$geste}", [EnvoiCampagnesController::class, $geste])->whereUuid('id');
    }
    // ENV-L4B : faire partir ou repartir exige un code de double authentification ; arrêter et mettre en pause, jamais.
    foreach (['lancer', 'reprise'] as $geste) {
        Route::post("/envoi/campagnes/{id}/{$geste}", [EnvoiCampagnesController::class, $geste])->whereUuid('id')->middleware('confirmation-forte:envoi.lancer');
    }
});
// ENV-L5B : forçage des liens. Opérateur plateforme + double authentification, vérifiés dans le contrôleur (avant de consommer un code).
Route::post('/envoi/campagnes/{id}/forcer-liens', [EnvoiForcageLiensController::class, 'forcer'])->whereUuid('id')->middleware('permission:workspaces.manage');
// Routes Envoi : domaine « campagnes ». R11 : annulation de la validation (5 minutes), écriture réservée au propriétaire.
Route::post('/envoi/campagnes/{id}/annuler-validation', [CreationController::class, 'annuler'])->whereUuid('id')->middleware('permission:workspaces.manage');
