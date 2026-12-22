<?php

use App\Http\Controllers\Api\EnvoiRegistreController;
use Illuminate\Support\Facades\Route;

// M2 PR-6 : contrat openapi/envoi/registre.yaml. Lectures en POST : l'adresse de la personne et le motif voyagent dans le corps JSON, jamais dans l'URL
// (journaux d'accès, historique du navigateur). Rien n'est écrit dans le registre ; le droit fin (contacts.view_pii, auteur d'une boîte externe) est jugé dans LectureRegistre.
Route::post('/envoi/registre/export', [EnvoiRegistreController::class, 'exporter'])->middleware('permission:data.export');
Route::post('/envoi/registre/contenus/{id}/lecture', [EnvoiRegistreController::class, 'lire'])->whereUuid('id')->middleware('permission:companies.view');
