<?php

/**
 * Décision du 24/12/2026 : quand une personne demande une copie ou l'effacement de ses données, le CRM cherche AUSSI dans les contacts transmis par
 * les apporteurs. Les deux portes sont jouées : la console (demande RGPD traitée par un humain) et le site (canal signé). Données fictives.
 *
 * Retrouvée quel que soit l'état de la transmission, corrigée ou non, appliquée ou non · jamais les données d'une AUTRE personne ni d'un autre
 * espace · rien n'est supprimé ni vidé par l'effacement · les validations humaines ne changent pas.
 */

use App\Crm\Identite\CleDePersonne;
use App\Crm\Ingest\AnnulerLotEnrichissement;
use App\Crm\Ingest\AppliquerEnrichissement;
use App\Crm\Ingest\ReseauEnrichissementIngest;
use App\Crm\Ingest\SituationEnrichissement;
use App\Crm\Rgpd\SiteGdprService;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\BancMicroCrm as B;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const DDT_ELLE = 'elle@example.test';
const DDT_AUTRE = 'autre@example.test';
const DDT_CORRIGEE = 'corrigee@example.test';
const DDT_TEL = '+33199000010';
const DDT_TEL_AUTRE = '+33199000011';

beforeEach(function (): void {
    B::ouvrir();
    Storage::fake('local');
    Http::fake(['*' => Http::response(['ok' => true])]);
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'axion-ia', 'name' => 'WS', 'settings' => []])->id;
    $this->par = B::compte($this->ws);
    $this->actingAs($this->par);
    config(['crm.ingest.business_workspace' => 'axion-ia']);
});

/** @return array<string, ?string> */
function ddtPersonne(string $nom, ?string $email, ?string $tel = null): array
{
    [$prenom, $famille] = explode(' ', $nom, 2);

    return ['prenom' => $prenom, 'nom' => $famille, 'email' => $email, 'telephone' => $tel, 'fonction' => 'Fonction de ' . $prenom];
}

/** Une demande traitée par un humain dans la console, dans l'espace courant. */
function ddtConsole(string $type, string $email): array
{
    $ws = test()->ws;
    $id = DB::table('rgpd_requests')->insertGetId(['workspace_id' => $ws, 'type' => $type, 'status' => 'pending', 'subject_email' => $email, 'requested_at' => now(), 'metadata' => '{}', 'created_at' => now(), 'updated_at' => now()]);

    return test()->postJson("/api/v1/rgpd/requests/{$id}/process")->assertOk()->json();
}

/** Ce que la copie dit des transmissions, par cette porte. */
function ddtCopie(string $porte, string $email): array
{
    if ($porte === 'site') {
        return app(SiteGdprService::class)->export((string) CleDePersonne::pour($email), $email)['business']['transmissions_apporteurs'];
    }
    foreach (Storage::disk('local')->allFiles('gdpr-exports') as $f) {
        Storage::disk('local')->delete($f);
    }
    ddtConsole('access', $email);

    return json_decode(Crypt::decryptString((string) Storage::disk('local')->get(Storage::disk('local')->allFiles('gdpr-exports')[0])), true)['transmissions_apporteurs'];
}

function ddtEffacer(string $porte, string $email): array
{
    return $porte === 'site' ? app(SiteGdprService::class)->erase((string) CleDePersonne::pour($email), $email) : ddtConsole('erasure', $email);
}

function ddtValider(int $id, array $corrections = [], array $choix = ['creer_nouvelle' => true]): string
{
    return app(AppliquerEnrichissement::class)->appliquer(test()->ws, $id, (string) test()->par->id, $choix + ($corrections === [] ? [] : ['valeurs' => ['personne' => $corrections]]));
}

