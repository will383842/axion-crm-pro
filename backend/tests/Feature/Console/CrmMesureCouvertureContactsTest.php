<?php

/**
 * `crm:mesure:couverture-contacts` — mesure en LECTURE SEULE.
 * Fixtures FICTIVES (dépôt public). Nombres attendus exacts, aucune écriture.
 */

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** @return array<string, list<string>> lignes du tableau, par première cellule (ou « a|b » pour 2 cellules) */
function mcLignes(string $sortie, string $premiereColonne): array
{
    $lignes = [];
    $dansTableau = false;
    foreach (explode("\n", $sortie) as $l) {
        if (! str_contains($l, '|')) {
            continue;
        }
        $cellules = array_map('trim', explode('|', trim($l, " |\r")));
        if ($cellules[0] === $premiereColonne) {
            $dansTableau = true;

            continue;
        }
        if ($dansTableau && (str_starts_with($cellules[0], '+') || $cellules[0] === '')) {
            continue;
        }
        if ($dansTableau && in_array($cellules[0], ['type'], true)) {
            $dansTableau = false;
        }
        if ($dansTableau) {
            $lignes[implode('|', array_slice($cellules, 0, $premiereColonne === 'secteur' ? 2 : 1))] = $cellules;
        }
    }

    return $lignes;
}

