<?php

/**
 * R2, R3, R11 de `docs/recettes/RECETTE-V3-V4.md` : une valeur opposée ne sort d'AUCUN fichier. Fixtures FICTIVES (dépôt public).
 */

use App\Crm\Campagnes\ReglageDestinataires;
use App\Crm\Campagnes\ResolveurDestinataires;
use App\Crm\Campagnes\Segments;
use App\Crm\Collecte\NumeroOppose;
use App\Crm\Collecte\OppositionParCanal;
use App\Crm\Emails\VerificationEmail;
use App\Crm\FichesProtegees;
use App\Crm\Joignabilite\Joignabilite;
use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Crm\Opposition\EcartTelephone;
use App\Crm\Opposition\OppositionsExport;
use App\Crm\Opposition\OppositionsTelephone;
use App\Envoi\Conformite\RegistreOppositionLinkedin;
use App\Models\User;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\DoublonsFixtures as F;
use Tests\Support\OriginesJeu;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const ETO_CLE = 'crm.provenance_tiers.cle_empreinte_telephone';

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = F::espace('zz-exports');
    config(['crm.ingest.business_workspace' => F::slug($this->ws)]);
    etoCompte($this->ws);
});

function etoCompte(string $ws): void
{
    $u = User::create(['id' => (string) Str::uuid(), 'email' => 'eto-' . Str::random(8) . '@example.test', 'name' => 'ZZ', 'password_hash' => 'x',
        'current_workspace_id' => $ws, 'first_login_completed_at' => now()]);
    DB::table('user_workspaces')->insert(['user_id' => $u->id, 'workspace_id' => $ws, 'role_slug' => 'owner']);
    setPermissionsTeamId($ws);
    $u->assignRole('owner');
    Sanctum::actingAs($u);
}

function etoOptOut(string $email): void
{
    DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte($email), 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);
}

function etoNePasDemarcher(string $ws, string $siren): void
{
    WorkspaceContext::run($ws, fn () => NePasDemarcher::exclureSansFin($ws, $siren));
}

function etoValide(string $email): array
{
    return ['statut' => VerificationEmail::VALIDE, 'verifie_par' => VerificationEmail::SOURCE, 'empreinte' => VerificationEmail::empreinte($email), 'type' => 'generique'];
}

/** @return array<string, array<string, string>> première colonne => ligne du CSV */
function etoLignes(object $t, string $route, string $cle): array
{
    $brut = $t->get('/api/v1/' . $route)->assertOk()->streamedContent();
    $lignes = array_map(static fn (string $l): array => str_getcsv($l), explode("\n", trim(ltrim($brut, "\xEF\xBB\xBF"))));
    $entete = array_shift($lignes);
    $sortie = [];
    foreach ($lignes as $l) {
        $l = array_combine($entete, $l);
        $sortie[$l[$cle]] = $l;
    }

    return $sortie;
}

test('entreprises : SIREN opposé et « ne pas démarcher » retirés ; adresse générale, domaine et numéros opposés vidés ; le reste sort', function () {
    foreach (['ZZ SIREN' => '941000001', 'ZZ EXCLUE' => '941000002', 'ZZ GENERALE' => '941000003', 'ZZ DOMAINE' => '941000004', 'ZZ NUMERO' => '941000005', 'ZZ LIBRE' => '941000006'] as $nom => $siren) {
        $d = Str::slug($nom) . '.example.test';
        $ids[$nom] = F::fiche($this->ws, $nom, ['siren' => $siren, 'email_generic' => "contact@{$d}", 'phone' => '+3319900' . substr($siren, -4), 'best_email_confidence' => 'A']);
        F::contact($this->ws, $ids[$nom], 'Ada', "NOM{$siren}", ['email' => "ada@{$d}", 'phone' => '+3363998' . substr($siren, -4)]);
    }
    F::contact($this->ws, $ids['ZZ NUMERO'], 'Bob', 'COLLEGUE', ['phone' => '+33639981111']);
    // Un refus porté par la seule fiche d'une personne NOMMÉE, au numéro du standard de « ZZ GENERALE ».
    F::contact($this->ws, $ids['ZZ LIBRE'], 'Zoe', 'REFUSE', ['phone' => '01 99 00 00 03', 'metadata' => json_encode(['telephone_ecarte_le' => '2026-12-01'])]);
    F::opposerOrganisation($this->ws, '941000001');
    etoNePasDemarcher($this->ws, '941000002');
    etoOptOut('contact@zz-generale.example.test');
    F::opposerDomaine($this->ws, 'zz-domaine.example.test');
    F::opposerNumero($this->ws, '+33199000005');
    F::opposerNumero($this->ws, '+33639980005');

    // Le même fichier sous le rôle applicatif : le cloisonnement ne cache aucune opposition.
    $proprietaire = $this->get('/api/v1/companies/export')->assertOk()->streamedContent();
    DB::statement('SET LOCAL ROLE axion_app');
    expect($this->get('/api/v1/companies/export')->assertOk()->streamedContent())->toBe($proprietaire);
    DB::statement('RESET ROLE');

    $l = etoLignes($this, 'companies/export', 'Dénomination');
    expect(array_keys($l))->toBe(['ZZ GENERALE', 'ZZ DOMAINE', 'ZZ NUMERO', 'ZZ LIBRE'])
        ->and($l['ZZ GENERALE']['Email'])->toBe('')->and($l['ZZ GENERALE']['Téléphone'])->toBe('')
        ->and($l['ZZ GENERALE']['Contacts / dirigeants'])->toContain('ada@zz-generale.example.test')
        ->and($l['ZZ DOMAINE']['Email'])->toBe('')->and($l['ZZ DOMAINE']['Confiance email'])->toBe('')
        ->and($l['ZZ DOMAINE']['Contacts / dirigeants'])->toBe('')
        ->and($l['ZZ NUMERO']['Téléphone'])->toBe('')
        ->and($l['ZZ NUMERO']['Contacts / dirigeants'])->toContain('ada@zz-numero.example.test')->toContain('+33639981111')->not->toContain('+33639980005')
        ->and($l['ZZ LIBRE']['Email'])->toBe('contact@zz-libre.example.test')->and($l['ZZ LIBRE']['Téléphone'])->toBe("'+33199000006")
        ->and($l['ZZ LIBRE']['Contacts / dirigeants'])->toContain('+33639980006')->toContain('Zoe REFUSE')->not->toContain('01 99 00 00 03');
    $r = $this->get('/api/v1/companies/export');
    expect($r->headers->get('X-Lignes-Exclues'))->toBe('2')->and($r->headers->get('X-Valeurs-Fermees'))->toBe('7');
});