/** Une transmission amenée à cet état par les vrais gestes quand il y en a un. */
function ddtDansLEtat(string $etat, array $personne, array $corrections = []): int
{
    $id = B::file(test()->ws, [], $personne);
    $decidee = ['decidee_par' => (string) test()->par->id, 'decidee_le' => now()];
    if (in_array($etat, ['validee', 'annulee'], true)) {
        $lot = ddtValider($id, $corrections);
        $etat === 'annulee' && app(AnnulerLotEnrichissement::class)->annuler(test()->ws, $lot, test()->par);
    } elseif ($etat !== 'a_valider') {
        B::dans(test()->ws, fn () => DB::table('reseau_enrichissements')->where('id', $id)->update(['statut' => $etat] + ($etat === 'refusee' ? $decidee : [])));
    }
    expect(ddtLigne($id)->statut)->toBe($etat);

    return $id;
}

function ddtLigne(int $id): stdClass
{
    return B::lire(test()->ws, 'reseau_enrichissements', ['id' => $id]);
}

/** Ce que l'écran « À valider » laisse encore lire, tous états confondus. */
function ddtEcran(): string
{
    return B::dans(test()->ws, function (): string {
        $s = app(SituationEnrichissement::class);
        $ids = DB::table('reseau_enrichissements')->pluck('id')->all();

        return (string) json_encode([$s->file(test()->ws, SituationEnrichissement::STATUTS, null, 1, 200), $s->journal(test()->ws, 1, 200), array_map(fn ($id): ?array => $s->detail(test()->ws, (int) $id), $ids)], JSON_UNESCAPED_UNICODE);
    });
}

dataset('ddt_portes', ['console' => 'console', 'site' => 'site']);
dataset('ddt_etats', ['a_valider', 'a_arbitrer', 'remplacee', 'refusee', 'validee', 'annulee']);

// ── La copie ────────────────────────────────────────────────────────────────

test('copie : la personne est retrouvée dans chaque état, sans l’apporteur, ses références ni la décision', function (string $porte, string $etat) {
    ddtDansLEtat($etat, ddtPersonne('Jeanne Exemple', DDT_ELLE, DDT_TEL));
    $c = ddtCopie($porte, 'ELLE@example.test ');
    expect($c['a_verifier'])->toBe(0)->and($c['lignes'])->toHaveCount(1)
        ->and($c['lignes'][0]['recue'])->toBe(['prenom' => 'Jeanne', 'nom' => 'Exemple', 'fonction' => 'Fonction de Jeanne', 'email' => DDT_ELLE, 'telephone' => DDT_TEL])
        ->and($c['lignes'][0]['origine'])->toBe('apporteur')->and($c['lignes'][0]['entreprise'])->toBe('Exemple SAS')->and($c['lignes'][0]['information_tiers_version'])->toBe('information-article-14/v5');
    expect(json_encode($c))->not->toContain('site:')->not->toContain($etat)->not->toContain('opposee')->not->toContain((string) $this->par->id);
})->with('ddt_portes')->with('ddt_etats');

test('copie : corrigée à la validation, elle répond à l’ancienne et à la nouvelle adresse, lot gardé ou annulé', function (string $porte, string $etat, string $adresse) {
    ddtDansLEtat($etat, ddtPersonne('Jeanne Exemple', DDT_ELLE, DDT_TEL), ['email' => DDT_CORRIGEE, 'telephone' => DDT_TEL_AUTRE]);
    $l = ddtCopie($porte, $adresse)['lignes'];
    expect($l)->toHaveCount(1)->and($l[0]['recue']['email'])->toBe(DDT_ELLE)->and($l[0]['corrigee']['email'])->toBe(DDT_CORRIGEE)->and($l[0]['corrigee']['telephone'])->toBe(DDT_TEL_AUTRE)
        ->and($l[0]['fiche']['email'])->toBe(DDT_CORRIGEE);
})->with('ddt_portes')->with(['validee', 'annulee'])->with(['ancienne' => DDT_ELLE, 'nouvelle' => DDT_CORRIGEE]);