function mcSociete(string $espace, array $c = []): int
{
    return (int) DB::table('companies')->insertGetId($c + [
        'workspace_id' => $espace,
        'siren' => '9' . str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT),
        'denomination' => 'ZZ MESURE ' . Str::random(6),
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

beforeEach(function () {
    $this->espace = (string) Str::uuid();
    DB::table('workspaces')->insert([
        'id' => $this->espace, 'slug' => 'zz-mesure-couverture', 'name' => 'ZZ mesure',
        'settings' => '{}', 'cost_cap_eur' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    config(['crm.ingest.business_workspace' => 'zz-mesure-couverture']);
});

it('mesure la couverture des entreprises et des médias, sans rien écrire', function () {
    $verif = json_encode(['site_entreprise' => ['statut' => 'verifie']]);
    $faux = json_encode(['site_entreprise' => ['statut' => 'a-confirmer']]);

    // sante / tpe : 3 vivantes.
    $a = mcSociete($this->espace, ['sector_main' => 'sante', 'size_category' => 'tpe', 'website' => 'https://a.example.test', 'metadata' => $verif, 'phone' => '0100000000']);
    $b = mcSociete($this->espace, ['sector_main' => 'sante', 'size_category' => 'tpe', 'website' => 'https://b.example.test', 'metadata' => $faux, 'email_generic' => 'contact@b.example.test']);
    $c = mcSociete($this->espace, ['sector_main' => 'sante', 'size_category' => 'tpe', 'website' => 'https://c.example.test', 'metadata' => json_encode(['site_entreprise' => ['statut' => 'trouve-verifie']])]);
    DB::table('contacts')->insert(['workspace_id' => $this->espace, 'company_id' => $c, 'last_name' => 'ZZ', 'email' => 'p@c.example.test', 'created_at' => now(), 'updated_at' => now()]);
    // supprimée : exclue.
    mcSociete($this->espace, ['sector_main' => 'sante', 'size_category' => 'tpe', 'deleted_at' => now()]);
    // artisan.
    mcSociete($this->espace, ['sector_main' => 'btp', 'size_category' => 'artisan', 'is_artisan' => true, 'website' => 'https://d.example.test', 'metadata' => $verif]);

    // médias
    $cm = mcSociete($this->espace, ['metadata' => json_encode(['site_media' => ['statut' => 'verifie']])]);
    foreach ([
        ['workspace_id' => $this->espace, 'company_id' => $cm, 'name' => 'ZZ Radio A', 'media_type' => 'radio', 'website' => 'https://r.example.test', 'phone' => '0100000001', 'created_at' => now(), 'updated_at' => now()],
        ['workspace_id' => $this->espace, 'name' => 'ZZ Radio B', 'media_type' => 'radio', 'email' => 'r@r.example.test', 'created_at' => now(), 'updated_at' => now()],
        ['workspace_id' => $this->espace, 'name' => 'ZZ Radio C', 'media_type' => 'radio', 'deleted_at' => now(), 'created_at' => now(), 'updated_at' => now()],
    ] as $ligne) {
        DB::table('media')->insert($ligne);
    }

    $avant = [DB::table('companies')->count(), DB::table('media')->count(), DB::table('contacts')->count()];

    expect(Artisan::call('crm:mesure:couverture-contacts'))->toBe(0);
    $sortie = Artisan::output();

    $t1 = mcLignes($sortie, 'secteur');
    // secteur|taille|total|site|site_verifie|email_generique|personne_email|telephone|verifie_sans_email
    expect($t1['sante|tpe'])->toBe(['sante', 'tpe', '3', '3', '2', '1', '1', '1', '1']);
    expect($t1['btp|artisan'])->toBe(['btp', 'artisan', '1', '1', '1', '0', '0', '0', '1']);
    expect($t1['artisans|tous'])->toBe(['artisans', 'tous', '1', '1', '1', '0', '0', '0', '1']);

    $t2 = mcLignes($sortie, 'type');
    // type|total|site|site_verifie|email|telephone|verifie_sans_email
    expect($t2['radio'])->toBe(['radio', '2', '1', '1', '1', '1', '1']);

    expect([DB::table('companies')->count(), DB::table('media')->count(), DB::table('contacts')->count()])->toBe($avant);
});

it('--metier : ventile un métier par son NAF, naf_rev2 ou naf avec ou sans point, sans rien écrire', function () {
    $verif = json_encode(['site_entreprise' => ['statut' => 'verifie']]);
    mcSociete($this->espace, ['naf' => '69.20Z', 'website' => 'https://a.example.test', 'metadata' => $verif, 'email_generic' => 'contact@a.example.test', 'phone' => '0100000000']);
    $b = mcSociete($this->espace, ['naf' => '6920Z', 'website' => 'https://b.example.test']);
    DB::table('contacts')->insert(['workspace_id' => $this->espace, 'company_id' => $b, 'last_name' => 'ZZ', 'email' => 'p@b.example.test', 'created_at' => now(), 'updated_at' => now()]);
    mcSociete($this->espace, ['naf' => '69.20Z']);
    // code de 1993 converti : compté par naf_rev2.
    mcSociete($this->espace, ['naf' => '74.1C', 'naf_rev2' => '69.20Z', 'phone' => '0100000000']);
    // exclues : supprimée, autre métier.
    mcSociete($this->espace, ['naf' => '69.20Z', 'deleted_at' => now()]);
    mcSociete($this->espace, ['naf' => '62.01Z', 'email_generic' => 'contact@c.example.test']);
    $avant = DB::table('companies')->count();

    expect(Artisan::call('crm:mesure:couverture-contacts', ['--metier' => 'experts-comptables']))->toBe(0);
    // metier|total|site|site_verifie|email_generique|email_nominatif|email_au_moins_un|telephone
    expect(mcLignes(Artisan::output(), 'metier')['experts-comptables'])
        ->toBe(['experts-comptables', '4', '2', '1', '1', '1', '2', '2'])
        ->and(DB::table('companies')->count())->toBe($avant);
});

it('--metier inconnu : erreur, aucun tableau', function () {
    expect(Artisan::call('crm:mesure:couverture-contacts', ['--metier' => 'zz-inconnu']))->toBe(1)
        ->and(Artisan::output())->toContain('Métier inconnu')->not->toContain('total');
});

it('compte les personnes à l adresse construite, sans la corbeille ni les motifs vides, ni dépassés ; une adresse dite déclarée compte', function () {
    $f = mcSociete($this->espace, []);
    foreach ([['email' => 'zz@a.example.test', 'email_pattern' => 'zz@a.example.test'], ['email' => 'zz@b.example.test', 'email_pattern' => ' ZZ@b.example.test'], ['email' => 'zz@e.example.test', 'email_pattern' => 'zz@avant.example.test'],
        ['email' => 'zz@d.example.test', 'email_pattern' => 'zz@d.example.test', 'field_origins' => '{"email":"declared"}'], ['email_pattern' => '  '], [], ['email' => 'zz@c.example.test', 'email_pattern' => 'zz@c.example.test', 'deleted_at' => now()]] as $i => $plus) {
        DB::table('contacts')->insert($plus + ['workspace_id' => $this->espace, 'company_id' => $f, 'last_name' => 'ZZ' . $i, 'created_at' => now(), 'updated_at' => now()]);
    }
    expect(Artisan::call('crm:mesure:couverture-contacts'))->toBe(0)
        ->and(Artisan::output())->toContain('Personnes dont l’adresse e-mail est construite à partir de leur nom : 3')->not->toContain('@');
});