test('entreprises : l’opposition est lue dans chaque lot, et dans le seul espace courant', function () {
    DB::table('companies')->insert(array_map(fn (int $i): array => ['workspace_id' => $this->ws, 'siren' => (string) (942000000 + $i), 'denomination' => "ZZ {$i}",
        'phone' => '+331' . (99010000 + $i), 'created_at' => now(), 'updated_at' => now()], range(1, 1002)));
    foreach ([3, 1002] as $i) {
        F::opposerOrganisation($this->ws, (string) (942000000 + $i));
        F::opposerNumero($this->ws, '+331' . (99010000 + $i - 1));
    }
    $autre = F::espace('zz-autre');
    F::opposerOrganisation($autre, '942000010');
    F::opposerNumero($autre, '+33199010011');

    $l = etoLignes($this, 'companies/export', 'Dénomination');
    expect($l)->toHaveCount(1000)->not->toHaveKeys(['ZZ 3'])->not->toHaveKeys(['ZZ 1002'])
        ->and($l['ZZ 2']['Téléphone'])->toBe('')->and($l['ZZ 1001']['Téléphone'])->toBe('')
        ->and($l['ZZ 10']['Téléphone'])->toBe("'+33199010010")->and($l['ZZ 11']['Téléphone'])->toBe("'+33199010011");
});

test('personne opposée par son profil LinkedIn : elle ne sort plus, comme à l’écran ; un lien illisible ne prouve rien', function () {
    OriginesJeu::allumer();
    $org = F::fiche($this->ws, 'ZZ LIEN', ['siren' => '941000081']);
    foreach (['Oppose' => 'https://www.linkedin.com/in/zz.oppose/', 'Libre' => 'https://www.linkedin.com/in/zz.libre/', 'Illisible' => 'https://www.linkedin.com/company/zz/'] as $nom => $lien) {
        $ids[] = F::contact($this->ws, $org, 'Zed', $nom, ['email' => Str::lower($nom) . '@zz-lien.example.test', 'linkedin_url' => $lien]);
    }
    WorkspaceContext::run($this->ws, fn () => (new RegistreOppositionLinkedin)->inscrire($this->ws, 'https://www.linkedin.com/in/zz.oppose', 'fictive', 'test', 'manuel'));

    foreach ([$this->get('/api/v1/companies/export'), $this->post('/api/v1/crm/contacts/export', ['contact_ids' => $ids])] as $r) {
        expect($r->assertOk()->streamedContent())->toContain('libre@zz-lien')->toContain('illisible@zz-lien')->not->toContain('oppose@zz-lien');
    }
});

test('entreprises : le nombre de requêtes par lot reste bas quand rien n’est opposé ailleurs', function () {
    $semer = fn (int $de, int $a) => DB::table('companies')->insert(array_map(fn (int $i): array => ['workspace_id' => $this->ws, 'siren' => (string) (943000000 + $i),
        'denomination' => "ZZ {$i}", 'phone' => '+331' . (99020000 + $i), 'created_at' => now(), 'updated_at' => now()], range($de, $a)));
    $compter = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get('/api/v1/companies/export')->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $semer(1, 500);
    $un = $compter();
    $semer(501, 1500);
    expect($compter() - $un)->toBeLessThanOrEqual(2 * 6); // deux lots de plus : lecture des fiches, relations, registre et « ne pas démarcher »
});