test('copie : le journal montre ce qui a été écrit et ce qui a été remplacé sur sa fiche', function (string $porte) {
    $e = B::fiche($this->ws);
    $c = B::contact($this->ws, $e, ['email' => DDT_ELLE, 'phone' => DDT_TEL_AUTRE, 'person_key' => CleDePersonne::pour(DDT_ELLE)]);
    $id = B::file($this->ws, ['candidats' => B::candidats($e, $c), 'action_proposee' => 'mettre_a_jour'], ddtPersonne('Jeanne Exemple', DDT_ELLE, DDT_TEL));
    ddtValider($id, choix: ['entreprise_id' => $e, 'contact_id' => $c, 'conflits_acceptes' => ['personne' => ['phone']]]);
    $m = collect(ddtCopie($porte, DDT_ELLE)['lignes'][0]['modifications']);
    expect($m->firstWhere('champ', 'phone'))->toMatchArray(['valeur_avant' => DDT_TEL_AUTRE, 'valeur_apres' => DDT_TEL])
        ->and($m->firstWhere('champ', 'title'))->toMatchArray(['valeur_avant' => null, 'valeur_apres' => 'Fonction de Jeanne'])
        ->and($m->pluck('champ')->all())->not->toContain('person_key');
})->with('ddt_portes');

test('copie : jamais les données d’une autre personne', function (string $porte, Closure $decor, string $qui, array $interdits, int $lignes, int $aVerifier) {
    $decor();
    $c = ddtCopie($porte, $qui);
    $texte = (string) json_encode($c, JSON_UNESCAPED_UNICODE);
    foreach ($interdits as $x) {
        expect($texte)->not->toContain($x);
    }
    expect($c['lignes'])->toHaveCount($lignes)->and($c['a_verifier'])->toBe($aVerifier);
})->with('ddt_portes')->with([
    'même entreprise, même standard, autre nom' => [function (): void {
        B::file(test()->ws, [], ddtPersonne('Jeanne Exemple', DDT_ELLE, DDT_TEL));
        B::file(test()->ws, [], ddtPersonne('Paul Voisin', DDT_AUTRE, DDT_TEL));
    }, DDT_ELLE, ['Paul', 'Voisin', DDT_AUTRE], 1, 0],
    'adresse partagée par deux noms : rien n’est montré, un humain vérifie' => [function (): void {
        B::file(test()->ws, [], ddtPersonne('Jeanne Exemple', DDT_ELLE, DDT_TEL));
        B::file(test()->ws, [], ddtPersonne('Paul Voisin', DDT_ELLE, DDT_TEL_AUTRE));
    }, DDT_ELLE, ['Paul', 'Jeanne', DDT_TEL, DDT_TEL_AUTRE], 0, 2],
    'Paul corrigé en Jeanne, demande de Paul' => [fn () => ddtDansLEtat('validee', ddtPersonne('Paul Voisin', DDT_AUTRE, DDT_TEL), ddtPersonne('Jeanne Exemple', DDT_ELLE, DDT_TEL_AUTRE)),
        DDT_AUTRE, ['Jeanne', 'Exemple"', DDT_ELLE, DDT_TEL_AUTRE], 1, 0],
    'Paul corrigé en Jeanne, demande de Jeanne' => [fn () => ddtDansLEtat('validee', ddtPersonne('Paul Voisin', DDT_AUTRE, DDT_TEL), ddtPersonne('Jeanne Exemple', DDT_ELLE, DDT_TEL_AUTRE)),
        DDT_ELLE, ['Paul', 'Voisin', DDT_AUTRE, DDT_TEL], 1, 0],
    'même carnet, l’apporteur a changé le nom' => [function (): void {
        $carnet = ['carnet_ref' => 'site:carnet-interlocuteur:' . Str::uuid()];
        foreach ([ddtPersonne('Jeanne Exemple', DDT_ELLE), ddtPersonne('Paul Voisin', DDT_AUTRE, DDT_TEL)] as $p) {
            $id = B::file(test()->ws, [], $p);
            B::dans(test()->ws, fn () => DB::update('UPDATE reseau_enrichissements SET charge = charge || ?::jsonb WHERE id = ?', [json_encode($carnet), $id]));
        }
    }, DDT_ELLE, ['Paul', 'Voisin', DDT_AUTRE, DDT_TEL], 1, 1],
]);

