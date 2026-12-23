<?php

use App\Http\Controllers\Api\CollecteGithubController;
use Illuminate\Support\Facades\Route;

// V4-18 — collectes lancées sur GitHub Actions. Propriétaire seul (contrôlé par le contrôleur, EN PLUS de la permission).
Route::get('/collecte/github', [CollecteGithubController::class, 'index'])->middleware(['throttle:scraper-list', 'permission:scraping.run']);
Route::post('/collecte/github/{cle}/lancer', [CollecteGithubController::class, 'lancer'])->middleware(['throttle:scraper-launch', 'permission:scraping.run']);
