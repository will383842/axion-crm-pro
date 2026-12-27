<?php

/**
 * Personnes joignables d'un segment (27/12/2026). Les MEMBRES jugent `QuarantaineSite` en direct ; l'APERÇU est une estimation qui suit
 * l'état enregistré (`joignabilite`) et ne fait que retirer. L'entreprise reste membre dans tous les cas. Fixtures FICTIVES.
 */

use App\Crm\Emails\VerificationEmail;
use App\Crm\FichesProtegees;
use App\Crm\Joignabilite\Joignabilite;
use App\Models\EmailAudience;
use App\Services\Audiences\AudienceBuilderService;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->ws = F::espace('zz-seg-quarantaine');
    $this->autre = F::espace('zz-seg-quarantaine-b');
    $this->service = app(AudienceBuilderService::class);

    $verifie = json_encode(['site_entreprise' => ['statut' => 'verifie']]);
    $trouve = json_encode(['site_entreprise' => ['statut' => 'trouve-verifie', 'origine' => 'candidat', 'ancien' => ['url' => 'https://zz-ancien.example.invalid']]]);
    $devine = ['website' => 'https://www.zz-devine.example.invalid/', 'website_method' => 'guess'];
    // nom => [fiche, adresse générique, personnes (nom => [adresse, source]), générique comptée, personnes comptées]
    $cas = [
        'vérifié' => [['website' => 'zz-verifie.example.invalid', 'website_method' => 'guess2', 'metadata' => $verifie], 'contact@zz-verifie.example.invalid',
            ['a' => ['a@zz-verifie.example.invalid', 'mentions-legales']], false, ['a']],
        'deviné, générique seule' => [$devine, 'contact@zz-devine.example.invalid', [], false, []],
        'deviné, générique derrière des personnes retenues' => [$devine, 'info@zz-devine.example.invalid',
            ['b' => ['b@zz-devine.example.invalid', 'insee'], 'c' => ['c@zz-ailleurs.example.invalid', 'site']], false, []],
        'deviné, personne connue ailleurs' => [$devine, null,
            ['d' => ['d@zz-devine.example.invalid', 'insee'], 'e' => ['e@zz-cabinet.example.invalid', 'insee']], false, ['e']],
        'ancien site' => [['website' => 'zz-prouve.example.invalid', 'website_method' => 'guess', 'metadata' => $trouve], 'contact@zz-ancien.example.invalid',
            ['f' => ['f@zz-ancien.example.invalid', 'insee'], 'g' => ['g@zz-prouve.example.invalid', 'site']], false, ['g']],
        'ancien site, générique sur le domaine prouvé' => [['website' => 'zz-prouve-bis.example.invalid', 'website_method' => 'guess', 'metadata' => $trouve],
            'contact@zz-prouve-bis.example.invalid', ['l' => ['l@zz-ancien.example.invalid', 'insee']], true, []],
        'saisie à la main' => [$devine, null, ['h' => ['h@zz-saisie.example.invalid', 'manuel']], false, ['h']],
        'sans site' => [[], 'contact@zz-sans-site.example.invalid', ['i' => ['i@zz-sans-site.example.invalid', 'site']], false, ['i']],
        'adresse générique seule' => [[], 'contact@zz-generique.example.invalid', [], true, []],
        'personne sans adresse' => [[], 'contact@zz-muette.example.invalid', ['j' => [null, 'insee']], true, []],
        'sans adresse, sans générique' => [[], null, ['k' => [null, 'insee']], false, []],
    ];
    $this->fiches = [];
    $this->personnes = [];
    $this->attendues = [];
    $this->generiques = 0;
    $this->fichesGenerique = [];
    foreach ($cas as $nom => [$attrs, $generique, $personnes, $generiqueComptee, $comptees]) {
        $id = F::fiche($this->ws, "ZZ {$nom}", $attrs + ['sector_main' => 'industrie', 'email_generic' => $generique]);
        $this->fiches[$nom] = $id;
        $this->generiques += (int) $generiqueComptee;
        if ($generiqueComptee) {
            $this->fichesGenerique[] = $id;
        }
        foreach ($personnes as $p => [$adresse, $source]) {
            $contact = F::contact($this->ws, $id, 'P', "ZZ{$p}", ['email' => $adresse, 'email_status' => 'valid', 'discovery_source' => $source]);
            $this->personnes[$p] = (int) (is_object($contact) ? $contact->id : $contact);
            if (in_array($p, $comptees, true)) {
                $this->attendues[] = $this->personnes[$p];
            }
        }
    }
    // Un autre espace, mêmes critères : rien n'en entre.
    $la = F::fiche($this->autre, 'ZZ ailleurs', ['sector_main' => 'industrie', 'email_generic' => 'contact@zz-b.example.invalid']);
    F::contact($this->autre, $la, 'P', 'ZZB', ['email' => 'p@zz-b.example.invalid', 'email_status' => 'valid']);
    $this->criteres = ['all' => [['field' => 'sector_main', 'op' => 'eq', 'value' => 'industrie']]];
});