test('copie : Paul rattaché par erreur à la fiche de Jeanne : aucun des deux ne lit l’autre, journal et propositions compris', function (string $porte, string $qui) {
    $e = B::fiche($this->ws);
    $jeanne = B::contact($this->ws, $e, ['email' => DDT_ELLE, 'phone' => DDT_TEL_AUTRE, 'title' => 'Titre de Jeanne', 'person_key' => CleDePersonne::pour(DDT_ELLE)]);
    $id = B::file($this->ws, ['candidats' => B::candidats($e, $jeanne), 'action_proposee' => 'mettre_a_jour'], ddtPersonne('Paul Voisin', null, DDT_TEL));
    ddtValider($id, choix: ['entreprise_id' => $e, 'contact_id' => $jeanne, 'conflits_acceptes' => ['personne' => ['phone']]]);
    B::file($this->ws, [], ddtPersonne('Paul Voisin', DDT_AUTRE, DDT_TEL)); // ce qui relie Paul à son adresse
    $texte = (string) json_encode(ddtCopie($porte, $qui === 'Paul' ? DDT_AUTRE : DDT_ELLE), JSON_UNESCAPED_UNICODE);
    foreach ($qui === 'Paul' ? ['Jeanne', DDT_ELLE, DDT_TEL_AUTRE] : ['Paul', 'Voisin', DDT_AUTRE, DDT_TEL . '"'] as $x) {
        expect($texte)->not->toContain($x);
    }
    expect($texte)->toContain($qui === 'Paul' ? DDT_TEL : '"a_verifier":1');
})->with('ddt_portes')->with(['Paul', 'Jeanne']);

test('copie de la console : une proposition venue de la transmission d’un autre n’est pas montrée', function () {
    $e = B::fiche($this->ws);
    $jeanne = B::contact($this->ws, $e, ['email' => DDT_ELLE, 'phone' => DDT_TEL_AUTRE, 'title' => 'Titre de Jeanne', 'person_key' => CleDePersonne::pour(DDT_ELLE)]);
    foreach ([ddtPersonne('Paul Voisin', null, DDT_TEL), ddtPersonne('Jeanne Exemple', DDT_ELLE)] as $p) {
        ddtValider(B::file($this->ws, ['candidats' => B::candidats($e, $jeanne), 'action_proposee' => 'mettre_a_jour'], $p), choix: ['entreprise_id' => $e, 'contact_id' => $jeanne]);
    }
    ddtConsole('access', DDT_ELLE);
    $contenu = json_decode(Crypt::decryptString((string) Storage::disk('local')->get(Storage::disk('local')->allFiles('gdpr-exports')[0])), true);
    expect(array_column($contenu['propositions_champs'], 'valeur_proposee'))->toBe(['Fonction de Jeanne']);
});

test('copie : rien d’un autre espace, même pour la même personne', function (string $porte) {
    $ailleurs = B::espace();
    B::file($ailleurs, [], ddtPersonne('Jeanne Exemple', DDT_ELLE, DDT_TEL), ['denomination' => 'Société Ailleurs']);
    expect(ddtCopie($porte, DDT_ELLE))->toMatchArray(['lignes' => [], 'a_verifier' => 0]);
    B::file($this->ws, [], ddtPersonne('Jeanne Exemple', DDT_ELLE, DDT_TEL));
    $c = ddtCopie($porte, DDT_ELLE);
    expect($c['lignes'])->toHaveCount(1)->and(json_encode($c))->not->toContain('Ailleurs');
})->with('ddt_portes');

test('copie : même réception fermée, ce qui est gardé est montré', function (string $porte) {
    B::file($this->ws, [], ddtPersonne('Jeanne Exemple', DDT_ELLE));
    config(['crm.ingest.reseau_enrichissements_enabled' => false]);
    expect(ddtCopie($porte, DDT_ELLE)['lignes'])->toHaveCount(1);
})->with('ddt_portes');

// ── L'effacement ────────────────────────────────────────────────────────────

