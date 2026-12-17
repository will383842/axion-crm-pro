<?php

/**
 * V2-26 — opposition « portée réseau » (lettre du réseau d'apporteurs, ADR V2-18).
 * Lecture (`StatutOpposition`), envoi au site (`ConsentOutboundRecorder`) et réception du STOP de la lettre réseau.
 * Adresses en `*.example.test` uniquement (dépôt PUBLIC). Aucun envoi réel.
 */

use App\Crm\Opposition\StatutOpposition;
use App\Crm\Outbound\ConsentOutboundRecorder;
use App\Crm\Outbound\OutboundRejection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function reseauHash(string $adresse): string
{
    return hash('sha256', mb_strtolower(trim($adresse)));
}

function reseauOptOut(string $adresse, string $scope): void
{
    DB::table('opt_out')->insert(['email' => null, 'email_hash' => reseauHash($adresse), 'scope' => $scope, 'source' => 'test', 'created_at' => now()]);
}

test('lecture : une opposition de portée reseau rend la ligne opposée (motif stop)', function () {
    $ws = (string) Str::uuid();
    reseauOptOut('apporteur.a@example.test', 'reseau');

    $sortie = (new StatutOpposition)->pourLignes($ws, [
        'a' => ['email' => 'apporteur.a@example.test', 'siren' => null],
        'b' => ['email' => 'autre.b@example.test', 'siren' => null],
    ]);

    expect($sortie['a'])->toBe(['opposee' => true, 'motifs' => ['stop']])
        ->and($sortie['b'])->toBe(['opposee' => false, 'motifs' => []]);
});

test('envoi : le recorder accepte la portée reseau et met un événement en file', function () {
    $id = (new ConsentOutboundRecorder)->recordForEmail('consent_optout', 'apporteur.c@example.test', 'reseau');

    $ligne = DB::table('crm_outbound_events')->where('event_id', $id)->first();
    expect($ligne->scope)->toBe('reseau')
        ->and($ligne->status)->toBe('pending')
        ->and($ligne->email_hash)->toBe(reseauHash('apporteur.c@example.test'));
});

test('envoi : une portée inconnue reste refusée', function () {
    (new ConsentOutboundRecorder)->recordForEmail('consent_optout', 'x@example.test', 'inconnue');
})->throws(OutboundRejection::class);