test('lues une fois pour l’export ou à chaque lot, les oppositions par téléphone disent la même chose, quelle que soit leur source', function () {
    $n = fn (int $i): string => '+3363997' . str_pad((string) $i, 4, '0', STR_PAD_LEFT);
    $site = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $site, 'workspace_id' => $this->ws, 'domaine' => 'zz.example.test']);
    $prospect = function (string $nom, string $tel) use ($site): string {
        DB::table('commerciaux_collectes')->insert(['id' => $id = (string) Str::uuid(), 'workspace_id' => $this->ws, 'site_id' => $site, 'url' => "https://zz.example.test/{$nom}", 'moteur' => 'http', 'nom' => $nom, 'telephone' => $tel]);

        return $id;
    };
    $org = F::fiche($this->ws, 'ZZ');
    F::opposerNumero($this->ws, $n(1));                                                                                              // registre
    DB::table('opt_out')->insert(['phone' => '06 39 97 00 02', 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);      // en clair
    DB::table('opt_out')->insert(['phone' => '06 39 97 00 03 / 04', 'scope' => 'business', 'source' => 'test', 'created_at' => now()]); // mal écrit
    F::contact($this->ws, $org, 'Zoe', 'MARQUEE', ['phone' => $n(5), 'metadata' => json_encode(['telephone_ecarte_le' => '2026-12-01'])]); // marque
    OriginesJeu::personne($this->ws, 'zz@example.test', [], ['phone' => $n(6), 'last_name' => 'Opposee', 'opposition_at' => now()]);  // personne
    $m = DB::table('media')->insertGetId(['workspace_id' => $this->ws, 'name' => 'ZZ', 'media_type' => 'radio']);
    DB::table('journalists')->insert(['workspace_id' => $this->ws, 'media_id' => $m, 'last_name' => 'Efface', 'phone' => $n(7), 'opt_out' => true, 'deleted_at' => now()]);
    $porte = $prospect('porte', $n(8));                                                                                               // prospect
    $passe = $prospect('passe', $n(10));
    DB::table('commerciaux_collectes_historique')->insert(['workspace_id' => $this->ws, 'commercial_id' => $passe, 'champ' => 'telephone', 'valeur' => $n(9)]);
    foreach ([$porte, $passe] as $id) {
        (new OppositionParCanal)->enregistrer($this->ws, $id, 'appel', 'test');
    }
    $prospect('libre', $n(11));

    $numeros = array_map($n, range(1, 12));
    $lire = fn (?OppositionsTelephone $lues): array => [NumeroOppose::lesquels($this->ws, $numeros, lues: $lues), EcartTelephone::refusAuMemeNumero($this->ws, [0 => $numeros], lues: $lues)];
    [$parLot, $enUneFois] = WorkspaceContext::run($this->ws, fn (): array => [$lire(null), $lire(OppositionsTelephone::lire($this->ws))]);
    expect($enUneFois)->toEqualCanonicalizing($parLot);
    $fermes = WorkspaceContext::run($this->ws, fn (): array => (new OppositionsExport($this->ws))->numeros($numeros));
    expect(array_values(array_diff($numeros, array_map('strval', array_keys($fermes)))))->toBe([$n(11), $n(12)]);
});

test('oppositions illisibles : chaque export est refusé avec un message, jamais un fichier partiel', function () {
    $org = F::fiche($this->ws, 'ZZ A', ['phone' => '+33199000001', 'email_generic' => 'a@zz-a.example.test']);
    F::contact($this->ws, $org, 'Ada', 'A', ['email' => 'ada@zz-a.example.test']);
    $m = DB::table('media')->insertGetId(['workspace_id' => $this->ws, 'name' => 'ZZ M', 'media_type' => 'radio', 'phone' => '+33199000002']);
    DB::table('journalists')->insert(['workspace_id' => $this->ws, 'media_id' => $m, 'first_name' => 'Jo', 'last_name' => 'Martin', 'phone' => '+33199000003']);

    config([ETO_CLE => null]);
    foreach (['companies/export', 'media/export', 'journalists/export'] as $route) {
        $this->get('/api/v1/' . $route)->assertStatus(503)->assertJsonPath('error', 'oppositions_illisibles')
            ->assertJsonPath('message', 'Les oppositions n’ont pas pu être lues : l’export est refusé, aucun fichier n’est produit. Réessayez, ou prévenez l’administrateur.');
    }

    OriginesJeu::allumer();
    DB::statement('ALTER TABLE envoi_oppositions_registre RENAME TO zz_registre');
    $this->postJson('/api/v1/crm/contacts/export', ['company_ids' => [$org]])->assertStatus(503)->assertJsonPath('error', 'oppositions_illisibles');
});

test('médias et journalistes : organisation opposée retirée, numéro opposé vidé', function () {
    foreach (['ZZ OPPOSE' => ['941000021', 'Durand'], 'ZZ EXCLU' => ['941000022', 'Petit'], 'ZZ DEUX' => ['941000024', 'Leroy'], 'ZZ OUVERT' => ['941000023', 'Martin']] as $nom => [$siren, $personne]) {
        $n = substr($siren, -2);
        $m = DB::table('media')->insertGetId(['workspace_id' => $this->ws, 'company_id' => F::fiche($this->ws, $nom, ['siren' => $siren]), 'name' => $nom,
            'media_type' => 'radio', 'email' => "redac{$n}@zz.example.test", 'phone' => "+331990001{$n}"]);
        DB::table('journalists')->insert(['workspace_id' => $this->ws, 'media_id' => $m, 'first_name' => 'Jo', 'last_name' => $personne, 'email' => "jo{$n}@zz.example.test", 'phone' => "+336399801{$n}"]);
    }
    DB::table('media')->where('name', 'ZZ DEUX')->update(['siren' => '941000021']); // son propre SIREN n'est pas celui de sa fiche : un seul suffit
    F::opposerOrganisation($this->ws, '941000021');
    etoNePasDemarcher($this->ws, '941000022');
    F::opposerNumero($this->ws, '+33199000123');
    F::opposerNumero($this->ws, '+33639980123');
    DB::table('journalists')->insert(['workspace_id' => $this->ws, 'media_id' => $m, 'first_name' => 'Jo', 'last_name' => 'Morel', 'linkedin_slug' => 'jo.morel', 'email' => 'jo.morel@zz.example.test']);
    WorkspaceContext::run($this->ws, fn () => (new RegistreOppositionLinkedin)->inscrire($this->ws, 'https://www.linkedin.com/in/jo.morel', 'fictive', 'test', 'manuel'));

    $medias = etoLignes($this, 'media/export', 'Nom');
    expect(array_keys($medias))->toBe(['ZZ OUVERT'])->and($medias['ZZ OUVERT']['Téléphone'])->toBe('')->and($medias['ZZ OUVERT']['Email rédaction'])->toBe('redac23@zz.example.test');
    $journalistes = etoLignes($this, 'journalists/export', 'Nom');
    expect(array_keys($journalistes))->toBe(['Martin'])->and($journalistes['Martin']['Téléphone'])->toBe('')->and($journalistes['Martin']['Email'])->toBe('jo23@zz.example.test');
});