test('effacement : la transmission est mise à l’écart dans chaque état, rien n’est vidé, l’écran ne la montre plus', function (string $porte, string $etat, bool $corrigee) {
    $id = ddtDansLEtat($etat, ddtPersonne('Jeanne Exemple', DDT_ELLE, DDT_TEL), $corrigee ? ['email' => DDT_CORRIGEE] : []);
    $avant = json_decode(ddtLigne($id)->charge, true);
    $lignes = B::dans($this->ws, fn (): array => DB::table('reseau_enrichissements_journal')->orderBy('id')->get()->all());
    expect(ddtEcran())->toContain('Exemple');

    ddtEffacer($porte, DDT_ELLE);

    $l = ddtLigne($id);
    $enFile = in_array($etat, ['a_valider', 'a_arbitrer', 'remplacee'], true);
    expect($l->statut)->toBe($enFile ? 'opposee' : $etat)
        ->and(array_diff_key(json_decode($l->charge, true), ['mise_a_l_ecart' => 1]))->toEqual($avant)
        ->and(json_decode($l->charge, true)['mise_a_l_ecart']['motif'])->toBe('demande_effacement')
        ->and(B::dans($this->ws, fn (): array => DB::table('reseau_enrichissements_journal')->orderBy('id')->get()->all()))->toEqual($lignes);
    foreach ([DDT_ELLE, DDT_CORRIGEE, DDT_TEL, 'Jeanne'] as $x) {
        expect(ddtEcran())->not->toContain($x);
    }
    // Sa fiche, née de la transmission, est à l'écart elle aussi, même si elle porte une autre adresse.
    expect(DB::table('contacts')->whereNull('deleted_at')->count())->toBe(0);
    if ($etat === 'validee') {
        expect(json_decode((string) DB::table('contacts')->value('metadata'), true)['motif'])->toBe('demande_effacement');
    }
    // Rejouée : rien de plus.
    ddtEffacer($porte, DDT_ELLE);
    expect(ddtLigne($id))->toEqual($l);
})->with('ddt_portes')->with('ddt_etats')->with(['telle quelle' => false, 'corrigée' => true]);

test('effacement : sa fiche, candidate d’une transmission ou modifiée par celle d’un autre, ne se lit plus à l’écran', function (string $porte) {
    $e = B::fiche($this->ws);
    $jeanne = B::contact($this->ws, $e, ['email' => DDT_ELLE, 'phone' => DDT_TEL_AUTRE, 'person_key' => CleDePersonne::pour(DDT_ELLE)]);
    $plus = ['candidats' => B::candidats($e, $jeanne), 'action_proposee' => 'mettre_a_jour'];
    ddtValider(B::file($this->ws, $plus, ddtPersonne('Paul Voisin', null, DDT_TEL)), choix: ['entreprise_id' => $e, 'contact_id' => $jeanne, 'conflits_acceptes' => ['personne' => ['phone']]]);
    B::file($this->ws, $plus, ddtPersonne('Paul Voisin', DDT_AUTRE));
    expect(ddtEcran())->toContain(DDT_ELLE)->toContain(DDT_TEL_AUTRE);
    ddtEffacer($porte, DDT_ELLE);
    expect(ddtEcran())->not->toContain(DDT_ELLE)->not->toContain(DDT_TEL_AUTRE)->not->toContain('Jeanne')->toContain('Voisin');
})->with('ddt_portes');