/** Les états tels qu'un calcul à jour les dirait : ce que la quarantaine retient n'est « pas vérifié ». */
function sqEtatsAJour(object $t): void
{
    DB::table('contacts')->where('workspace_id', $t->ws)->whereNotNull('email')->update(['joignabilite' => Joignabilite::EMAIL_NON_VERIFIE]);
    DB::table('contacts')->whereIn('id', $t->attendues)->update(['joignabilite' => Joignabilite::EMAIL_VALIDE]);
    DB::table('companies')->where('workspace_id', $t->ws)->update(['joignabilite' => Joignabilite::EMAIL_NON_VERIFIE]);
    $joignables = [...$t->fichesGenerique, ...DB::table('contacts')->whereIn('id', $t->attendues)->pluck('company_id')->all()];
    DB::table('companies')->whereIn('id', $joignables)->update(['joignabilite' => Joignabilite::EMAIL_VALIDE]);
}

/** @return array{0: list<int>, 1: list<int>} les personnes nommées et les fiches membres */
function sqMembres(object $t): array
{
    $audience = EmailAudience::create(['workspace_id' => $t->ws, 'name' => 'ZZ segment ' . uniqid(), 'criteria' => $t->criteres]);
    $t->service->refresh($audience);
    $membres = DB::table('audience_members')->where('audience_id', $audience->id)->get();

    return [
        $membres->pluck('contact_id')->filter()->map(fn ($id): int => (int) $id)->sort()->values()->all(),
        $membres->pluck('company_id')->unique()->map(fn ($id): int => (int) $id)->sort()->values()->all(),
    ];
}

test('états à jour : l’aperçu et le recalcul comptent les mêmes joignables, et toutes les entreprises restent membres', function (string $role) {
    sort($this->attendues);
    sqEtatsAJour($this);
    $total = count($this->attendues) + $this->generiques;
    if ($role !== 'pgsql') {
        DB::statement('SET LOCAL ROLE axion_app');
    }
    try {
        WorkspaceContext::run($this->ws, function () use ($total): void {
            $reglages = fn (): array => array_map(fn (string $r): mixed => DB::scalar('SHOW ' . $r), ['parallel_setup_cost', 'parallel_tuple_cost', 'min_parallel_table_scan_size', 'enable_parallel_hash']);
            $avant = $reglages();
            expect($this->service->preview($this->ws, $this->criteres))->toBe(['companies' => count($this->fiches), 'contacts' => $total])
                ->and($reglages())->toBe($avant);
            expect(sqMembres($this))->toBe([$this->attendues, array_values($this->fiches)]);
        });
        // L'autre espace compte les siens, et eux seuls.
        WorkspaceContext::run($this->autre, function (): void {
            expect($this->service->preview($this->autre, $this->criteres))->toBe(['companies' => 1, 'contacts' => 1]);
        });
    } finally {
        DB::statement('RESET ROLE');
    }
})->with(['pgsql', 'role applicatif']);

test('état pas encore calculé : l’aperçu ne retire rien, les membres appliquent la règle', function () {
    sort($this->attendues);
    // Toutes les personnes à adresse (a à i, et l), et la générique des fiches restées sans personne.
    $sansPersonne = DB::table('companies as c')->where('c.workspace_id', $this->ws)->whereNotNull('c.email_generic')
        ->whereNotIn('c.id', DB::table('contacts')->whereNotNull('email')->select('company_id'))->count();
    $personnes = DB::table('contacts')->where('workspace_id', $this->ws)->whereNotNull('email')->count();

    expect($this->service->preview($this->ws, $this->criteres)['contacts'])->toBe($personnes + $sansPersonne)
        ->toBeGreaterThan(count($this->attendues) + $this->generiques)
        ->and(sqMembres($this)[0])->toBe($this->attendues);
});