test('sélection de contacts, personnes et origines : registre et « ne pas démarcher » respectés', function () {
    OriginesJeu::allumer();
    $ws = OriginesJeu::espace('axion-ia')->id;
    config(['crm.ingest.business_workspace' => 'axion-ia']);
    OriginesJeu::ouvrir($ws);
    etoCompte($ws);
    $ids = [];
    foreach (['exclue' => '941000031', 'domaine' => '941000032', 'libre' => '941000033'] as $nom => $siren) {
        $org = F::fiche($ws, "ZZ {$nom}", ['siren' => $siren]);
        $ids[] = F::contact($ws, $org, 'Ada', $nom, ['email' => "ada@zz-{$nom}.example.test"]);
        $p = OriginesJeu::personne($ws, "ada@zz-{$nom}.example.test", [OriginesJeu::entree(['post_ref' => "post_ref_{$nom}"])], ['company_id' => $org]);
        DB::table('abonnements')->insert(['workspace_id' => $ws, 'personne_id' => $p, 'canal' => 'lettre', 'statut' => 'abonne', 'consent_at' => now(), 'dernier_evenement_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }
    etoNePasDemarcher($ws, '941000031');
    F::opposerDomaine($ws, 'zz-domaine.example.test');

    foreach ([
        $this->post('/api/v1/crm/contacts/export', ['contact_ids' => $ids]),
        $this->get('/api/v1/crm/personnes/export?inclure_non_prospectables=oui'),
        $this->get('/api/v1/crm/origines/export'),
    ] as $r) {
        expect($r->assertOk()->streamedContent())->toContain('ada@zz-libre.example.test')->not->toContain('ada@zz-exclue')->not->toContain('ada@zz-domaine');
        expect($r->headers->get('X-Lignes-Exclues'))->toBe('2');
    }
});

test('prospects apporteurs : un numéro fermé à l’appel ou au SMS ne sort plus, la colonne dit toujours pourquoi', function () {
    $site = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $site, 'workspace_id' => $this->ws, 'domaine' => 'zz.example.test']);
    foreach (['Fermé' => '+33639980041', 'Ouvert' => '+33639980042'] as $nom => $tel) {
        DB::table('commerciaux_collectes')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $this->ws, 'site_id' => $site, 'url' => 'https://zz.example.test/' . Str::slug($nom), 'moteur' => 'http', 'nom' => $nom, 'telephone' => $tel]);
    }
    F::opposerNumero($this->ws, '+33639980041');

    $l = etoLignes($this, 'prospects-apporteurs/export', 'Nom');
    expect($l['Fermé']['Téléphone'])->toBe('')->and($l['Fermé']['Oppositions'])->not->toBe('')->and($l['Ouvert']['Téléphone'])->toContain('33639980042');
});