test('effacement de Paul, rattaché par erreur à la fiche de Jeanne : ses valeurs quittent l’écran, la fiche de Jeanne reste', function (string $porte) {
    $e = B::fiche($this->ws);
    $jeanne = B::contact($this->ws, $e, ['email' => DDT_ELLE, 'person_key' => CleDePersonne::pour(DDT_ELLE)]);
    ddtValider(B::file($this->ws, ['candidats' => B::candidats($e, $jeanne), 'action_proposee' => 'mettre_a_jour'], ddtPersonne('Paul Voisin', null, DDT_TEL)), choix: ['entreprise_id' => $e, 'contact_id' => $jeanne]);
    B::dans($this->ws, fn () => DB::table('contacts')->where('id', $jeanne)->update(['phone' => null])); // corrigée à la main : seul le journal garde le numéro
    B::file($this->ws, [], ddtPersonne('Paul Voisin', DDT_AUTRE, DDT_TEL));
    expect(ddtEcran())->toContain(DDT_TEL);
    ddtEffacer($porte, DDT_AUTRE);
    expect(ddtEcran())->not->toContain(DDT_TEL)->not->toContain('Voisin')->and(B::lire($this->ws, 'contacts', ['id' => $jeanne])->deleted_at)->toBeNull();
})->with('ddt_portes');

test('effacement : un numéro que la file donne aussi à un autre nom n’est pas opposé ; donné à elle seule, il l’est', function (string $porte, bool $partage) {
    B::file($this->ws, [], ddtPersonne('Jeanne Exemple', DDT_ELLE, '+33600000010'));
    B::file($this->ws, [], ddtPersonne('Paul Voisin', DDT_AUTRE, $partage ? '+33600000010' : DDT_TEL));
    ddtEffacer($porte, DDT_ELLE);
    expect(DB::table('opt_out')->whereNotNull('phone')->count() > 0)->toBe(! $partage);
})->with('ddt_portes')->with(['partagé' => true, 'à elle seule' => false]);

test('adresse partagée avec quelqu’un dont la ligne a été vidée : le doute reste, rien n’est montré ni marqué', function (string $porte) {
    config(['crm.outbound.transmissions_enabled' => true]);
    $elle = B::file($this->ws, [], ddtPersonne('Jeanne Exemple', DDT_ELLE));
    $lui = B::file($this->ws, [], ddtPersonne('Paul Voisin', DDT_ELLE));
    ddtConsole('opposition', DDT_ELLE); // le site est prévenu pour les deux : c'est la seule trace qui restera de Paul
    B::dans($this->ws, fn () => DB::table('reseau_enrichissements')->where('id', $lui)->update(['statut' => 'opposee', 'charge' => '{}']));
    expect(ddtCopie($porte, DDT_ELLE))->toMatchArray(['lignes' => [], 'a_verifier' => 1]);
    ddtEffacer($porte, DDT_ELLE);
    expect(json_decode(ddtLigne($elle)->charge, true))->not->toHaveKey('mise_a_l_ecart');
})->with('ddt_portes');

test('effacement : le même carnet, transmis ensuite sous une autre adresse, reste fermé ; un autre carnet du même numéro aussi', function (string $porte) {
    $id = ddtDansLEtat('a_valider', ddtPersonne('Jeanne Exemple', DDT_ELLE, '+33600000010'));
    $carnet = json_decode(ddtLigne($id)->charge, true)['carnet_ref'];
    ddtEffacer($porte, DDT_ELLE);
    $recevoir = fn (string $c, array $p): string => B::dans($this->ws, fn (): string => app(ReseauEnrichissementIngest::class)->recevoir($this->ws, [
        'event_id' => $e = (string) Str::uuid(), 'subject_ref' => 'site:transmission:' . $e, 'carnet_ref' => $c, 'apporteur_ref' => B::APPORTEUR, 'sequence' => 1768903200001,
        'entreprise' => ['siren' => B::SIREN, 'denomination' => 'Exemple SAS', 'est_media' => false], 'personne' => $p, 'information_art14' => ['version' => 'information-article-14/v5']]));
    expect($recevoir($carnet, ddtPersonne('Jeanne Exemple', DDT_CORRIGEE)))->toBe('opposee')
        ->and($recevoir('site:carnet-interlocuteur:' . Str::uuid(), ddtPersonne('Jeanne Exemple', null, '+33600000010')))->toBe('opposee')
        ->and($recevoir('site:carnet-interlocuteur:' . Str::uuid(), ddtPersonne('Paul Voisin', DDT_AUTRE, DDT_TEL)))->toBe('queued');
})->with('ddt_portes');

