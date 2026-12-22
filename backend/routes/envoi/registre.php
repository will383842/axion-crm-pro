<?php

use App\Http\Controllers\Api\EnvoiRegistreController;
use Illuminate\Support\Facades\Route;

// M2 PR-6 : contrat openapi/envoi/registre.yaml. Lectures seules ; le droit fin (contacts.view_pii, auteur d'une boîte externe) est jugé dans LectureRegistre.
Route::get('/envoi/registre/export', [EnvoiRegistreController::class, 'exporter'])->middleware('permission:data.export');
Route::get('/envoi/registre/contenus/{id}', [EnvoiRegistreController::class, 'lire'])->whereUuid('id')->middleware('permission:companies.view');