test('état périmé : l’aperçu suit l’état, les membres la règle exacte', function (string $etat, int $ecart) {
    sort($this->attendues);
    sqEtatsAJour($this);
    $total = count($this->attendues) + $this->generiques;
    // Une personne en règle, sur une fiche sans adresse générique, dont l'état dit autre chose.
    DB::table('contacts')->where('id', $this->personnes['h'])->update(['joignabilite' => $etat]);

    expect($this->service->preview($this->ws, $this->criteres)['contacts'])->toBe($total + $ecart)
        ->and(sqMembres($this)[0])->toBe($this->attendues);
    // L'inverse : une personne en quarantaine qu'un vieil état dit valide est estimée joignable, sans être nommée.
    DB::table('contacts')->where('id', $this->personnes['b'])->update(['joignabilite' => Joignabilite::EMAIL_VALIDE]);
    expect($this->service->preview($this->ws, $this->criteres)['contacts'])->toBe($total + $ecart + 1)
        ->and(sqMembres($this)[0])->toBe($this->attendues);
})->with([
    'non vérifiée' => [Joignabilite::EMAIL_NON_VERIFIE, -1], 'invalide' => [Joignabilite::EMAIL_INVALIDE, -1], 'interdite' => [Joignabilite::EMAIL_INTERDIT, -1],
    'personnelle' => [Joignabilite::EMAIL_PERSONNEL, 0], 'partagée' => [Joignabilite::EMAIL_PARTAGE, 0],
]);

test('après le vrai calcul, l’adresse en quarantaine sort de l’aperçu ; le site vérifié ensuite la rend', function () {
    $ws = F::espace('zz-seg-calcul');
    $verif = static fn (string $e): string => json_encode(['email_verification' => ['statut' => 'valide', 'motif' => 'mx', 'verifie_par' => 'crm:emails:verifier',
        'empreinte' => VerificationEmail::empreinte($e), 'type' => 'generique']]);
    $ids = [];
    foreach (['prouve' => ['statut' => 'verifie'], 'devine' => []] as $nom => $marque) {
        $ids[] = $id = F::fiche($ws, "ZZ {$nom}", ['sector_main' => 'industrie', 'website' => "zz-{$nom}.example", 'website_method' => 'guess',
            'metadata' => json_encode($marque === [] ? (object) [] : ['site_entreprise' => $marque])]);
        F::contact($ws, $id, 'P', "ZZ{$nom}", ['email' => "p@zz-{$nom}.example", 'email_status' => 'valid', 'metadata' => $verif("p@zz-{$nom}.example")]);
    }
    $apercu = fn (): int => $this->service->preview($ws, $this->criteres)['contacts'];
    $calculer = static fn () => WorkspaceContext::run($ws, static fn () => Joignabilite::recalculerSeules($ws, $ids, 'business'));

    expect($apercu())->toBe(2);
    $calculer();
    expect($apercu())->toBe(1);
    DB::table('companies')->where('id', $ids[1])->update(['metadata' => json_encode(['site_entreprise' => ['statut' => 'verifie']])]);
    expect($apercu())->toBe(1); // l'état n'a pas encore été recalculé
    $calculer();
    expect($apercu())->toBe(2);
});

test('audience presse : l’état enregistré n’y change rien', function () {
    config(['crm.segments_ouverts' => 'presse']);
    $id = F::fiche($this->ws, 'ZZ presse', ['sector_main' => 'industrie']);
    F::proteger($this->ws, $id, FichesProtegees::TAG_PRESSE);
    F::contact($this->ws, $id, 'J', 'ZZ', ['email' => 'j@zz-presse.example.invalid', 'email_status' => 'valid', 'external_ref' => 'journaliste:zz-sq',
        'metadata' => json_encode(['acces' => 'email_redaction'])]);
    $presse = ['all' => [['field' => 'segment', 'op' => 'eq', 'value' => 'presse']]];
    $avant = $this->service->preview($this->ws, $presse);
    DB::table('contacts')->where('company_id', $id)->update(['joignabilite' => Joignabilite::EMAIL_NON_VERIFIE]);
    DB::table('companies')->where('id', $id)->update(['joignabilite' => Joignabilite::EMAIL_NON_VERIFIE]);

    expect($avant['contacts'])->toBe(1)->and($this->service->preview($this->ws, $presse))->toBe($avant);
});