test('effacement : une autre personne n’est jamais touchée', function (string $porte, string $cas) {
    $voisin = ddtPersonne('Paul Voisin', $cas === 'adresse partagée' ? DDT_ELLE : DDT_AUTRE, $cas === 'même numéro' ? DDT_TEL : DDT_TEL_AUTRE);
    $elle = B::file($this->ws, [], ddtPersonne('Jeanne Exemple', DDT_ELLE, DDT_TEL));
    $lui = B::file($this->ws, [], $voisin);
    $ficheDeLui = B::contact($this->ws, B::fiche($this->ws, ['siren' => '732829320']), ['first_name' => 'Paul', 'last_name' => 'Voisin', 'email' => DDT_AUTRE, 'phone' => $voisin['telephone']]);
    $avant = [ddtLigne($lui), B::lire($this->ws, 'contacts', ['id' => $ficheDeLui])];
    $journal = [];
    Log::listen(function ($m) use (&$journal): void {
        $journal[] = $m->message . json_encode($m->context);
    });
    ddtEffacer($porte, DDT_ELLE);
    expect([ddtLigne($lui), B::lire($this->ws, 'contacts', ['id' => $ficheDeLui])])->toEqual($avant)
        ->and(DB::table('opt_out')->whereNotNull('phone')->pluck('phone')->all())->not->toContain($voisin['telephone']);
    if ($cas === 'adresse partagée') { // on ne sait pas qui parle : personne n'est marqué, un humain est prévenu, sans aucune coordonnée
        expect(ddtLigne($elle)->statut)->toBe('a_valider')->and($texte = implode("\n", $journal))->toContain('rgpd.transmissions_a_verifier')->and($texte)->not->toContain(DDT_ELLE)->not->toContain('Jeanne');
    } else {
        expect(ddtLigne($elle)->statut)->toBe('opposee');
    }
})->with('ddt_portes')->with(['même numéro', 'adresse partagée', 'rien en commun']);

test('effacement : Paul corrigé en Jeanne ; l’un efface, l’écran cache sa version seule et la fiche de l’autre reste', function (string $porte, string $qui) {
    $id = ddtDansLEtat('validee', ddtPersonne('Paul Voisin', DDT_AUTRE, DDT_TEL), ddtPersonne('Jeanne Exemple', DDT_ELLE, DDT_TEL_AUTRE));
    ddtEffacer($porte, $qui === 'Paul' ? DDT_AUTRE : DDT_ELLE);
    expect(ddtLigne($id)->statut)->toBe('validee')->and(DB::table('contacts')->whereNull('deleted_at')->count())->toBe($qui === 'Paul' ? 1 : 0);
    $qui === 'Paul' ? expect(ddtEcran())->not->toContain('Voisin') : expect(ddtEcran())->toContain('Voisin');
    // L'autre garde son droit entier : sa copie, puis son propre effacement.
    $autre = ddtCopie($porte, $qui === 'Paul' ? DDT_ELLE : DDT_AUTRE)['lignes'];
    expect($autre)->toHaveCount(1)->and($autre[0][$qui === 'Paul' ? 'corrigee' : 'recue']['nom'])->toBe($qui === 'Paul' ? 'Exemple' : 'Voisin');
    ddtEffacer($porte, $qui === 'Paul' ? DDT_ELLE : DDT_AUTRE);
    expect(json_decode(ddtLigne($id)->charge, true)['mise_a_l_ecart']['versions'])->toEqualCanonicalizing([0, 1]);
})->with('ddt_portes')->with(['Paul', 'Jeanne']);

