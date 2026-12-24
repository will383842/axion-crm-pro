<?php

/**
 * Le numéro que le média (ou sa fiche) porte DÉJÀ est opposé : le média entier est refusé. Ce contrôle n'était gardé par aucun cas
 * (relecture de #1144). Liste illisible : fermé, avec la même exception que les autres lectures d'oppositions, sans valeur dans son message.
 */

use App\Crm\Medias\OppositionsMedia;
use App\Crm\Opposition\StatutOpposition;
use App\Exceptions\OppositionsIllisibles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config(['crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('cle-fictive-', 4)]);
    $this->media = (object) ['siren' => null, 'email' => null, 'phone' => '01 99 00 00 01'];
    $this->fiche = (object) ['id' => 1, 'siren' => null, 'email_generic' => null, 'phone' => '01 99 00 00 02', 'legal_form' => '5710', 'metadata' => null];
    $this->oppositions = new OppositionsMedia(new StatutOpposition, (string) Str::uuid());
    $this->nouveau = ['phone' => ['0199000009', 'https://zz.example/']]; // libre, trouvé sur le site
});

test('numéro déjà porté, opposé : le média est refusé, et rien de neuf n est gardé', function (string $oppose, bool $refuse) {
    DB::table('opt_out')->insert(['phone' => $oppose, 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);

    expect($this->oppositions->refuse($this->media, $this->fiche))->toBe($refuse)
        ->and($this->oppositions->permises($this->media, $this->fiche, [], ['0199000009']))->toBe($refuse ? [[], [], true] : [[], ['0199000009'], false])
        ->and($this->oppositions->retirer($this->media, $this->fiche, $this->nouveau))->toBe($refuse ? [[], ['rejet_opposition']] : [$this->nouveau, []]);
})->with(['celui du média' => ['+33199000001', true], 'celui de sa fiche' => ['+33199000002', true], 'un autre' => ['+33199000003', false]]);

test('liste des numéros illisible : fermé, et le message ne porte aucune valeur', function (string $panne) {
    $panne === 'base'
        ? DB::connection()->beforeExecuting(fn (string $sql) => str_contains($sql, 'phone_hash') ? throw new PDOException('panne pour 0199000001') : null)
        : config(['crm.provenance_tiers.cle_empreinte_telephone' => null]);

    foreach (['refuse' => [], 'permises' => [[], ['0199000009']], 'retirer' => [$this->nouveau]] as $lecture => $reste) {
        try {
            $this->oppositions->{$lecture}($this->media, $this->fiche, ...$reste);
            $this->fail("{$lecture} : lecture impossible, et pourtant une réponse");
        } catch (Throwable $e) {
            expect($e)->toBeInstanceOf(OppositionsIllisibles::class, $lecture)->and($e->getMessage())->not->toContain('0199000001');
        }
    }
})->with(['base', 'clé absente']);
