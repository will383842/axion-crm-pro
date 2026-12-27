<?php

use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Campagnes\LotDestinataires;
use App\Envoi\Campagnes\SelectionDestinataires;
use App\Envoi\Gardes\EnvoiAutorise;
use App\Support\ListeSuppression;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AuteurRegistre;
use Tests\Support\DoublonsFixtures as F;
use Tests\Support\EntreprisesOrdinaires as O;
use Tests\TestCase;

/*
 * Lot E2b : une fiche qui doit d'abord être informée (art. 14 du RGPD) est écartée dès la sélection, par le même calcul que la
 * porte d'envoi. Données fictives en `example.test`, aucun envoi.
 */
uses(TestCase::class, RefreshDatabase::class)->group('envoi');

const IAD_MOTIF = 'information_a_donner';

beforeEach(function () {
    Carbon::setTestNow(new DateTimeImmutable('2026-11-16 10:00:00', new DateTimeZone('Europe/Paris')));
    $this->ws = AuteurRegistre::espace('zz-iad');
});

afterEach(fn () => Carbon::setTestNow());

function iadJour(int $avant): string
{
    return now()->subDays($avant)->format('c');
}

/** @return array{int, int} entreprise, contact */
function iadFiche(object $t, string $email, int $collecteeIlYA, ?int $informeeIlYA = null): array
{
    $e = F::fiche($t->ws, 'ZZ Entreprise', O::fiche($t->ws, ['relation_type' => 'prospect', 'lifecycle_stage' => 'nouveau', 'country_code' => 'FR']));
    $c = (int) DB::table('contacts')->insertGetId(['workspace_id' => $t->ws, 'company_id' => $e, 'last_name' => 'Fictif-' . Str::random(6), 'email' => $email,
        'created_at' => iadJour($collecteeIlYA), 'first_info_at' => $informeeIlYA === null ? null : iadJour($informeeIlYA)]);

    return [$e, $c];
}

/** Sélection d'une liste d'entreprises ; la somme des motifs est vérifiée à chaque fois. */
function iadLot(object $t, int ...$entreprises): LotDestinataires
{
    $liste = (int) DB::table('listes_manuelles')->insertGetId(['workspace_id' => $t->ws, 'nom' => 'Liste ' . Str::random(6)]);
    foreach ($entreprises as $e) {
        DB::table('listes_manuelles_membres')->insert(['company_id' => $e, 'contact_id' => null, 'workspace_id' => $t->ws, 'liste_id' => $liste, 'origine' => 'coche']);
    }
    $campagne = app(DepotCampagnes::class)->creer($t->ws, 'Campagne fictive', ['type' => 'liste', 'reference' => (string) $liste, 'libelle' => 'Cible fictive'], [], 1, [], 'test');
    $lot = (new SelectionDestinataires)->lot($t->ws, $campagne, 'entreprises');
    $somme = array_sum(array_map(fn (string $m): int => $lot->compteurs[$m], SelectionDestinataires::MOTIFS));
    expect($lot->compteurs['membres'])->toBe($lot->compteurs['retenus'] + $somme);

    return $lot;
}

/** @return list<int> */
function iadRetenus(LotDestinataires $lot): array
{
    return array_map(fn ($d): int => $d->contactId, $lot->destinataires);
}

test('fiche_de_29_jours_retenue', function () {
    [$e, $c] = iadFiche($this, 'p@prospect.example.test', 29);

    $lot = iadLot($this, $e);
    expect(iadRetenus($lot))->toBe([$c])->and($lot->compteurs[IAD_MOTIF])->toBe(0);
});

test('fiche_de_30_jours_ecartee', function () {
    [$e] = iadFiche($this, 'p@prospect.example.test', 30);

    $lot = iadLot($this, $e);
    expect(iadRetenus($lot))->toBe([])->and($lot->compteurs[IAD_MOTIF])->toBe(1);
});

// `contacts.created_at` est NOT NULL : une date inconnue ne s'écrit pas en base, on juge le calcul partagé.
test('date_inconnue_ecartee', function () {
    expect(EnvoiAutorise::attenteArt14(null, null, false, DateTimeImmutable::createFromInterface(now())))->toBe(EnvoiAutorise::ART14_DATE_INCONNUE);
});

// « Jours pleins », comme à la porte : le jour de l'information ne compte pas.
test('informee_depuis_14_jours_ecartee_15_jours_retenue', function () {
    [$e1] = iadFiche($this, 'p@prospect.example.test', 90, 15); // 14 jours pleins
    [$e2, $c2] = iadFiche($this, 'q@prospect.example.test', 90, 16); // 15 jours pleins

    $lot = iadLot($this, $e1, $e2);
    expect(iadRetenus($lot))->toBe([$c2])->and($lot->compteurs[IAD_MOTIF])->toBe(1);
});

test('contact transmis par un tiers et jamais informé : écarté, même récent', function () {
    [$e, $c] = iadFiche($this, 'p@prospect.example.test', 2);
    DB::table('contacts_provenances_tiers')->insert(['workspace_id' => $this->ws, 'contact_id' => $c, 'origine' => 'apporteur', 'reference_externe' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);

    $lot = iadLot($this, $e);
    expect(iadRetenus($lot))->toBe([])->and($lot->compteurs[IAD_MOTIF])->toBe(1);
});

test('dans une entreprise, un autre contact sans attente est retenu', function () {
    [$e] = iadFiche($this, 'vieux@prospect.example.test', 60);
    $c = (int) DB::table('contacts')->insertGetId(['workspace_id' => $this->ws, 'company_id' => $e, 'last_name' => 'Fictif-b', 'email' => 'neuf@prospect.example.test', 'created_at' => iadJour(2)]);

    $lot = iadLot($this, $e);
    expect(iadRetenus($lot))->toBe([$c])->and($lot->compteurs[IAD_MOTIF])->toBe(0);
});

test('opposee_comptee_en_opposition', function () {
    [$e] = iadFiche($this, 'p@prospect.example.test', 60);
    DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte('p@prospect.example.test'), 'source' => 'test', 'created_at' => now()]);

    $lot = iadLot($this, $e);
    expect($lot->compteurs['opposition'])->toBe(1)->and($lot->compteurs[IAD_MOTIF])->toBe(0);
});