test('effacement : les propositions ouvertes par sa transmission sont mises à l’écart, pas celles d’un autre', function (string $porte) {
    $e = B::fiche($this->ws);
    $c = B::contact($this->ws, $e, ['email' => null, 'title' => 'Ancien titre', 'phone' => null]);
    $d = B::contact($this->ws, $e, ['first_name' => 'Paul', 'last_name' => 'Voisin', 'email' => DDT_AUTRE, 'title' => 'Ancien titre']);
    ddtValider(B::file($this->ws, ['candidats' => B::candidats($e, $c), 'action_proposee' => 'mettre_a_jour'], ddtPersonne('Jeanne Exemple', DDT_ELLE)), choix: ['entreprise_id' => $e, 'contact_id' => $c]);
    ddtValider(B::file($this->ws, ['candidats' => B::candidats($e, $d), 'action_proposee' => 'mettre_a_jour'], ddtPersonne('Paul Voisin', DDT_AUTRE)), choix: ['entreprise_id' => $e, 'contact_id' => $d]);
    B::dans($this->ws, fn () => DB::table('contacts')->where('id', $c)->update(['email' => null])); // retirée à la main : seule la transmission relie encore
    ddtEffacer($porte, DDT_ELLE);
    $ecartees = DB::table('propositions_champs_ecartees')->pluck('proposition_id')->all();
    expect(DB::table('propositions_champs')->whereIn('id', $ecartees)->pluck('valeur_proposee')->all())->toBe(['Fonction de Jeanne'])
        ->and(DB::table('propositions_champs')->where('statut', 'en_attente')->count())->toBe(2);
})->with('ddt_portes');

test('effacement : aucune suppression, aucune purge ouverte, et rien ne bouge sans un humain', function () {
    $id = B::file($this->ws, [], ddtPersonne('Jeanne Exemple', DDT_ELLE));
    $this->postJson('/api/v1/rgpd/requests', ['type' => 'erasure', 'subject_email' => DDT_ELLE])->assertCreated();
    expect(ddtLigne($id)->statut)->toBe('a_valider')->and((require config_path('crm.php'))['ingest']['reseau_enrichissements_enabled'])->toBeFalse();
    $supprime = [];
    DB::listen(function ($q) use (&$supprime): void {
        preg_match('/^\s*(delete|truncate)\b/i', $q->sql) === 1 && $supprime[] = $q->sql;
    });
    ddtEffacer('console', DDT_ELLE);
    expect($supprime)->toBe([])->and(DB::table('reseau_enrichissements')->count())->toBe(1);
});

test('effacement par le site : l’avis au site part toujours, la ligne mise à l’écart reste reconnue par le rattrapage', function (bool $panne) {
    B::file($this->ws, [], ddtPersonne('Jeanne Exemple', DDT_ELLE));
    config(['crm.outbound.transmissions_enabled' => ! $panne]);
    ddtConsole('erasure', DDT_ELLE);
    config(['crm.outbound.transmissions_enabled' => true]);
    $this->artisan('crm:outbound-rattraper', ['--depuis' => '2020-01-01', '--appliquer' => true])->assertExitCode(0)->run();
    expect(DB::table('crm_outbound_events')->whereRaw("payload ->> 'subject_ref' IS NOT NULL")->pluck('event_type')->all())->toBe(['erasure']);
})->with(['direct' => false, 'rattrapage' => true]);

test('sous le rôle de l’application, la RLS ne cache rien de l’espace et ne montre rien d’un autre', function () {
    $id = B::file($this->ws, [], ddtPersonne('Jeanne Exemple', DDT_ELLE));
    $autre = B::file($ailleurs = B::espace(), [], ddtPersonne('Jeanne Exemple', DDT_ELLE));
    $copie = B::sousRls(fn (): array => ddtCopie('site', DDT_ELLE));
    expect($copie['lignes'])->toHaveCount(1);
    // La demande est déjà enregistrée (le site la rejoue) : l'alerte à la console, hors sujet ici, ne part pas une seconde fois.
    DB::table('rgpd_requests')->insert(['workspace_id' => $this->ws, 'type' => 'erasure', 'status' => 'pending', 'subject_email' => DDT_ELLE, 'requested_at' => now(), 'metadata' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    B::sousRls(fn (): array => ddtEffacer('site', DDT_ELLE));
    expect(ddtLigne($id)->statut)->toBe('opposee')->and(B::lire($ailleurs, 'reseau_enrichissements', ['id' => $autre])->statut)->toBe('a_valider');
});