test('liste manuelle et membres d’audience : le serveur dit ce qui est opposé, le fichier de l’écran le laisse', function () {
    $liste = DB::table('listes_manuelles')->insertGetId(['workspace_id' => $this->ws, 'nom' => 'ZZ', 'created_at' => now(), 'updated_at' => now()]);
    $audience = DB::table('email_audiences')->insertGetId(['workspace_id' => $this->ws, 'name' => 'ZZ', 'criteria' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    foreach (['ZZ EXCLUE' => '941000051', 'ZZ GENERALE' => '941000052', 'ZZ LIBRE' => '941000053'] as $nom => $siren) {
        $org = F::fiche($this->ws, $nom, ['siren' => $siren, 'email_generic' => Str::slug($nom) . '@zz.example.test']);
        DB::table('listes_manuelles_membres')->insert(['workspace_id' => $this->ws, 'liste_id' => $liste, 'company_id' => $org, 'origine' => 'coche']);
        DB::table('audience_members')->insert(['workspace_id' => $this->ws, 'audience_id' => $audience, 'company_id' => $org, 'added_at' => now()]);
    }
    etoNePasDemarcher($this->ws, '941000051');
    etoOptOut('zz-generale@zz.example.test');

    $membres = array_column($this->getJson("/api/v1/listes-manuelles/{$liste}/membres")->assertOk()->json('data'), 'export', 'denomination');
    expect($membres)->toEqual(['ZZ EXCLUE' => 'retiree', 'ZZ GENERALE' => 'adresse_fermee', 'ZZ LIBRE' => 'ouverte']);
    $noms = array_column($this->getJson("/api/v1/audiences/{$audience}/members")->assertOk()->json('data'), 'denomination');
    expect($noms)->toEqualCanonicalizing(['ZZ GENERALE', 'ZZ LIBRE']);
});

test('R3 : l’aperçu d’une audience et le fichier des destinataires écartent registre et « ne pas démarcher », et comptent pareil', function () {
    // Le segment et l'audience ne se recouvrent jamais (`FichesProtegees`) : le même jeu, d'abord dans l'une, puis dans l'autre.
    $tag = F::tag($this->ws, 'zz-cible');
    foreach (['siren' => '941000061', 'exclue' => '941000062', 'domaine' => '941000063', 'libre' => '941000064'] as $nom => $siren) {
        $e = "contact@zz-{$nom}.example.test";
        F::lier($this->ws, F::fiche($this->ws, "ZZ {$nom}", ['siren' => $siren, 'email_generic' => $e, 'signals' => json_encode(['email_generic_verification' => etoValide($e)])]), $tag);
    }
    F::opposerOrganisation($this->ws, '941000061');
    etoNePasDemarcher($this->ws, '941000062');
    F::opposerDomaine($this->ws, 'zz-domaine.example.test');
    $resoudre = fn (): array => app(ResolveurDestinataires::class)->resoudre($this->ws, ['all' => [['field' => 'tags', 'op' => 'contains_any', 'value' => ['zz-cible']]]], new ReglageDestinataires(ReglageDestinataires::GENERIQUE), null);

    $apercu = $resoudre();
    expect(array_column($apercu['lignes'], 'email'))->toBe(['contact@zz-libre.example.test'])->and($apercu['exclues']['opposition'])->toBe(3);

    DB::table('tags')->where('id', $tag)->update(['slug' => FichesProtegees::TAG_ORGANISATEURS]);
    $fichier = tempnam(sys_get_temp_dir(), 'eto');
    try {
        expect(Artisan::call('crm:campagne:destinataires', ['segment' => Segments::ORGANISATEURS_EVENEMENTS, 'sortie' => $fichier]))->toBe(0);
        $sortie = Artisan::output();
        expect(substr_count((string) file_get_contents($fichier), "\n"))->toBe(1)->and((string) file_get_contents($fichier))->toContain('contact@zz-libre.example.test')
            ->and(F::compteur($sortie, 'ecartees_opposition'))->toBe(3);

        // Illisible : ni aperçu ni fichier, et l'ancien fichier n'est pas écrasé.
        file_put_contents($fichier, 'avant');
        DB::statement('ALTER TABLE envoi_oppositions_registre RENAME TO zz_registre');
        expect(Artisan::call('crm:campagne:destinataires', ['segment' => Segments::ORGANISATEURS_EVENEMENTS, 'sortie' => $fichier]))->toBe(1)
            ->and(file_get_contents($fichier))->toBe('avant');
        DB::table('tags')->where('id', $tag)->update(['slug' => 'zz-cible']);
        expect($resoudre)->toThrow('Les oppositions n’ont pas pu être lues');
        $this->postJson('/api/v1/audiences/apercu-destinataires', ['criteria' => ['all' => [['field' => 'tags', 'op' => 'contains_any', 'value' => ['zz-cible']]]]])
            ->assertStatus(503)->assertJsonPath('error', 'oppositions_illisibles');
    } finally {
        unlink($fichier);
    }
});

test('R11 : une entreprise opposée ne s’affiche plus « part en campagne », sur la fiche tout de suite et au calcul suivant', function () {
    $id = [];
    foreach (['exclue' => '941000071', 'generale' => '941000072', 'libre' => '941000073'] as $nom => $siren) {
        $e = "contact@zz-{$nom}.example.test";
        $id[$nom] = F::fiche($this->ws, "ZZ {$nom}", ['siren' => $siren, 'email_generic' => $e, 'joignabilite' => Joignabilite::EMAIL_VALIDE, 'signals' => json_encode(['email_generic_verification' => etoValide($e)])]);
    }
    // Une personne non vérifiée reste joignable « à vérifier » quand la boîte générale, elle, est opposée.
    F::contact($this->ws, $id['generale'], 'Ada', 'A', ['email' => 'ada@zz-generale.example.test', 'joignabilite' => Joignabilite::EMAIL_NON_VERIFIE]);
    Queue::fake(); // le recalcul demandé par le geste n'est pas encore passé (`RefusVisiblesPartoutTest` le juge) : la fiche doit déjà dire vrai
    etoNePasDemarcher($this->ws, '941000071');
    etoOptOut('contact@zz-generale.example.test');
    $attendu = ['exclue' => Joignabilite::EMAIL_INTERDIT, 'generale' => Joignabilite::EMAIL_NON_VERIFIE, 'libre' => Joignabilite::EMAIL_VALIDE];

    foreach ($attendu as $nom => $etat) {
        expect($this->getJson("/api/v1/companies/{$id[$nom]}")->assertOk()->json('joignabilite'))->toBe($etat, $nom)
            ->and(DB::table('companies')->where('id', $id[$nom])->value('joignabilite'))->toBe(Joignabilite::EMAIL_VALIDE);
    }
    expect(Artisan::call('crm:joignabilite:calculer', ['--workspace' => F::slug($this->ws)]))->toBe(0);
    foreach ($attendu as $nom => $etat) {
        expect(DB::table('companies')->where('id', $id[$nom])->value('joignabilite'))->toBe($etat, $nom);
    }
});

/** Inscrit ce profil au registre LinkedIn de l'espace : la personne est opposée partout, pas seulement sur LinkedIn. */
function etoProfilOppose(string $ws, string $slug): string
{
    WorkspaceContext::run($ws, fn () => (new RegistreOppositionLinkedin)->inscrire($ws, $lien = "https://www.linkedin.com/in/{$slug}", 'fictive', 'test', 'manuel'));

    return "https://www.linkedin.com/in/{$slug}/";
}

test('profil LinkedIn opposé : la personne sort de la liste manuelle et des membres d’audience, un lien illisible ne prouve rien', function () {
    $liens = ['Oppose' => etoProfilOppose($this->ws, 'zz.oppose'), 'Libre' => 'https://www.linkedin.com/in/zz.libre/', 'Illisible' => 'https://www.linkedin.com/company/zz/'];
    $liste = DB::table('listes_manuelles')->insertGetId(['workspace_id' => $this->ws, 'nom' => 'ZZ', 'created_at' => now(), 'updated_at' => now()]);
    $audience = DB::table('email_audiences')->insertGetId(['workspace_id' => $this->ws, 'name' => 'ZZ', 'criteria' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $org = F::fiche($this->ws, 'ZZ');
    foreach ($liens as $nom => $lien) {
        $c = F::contact($this->ws, $org, 'Zed', $nom, ['email' => Str::lower($nom) . '@zz.example.test', 'linkedin_url' => $lien]);
        DB::table('listes_manuelles_membres')->insert(['workspace_id' => $this->ws, 'liste_id' => $liste, 'contact_id' => $c, 'origine' => 'coche']);
        DB::table('audience_members')->insert(['workspace_id' => $this->ws, 'audience_id' => $audience, 'company_id' => $org, 'contact_id' => $c, 'added_at' => now()]);
    }

    $membres = $this->getJson("/api/v1/listes-manuelles/{$liste}/membres")->assertOk();
    expect(array_column($membres->json('data'), 'export', 'last_name'))->toEqual(['Oppose' => 'retiree', 'Libre' => 'ouverte', 'Illisible' => 'ouverte'])
        ->and($membres->getContent())->not->toContain('linkedin.com');
    $audiences = $this->getJson("/api/v1/audiences/{$audience}/members")->assertOk();
    expect(array_column($audiences->json('data'), 'last_name'))->toEqualCanonicalizing(['Libre', 'Illisible'])->and($audiences->getContent())->not->toContain('linkedin.com');
});

test('profil LinkedIn opposé : la personne reliée à ce contact sort des fichiers Personnes et Origines', function () {
    OriginesJeu::allumer();
    $ws = OriginesJeu::espace('axion-ia')->id;
    config(['crm.ingest.business_workspace' => 'axion-ia']);
    OriginesJeu::ouvrir($ws);
    etoCompte($ws);
    foreach (['oppose' => etoProfilOppose($ws, 'zz.oppose'), 'libre' => 'https://www.linkedin.com/in/zz.libre/'] as $nom => $lien) {
        $c = F::contact($ws, $org = F::fiche($ws, "ZZ {$nom}"), 'Zed', $nom, ['linkedin_url' => $lien]);
        $p = OriginesJeu::personne($ws, "zed@zz-{$nom}.example.test", [OriginesJeu::entree(['post_ref' => "post_ref_{$nom}"])], ['company_id' => $org, 'contact_id' => $c]);
        DB::table('abonnements')->insert(['workspace_id' => $ws, 'personne_id' => $p, 'canal' => 'lettre', 'statut' => 'abonne', 'consent_at' => now(), 'dernier_evenement_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    foreach (['personnes', 'origines'] as $route) {
        expect($this->get("/api/v1/crm/{$route}/export")->assertOk()->streamedContent())->toContain('zed@zz-libre')->not->toContain('zed@zz-oppose');
    }
});

test('profil LinkedIn opposé : ni son adresse ni son numéro ne ressortent par la fiche ou par un collègue', function () {
    $org = F::fiche($this->ws, 'ZZ', ['email_generic' => 'Zoe@zz.example.test', 'phone' => '01 99 00 00 91', 'best_email_confidence' => 'A']);
    F::contact($this->ws, $org, 'Zoe', 'REFUSE', ['email' => 'zoe@zz.example.test', 'phone' => '+33199000091', 'linkedin_url' => etoProfilOppose($this->ws, 'zz.refuse')]);
    F::contact($this->ws, $org, 'Bob', 'COLLEGUE', ['email' => 'bob@zz.example.test', 'phone' => '+33 1 99 00 00 91']);

    $l = etoLignes($this, 'companies/export', 'Dénomination')['ZZ'];
    expect($l['Email'])->toBe('')->and($l['Téléphone'])->toBe('')->and($l['Contacts / dirigeants'])->toBe('Bob COLLEGUE bob@zz.example.test');
});

test('profil LinkedIn opposé : l’aperçu d’audience, la liste des destinataires et la fiche écartent la personne', function () {
    $tag = F::tag($this->ws, 'zz-cible');
    $org = F::fiche($this->ws, 'ZZ', ['joignabilite' => Joignabilite::EMAIL_VALIDE]);
    F::lier($this->ws, $org, $tag);
    foreach (['oppose' => etoProfilOppose($this->ws, 'zz.oppose'), 'libre' => 'https://www.linkedin.com/in/zz.libre/'] as $nom => $lien) {
        $id[$nom] = F::contact($this->ws, $org, 'Zed', $nom, ['email' => "{$nom}@zz.example.test", 'linkedin_url' => $lien, 'metadata' => json_encode(['email_verification' => etoValide("{$nom}@zz.example.test")])]);
    }
    $r = app(ResolveurDestinataires::class)->resoudre($this->ws, ['all' => [['field' => 'tags', 'op' => 'contains_any', 'value' => ['zz-cible']]]], new ReglageDestinataires, null);
    expect(array_column($r['lignes'], 'email'))->toBe(['libre@zz.example.test'])->and($r['exclues']['opposition'])->toBe(1);

    DB::table('tags')->where('id', $tag)->update(['slug' => FichesProtegees::TAG_ORGANISATEURS]);
    $fichier = tempnam(sys_get_temp_dir(), 'eto');
    try {
        expect(Artisan::call('crm:campagne:destinataires', ['segment' => Segments::ORGANISATEURS_EVENEMENTS, 'sortie' => $fichier]))->toBe(0)
            ->and(F::compteur(Artisan::output(), 'ecartees_opposition'))->toBe(1)
            ->and((string) file_get_contents($fichier))->toContain('libre@zz')->not->toContain('oppose@zz');
    } finally {
        unlink($fichier);
    }

    DB::table('contacts')->where('id', $id['libre'])->update(['email' => null]);
    expect($this->getJson("/api/v1/companies/{$org}")->assertOk()->json('joignabilite'))->toBe(Joignabilite::EMAIL_INTERDIT)
        ->and(Artisan::call('crm:joignabilite:calculer', ['--workspace' => F::slug($this->ws)]))->toBe(0)
        ->and(DB::table('companies')->where('id', $org)->value('joignabilite'))->toBe(Joignabilite::EMAIL_INTERDIT);
});

test('entreprises, médias, journalistes : aucune cellule ne s’ouvre comme une formule', function () {
    $org = F::fiche($this->ws, '=CMD()', ['phone' => '+33199000095', 'enseigne' => '@SUM(A1)', 'city_name' => '-2+3']);
    F::contact($this->ws, $org, '=LIEN()', 'Zed');
    $m = DB::table('media')->insertGetId(['workspace_id' => $this->ws, 'name' => '=CMD()', 'media_type' => 'radio', 'publisher' => '+1']);
    DB::table('journalists')->insert(['workspace_id' => $this->ws, 'media_id' => $m, 'first_name' => 'Jo', 'last_name' => 'Martin', 'role' => '=CMD()']);

    foreach (['companies/export' => 'Dénomination', 'media/export' => 'Nom', 'journalists/export' => 'Nom'] as $route => $cle) {
        $cellules = array_merge(...array_map('array_values', array_values(etoLignes($this, $route, $cle))));
        expect(array_values(preg_grep('/^[=+@\\-]/', $cellules)))->toBe([], $route)->and($cellules)->toContain("'=CMD()");
    }
});

test('entreprises : deux fichiers de la même base sont identiques, les personnes dans l’ordre de leur saisie', function () {
    $org = F::fiche($this->ws, 'ZZ');
    $ids = array_map(fn (string $n): int => F::contact($this->ws, $org, 'Zed', $n), ['Un', 'Deux', 'Trois']);
    DB::table('contacts')->where('id', $ids[0])->update(['role' => 'Gérant']); // la ligne change de place dans la table

    expect(etoLignes($this, 'companies/export', 'Dénomination')['ZZ']['Contacts / dirigeants'])->toBe('Zed Un (Gérant) | Zed Deux | Zed Trois');
});

/** Une fiche dont l'adresse générale est celle de Zoé, opposée par son profil ; Bob, son collègue, porte la même ou n'en a pas. @return array<string, int> */
function etoFicheDeZoe(string $ws, ?string $adresseDeBob): array
{
    $org = F::fiche($ws, 'ZZ', ['email_generic' => 'zoe@zz.example.test']);

    return ['org' => $org, 'zoe' => F::contact($ws, $org, 'Zoe', 'REFUSE', ['email' => 'zoe@zz.example.test', 'phone' => '+33639980061', 'linkedin_url' => etoProfilOppose($ws, 'zz.zoe')]),
        'bob' => F::contact($ws, $org, 'Bob', 'COLLEGUE', ['email' => $adresseDeBob]), 'eve' => F::contact($ws, $org, 'Eve', 'LIBRE', ['email' => 'eve@zz.example.test'])];
}

test('liste manuelle : l’adresse d’une personne opposée ne ressort ni par sa fiche ni par un collègue', function () {
    $z = etoFicheDeZoe($this->ws, null);
    $jumeau = F::contact($this->ws, $z['org'], 'Max', 'JUMEAU', ['email' => 'Zoe@zz.example.test']);
    $liste = DB::table('listes_manuelles')->insertGetId(['workspace_id' => $this->ws, 'nom' => 'ZZ', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('listes_manuelles_membres')->insert(['workspace_id' => $this->ws, 'liste_id' => $liste, 'company_id' => $z['org'], 'origine' => 'coche']);
    foreach ([$z['bob'], $z['eve'], $jumeau] as $c) {
        DB::table('listes_manuelles_membres')->insert(['workspace_id' => $this->ws, 'liste_id' => $liste, 'contact_id' => $c, 'origine' => 'coche']);
    }

    $lu = array_column($this->getJson("/api/v1/listes-manuelles/{$liste}/membres")->assertOk()->json('data'), 'export', 'first_name');
    expect($lu)->toEqual(['' => 'adresse_fermee', 'Bob' => 'adresse_fermee', 'Eve' => 'ouverte', 'Max' => 'retiree']);
});

test('contacts choisis : l’adresse d’une personne opposée ne sort pas sous le nom d’un collègue', function () {
    OriginesJeu::allumer();
    $z = etoFicheDeZoe($this->ws, 'zoe+x@zz.example.test');
    $csv = $this->post('/api/v1/crm/contacts/export', ['contact_ids' => [$z['bob'], $z['eve']]])->assertOk()->streamedContent();
    expect($csv)->toContain('eve@zz.example.test')->not->toContain('zoe');
});

test('médias : ni l’adresse ni le numéro d’un journaliste, ou d’un contact de la fiche liée, opposé par son profil', function () {
    $z = etoFicheDeZoe($this->ws, null);
    $media = fn (string $nom, array $plus): int => DB::table('media')->insertGetId($plus + ['workspace_id' => $this->ws, 'name' => $nom, 'media_type' => 'radio']);
    $m = $media('ZZ ADRESSE', ['email' => 'jo@zz-radio.example.test']);
    $n = $media('ZZ NUMERO', ['email' => 'redac@zz-radio.example.test', 'phone' => '01 99 00 00 62']);
    $media('ZZ FICHE', ['email' => 'zoe@zz.example.test', 'company_id' => $z['org']]);
    $media('ZZ LIBRE', ['email' => 'libre@zz-radio.example.test', 'phone' => '+33199000063']);
    foreach ([$m => 'zz.jo', $n => 'zz.al'] as $id => $slug) {
        etoProfilOppose($this->ws, $slug);
        DB::table('journalists')->insert(['workspace_id' => $this->ws, 'media_id' => $id, 'first_name' => 'Jo', 'last_name' => 'Martin', 'linkedin_slug' => $slug, 'email' => 'jo@zz-radio.example.test', 'phone' => '+33199000062']);
    }

    $l = etoLignes($this, 'media/export', 'Nom');
    expect(array_keys($l))->toBe(['ZZ NUMERO', 'ZZ LIBRE'])->and($l['ZZ NUMERO']['Téléphone'])->toBe('')->and($l['ZZ LIBRE']['Téléphone'])->toBe("'+33199000063");
});

test('journalistes : un confrère de la même rédaction ne ressort ni l’adresse ni le numéro de la personne opposée', function () {
    $m = DB::table('media')->insertGetId(['workspace_id' => $this->ws, 'name' => 'ZZ', 'media_type' => 'radio']);
    etoProfilOppose($this->ws, 'zz.jo');
    foreach ([['Martin', 'jo@zz.example.test', '+33199000071', 'zz.jo'], ['Durand', 'jo@zz.example.test', null, null], ['Petit', 'petit@zz.example.test', '01 99 00 00 71', null]] as [$nom, $email, $tel, $slug]) {
        DB::table('journalists')->insert(['workspace_id' => $this->ws, 'media_id' => $m, 'first_name' => 'Jo', 'last_name' => $nom, 'email' => $email, 'phone' => $tel, 'linkedin_slug' => $slug]);
    }

    $l = etoLignes($this, 'journalists/export', 'Nom');
    expect(array_keys($l))->toBe(['Petit'])->and($l['Petit']['Téléphone'])->toBe('');
});

test('Personnes, Origines et membres d’audience : l’adresse d’une personne opposée ne ressort pas par un collègue de sa fiche', function () {
    OriginesJeu::allumer();
    $ws = OriginesJeu::espace('axion-ia')->id;
    config(['crm.ingest.business_workspace' => 'axion-ia']);
    OriginesJeu::ouvrir($ws);
    etoCompte($ws);
    $z = etoFicheDeZoe($ws, 'zoe@zz.example.test');
    $audience = DB::table('email_audiences')->insertGetId(['workspace_id' => $ws, 'name' => 'ZZ', 'criteria' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    foreach (['bob' => 'zoe@zz.example.test', 'eve' => 'eve@zz.example.test'] as $nom => $email) {
        // Reliée au collègue par son contact seulement : la fiche se lit par lui.
        $p = OriginesJeu::personne($ws, $email, [OriginesJeu::entree(['post_ref' => "post_ref_{$nom}"])], ['contact_id' => $z[$nom]]);
        DB::table('abonnements')->insert(['workspace_id' => $ws, 'personne_id' => $p, 'canal' => 'lettre', 'statut' => 'abonne', 'consent_at' => now(), 'dernier_evenement_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('audience_members')->insert(['workspace_id' => $ws, 'audience_id' => $audience, 'company_id' => $z['org'], 'contact_id' => $z[$nom], 'added_at' => now()]);
    }

    foreach (['personnes', 'origines'] as $route) {
        expect($this->get("/api/v1/crm/{$route}/export")->assertOk()->streamedContent())->toContain('eve@zz.example.test')->not->toContain('zoe@');
    }
    $membres = $this->getJson("/api/v1/audiences/{$audience}/members")->assertOk();
    expect(array_column($membres->json('data'), 'email'))->toBe(['eve@zz.example.test'])->and($membres->json('data.0'))->not->toHaveKey('fiche_id');
});

test('entreprises : la personne opposée est en corbeille, son adresse ne ressort toujours pas par la fiche', function () {
    $z = etoFicheDeZoe($this->ws, null);
    DB::table('contacts')->where('id', $z['zoe'])->update(['deleted_at' => now()]);
    expect(etoLignes($this, 'companies/export', 'Dénomination')['ZZ']['Email'])->toBe('');
});

test('journaliste et média rattachés à deux entreprises : l’adresse de la personne opposée ne ressort par aucune des deux', function () {
    [$sienne, $duMedia] = [F::fiche($this->ws, 'ZZ SIENNE', ['email_generic' => 'jo@zz.example.test']), F::fiche($this->ws, 'ZZ DU MEDIA', ['email_generic' => 'jo@zz.example.test'])];
    $m = DB::table('media')->insertGetId(['workspace_id' => $this->ws, 'name' => 'ZZ', 'media_type' => 'radio', 'company_id' => $duMedia]);
    etoProfilOppose($this->ws, 'zz.jo');
    etoProfilOppose($this->ws, 'zz.al');
    $journaliste = fn (string $nom, string $email, ?string $slug) => DB::table('journalists')->insert(['workspace_id' => $this->ws, 'media_id' => $m, 'company_id' => $sienne, 'first_name' => 'Jo', 'last_name' => $nom, 'email' => $email, 'linkedin_slug' => $slug]);
    $journaliste('Martin', 'jo@zz.example.test', 'zz.jo');
    // Et dans l'autre sens : un contact opposé de l'entreprise du média ferme la même adresse chez un confrère.
    F::contact($this->ws, $duMedia, 'Al', 'REFUSE', ['email' => 'al@zz.example.test', 'linkedin_url' => 'https://www.linkedin.com/in/zz.al']);
    $journaliste('Durand', 'al@zz.example.test', null);

    $l = etoLignes($this, 'companies/export', 'Dénomination');
    expect($l['ZZ SIENNE']['Email'])->toBe('')->and($l['ZZ DU MEDIA']['Email'])->toBe('')
        ->and($this->get('/api/v1/journalists/export')->assertOk()->streamedContent())->not->toContain('@zz.example.test');
});
