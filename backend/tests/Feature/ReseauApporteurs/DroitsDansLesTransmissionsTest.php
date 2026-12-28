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
use App\Crm\Ingest\EnrichissementRefuse;
use App\Crm\Ingest\ReseauEnrichissementIngest;
use App\Crm\Ingest\SituationEnrichissement;
use App\Crm\Rgpd\SiteGdprService;
use App\Crm\Rgpd\TransmissionsDuDemandeur;
use App\Crm\Taxonomy;
use App\Models\Workspace;
use App\Support\ListeSuppression;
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
        DDT_AUTRE, ['Jeanne', 'Exemple"', DDT_ELLE, DDT_TEL_AUTRE], 1, 1],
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

/** Une transmission de plus dans ce carnet, reçue par la vraie réception ; rend sa ligne. */
function ddtRecevoir(string $carnet, array $personne, int $sequence = 1768903200001): stdClass
{
    $ws = test()->ws;
    $e = (string) Str::uuid();
    B::dans($ws, fn (): string => app(ReseauEnrichissementIngest::class)->recevoir($ws, ['event_id' => $e, 'subject_ref' => 'site:transmission:' . $e, 'carnet_ref' => $carnet, 'apporteur_ref' => B::APPORTEUR,
        'sequence' => $sequence, 'entreprise' => ['siren' => B::SIREN, 'denomination' => 'Exemple SAS', 'est_media' => false], 'personne' => $personne, 'information_art14' => ['version' => 'information-article-14/v5']]));

    return B::lire($ws, 'reseau_enrichissements', ['event_id' => $e]);
}

/** Le signalement que l'écran montre, dans la liste comme dans le détail. */
function ddtAlerte(int $id): ?string
{
    return B::dans(test()->ws, function () use ($id): ?string {
        $s = app(SituationEnrichissement::class);
        $liste = collect($s->file(test()->ws, SituationEnrichissement::STATUTS, null, 1, 200)['data'])->firstWhere('id', $id)['alerte'];
        expect($s->detail(test()->ws, $id)['alerte'])->toBe($liste);

        return $liste;
    });
}

function ddtRefus(Closure $geste): string
{
    try {
        $geste();
    } catch (EnrichissementRefuse $e) {
        return $e->motif;
    }

    return 'aucun';
}

/** Jeanne, connue d'une fiche, est effacée ; puis transmise une première fois à cette adresse : refusée, il n'en reste rien de lisible. Rend le carnet. */
function ddtEffaceePuisRefusee(string $porte): string
{
    // Ailleurs que dans l'entreprise transmise : ensuite, seul le carnet la relie à elle-même.
    B::contact(test()->ws, B::fiche(test()->ws, ['siren' => '732829320', 'denomination' => 'Ailleurs']), ['email' => DDT_ELLE, 'phone' => DDT_TEL, 'person_key' => CleDePersonne::pour(DDT_ELLE)]);
    ddtEffacer($porte, DDT_ELLE);
    $carnet = 'site:carnet-interlocuteur:' . Str::uuid();
    $premiere = ddtRecevoir($carnet, ddtPersonne('Jeanne Exemple', DDT_ELLE, DDT_TEL));
    expect($premiere->statut)->toBe('opposee')->and(array_keys(json_decode($premiere->charge, true)))->toBe(['nom_efface'])
        ->and(json_encode($premiere))->not->toContain('Jeanne')->not->toContain('Exemple')->not->toContain('@')->not->toContain($carnet);

    return $carnet;
}

test('personne effacée, refusée une première fois, qui revient par le même carnet sous une nouvelle adresse et un nouveau numéro : refusée encore', function (string $porte, string $nom) {
    $carnet = ddtEffaceePuisRefusee($porte);
    foreach ([1768903200002, 1768903200003] as $sequence) {
        $l = ddtRecevoir($carnet, ddtPersonne($nom, "nouvelle{$sequence}@example.test", '+33199000077'), $sequence);
        expect($l->statut)->toBe('opposee')->and($l->charge)->not->toContain('@');
    }
    expect(DB::table('contacts')->whereNull('deleted_at')->count())->toBe(0);
})->with('ddt_portes')->with(['même nom' => 'Jeanne Exemple', 'dans l’autre ordre, sans casse' => 'EXEMPLE jeanne']);

test('même carnet, un nom qui ne suffit pas à trancher : la ligne attend, signalée, et ne crée rien sans confirmation', function (string $porte, string $nom) {
    $carnet = ddtEffaceePuisRefusee($porte);
    $l = ddtRecevoir($carnet, ddtPersonne($nom, DDT_AUTRE, DDT_TEL_AUTRE), 1768903200002);
    expect($l->statut)->toBe('a_arbitrer')->and(ddtAlerte((int) $l->id))->toBe('effacement_dans_le_carnet');
    $choix = ['creer_nouvelle' => true];
    expect(ddtRefus(fn () => ddtValider((int) $l->id, choix: $choix)))->toBe('effacement_dans_le_carnet')->and(DB::table('contacts')->whereNull('deleted_at')->count())->toBe(0)
        ->and(ddtLigne((int) $l->id))->toEqual($l);
    // Une correction du nom à la validation ne contourne pas le refus : sous le nom effacé, c'est elle.
    if ($nom === 'J. Exemple') {
        expect(ddtRefus(fn () => ddtValider((int) $l->id, ['prenom' => 'Jeanne'], $choix + ['confirme_autre_personne' => true])))->toBe('opposee')->and(DB::table('contacts')->whereNull('deleted_at')->count())->toBe(0);

        return;
    }
    ddtValider((int) $l->id, choix: $choix + ['confirme_autre_personne' => true]);
    expect(DB::table('contacts')->whereNull('deleted_at')->sole()->last_name)->toBe('Voisin');
})->with('ddt_portes')->with(['initiale' => 'J. Exemple', 'une autre personne' => 'Paul Voisin']);

test('adresse partagée effacée : Paul, refusé une fois à cette adresse, revient avec la sienne ; il n’est pas refusé, seulement signalé', function (string $porte) {
    foreach (['Jeanne Exemple', 'Paul Voisin'] as $nom) {
        B::file($this->ws, [], ddtPersonne($nom, DDT_ELLE));
    }
    ddtEffacer($porte, DDT_ELLE);
    $carnet = 'site:carnet-interlocuteur:' . Str::uuid();
    expect(ddtRecevoir($carnet, ddtPersonne('Paul Voisin', DDT_ELLE))->statut)->toBe('opposee');
    $l = ddtRecevoir($carnet, ddtPersonne('Paul Voisin', DDT_AUTRE, DDT_TEL_AUTRE), 1768903200002);
    expect($l->statut)->toBe('a_arbitrer')->and(ddtAlerte((int) $l->id))->toBe('effacement_dans_le_carnet');
})->with('ddt_portes');

test('adresse effacée sans qu’aucun nom y soit connu : Paul, refusé une fois à cette adresse, revient avec la sienne ; on ne sait pas qui a demandé, la ligne attend, signalée', function (string $porte, bool $ficheSansNom) {
    if ($ficheSansNom) {
        B::contact($this->ws, B::fiche($this->ws), ['first_name' => null, 'last_name' => '', 'email' => DDT_ELLE, 'person_key' => CleDePersonne::pour(DDT_ELLE)]);
    }
    ddtEffacer($porte, DDT_ELLE);
    $carnet = 'site:carnet-interlocuteur:' . Str::uuid();
    $premiere = ddtRecevoir($carnet, ddtPersonne('Paul Voisin', DDT_ELLE));
    expect($premiere->statut)->toBe('opposee')->and(json_decode($premiere->charge, true))->toHaveKeys(['nom_efface', 'doute'])->and($premiere->charge)->not->toContain('Voisin');
    $l = ddtRecevoir($carnet, ddtPersonne('Paul Voisin', DDT_AUTRE, DDT_TEL_AUTRE), 1768903200002);
    expect($l->statut)->toBe('a_arbitrer')->and(ddtAlerte((int) $l->id))->toBe('effacement_dans_le_carnet')
        ->and(ddtRefus(fn () => ddtValider((int) $l->id)))->toBe('effacement_dans_le_carnet');
})->with('ddt_portes')->with(['adresse inconnue du CRM' => false, 'fiche sans nom' => true]);

test('confirmer que c’est une autre personne laisse une trace dans la ligne : qui, quand, quelle alerte ; ni nom ni coordonnée, jamais montrée', function (string $geste, array $corrections) {
    $carnet = ddtEffaceePuisRefusee('console');
    $fiche = B::fiche($this->ws);
    $contact = $geste === 'mettre à jour' ? B::contact($this->ws, $fiche, ['first_name' => 'Paul', 'last_name' => 'Voisin', 'email' => DDT_AUTRE]) : null;
    $l = ddtRecevoir($carnet, ddtPersonne('Paul Voisin', DDT_AUTRE, DDT_TEL_AUTRE), 1768903200002);
    $choix = ['entreprise_id' => $fiche] + ($contact === null ? ['sans_completer' => true] : ['contact_id' => $contact, 'mettre_a_jour' => true]) + ['confirme_autre_personne' => true];
    $this->travelTo('2026-12-24 10:00:00');
    ddtValider((int) $l->id, $corrections, $choix);

    $charge = json_decode(ddtLigne((int) $l->id)->charge, true);
    expect($charge['confirmation_humaine'] ?? null)->toEqual(['alerte' => 'effacement_dans_le_carnet', 'par' => (string) $this->par->id, 'le' => now()->toIso8601String()])
        ->and($charge['personne'])->toEqual(json_decode($l->charge, true)['personne'])->and(isset($charge['personne_corrigee']))->toBe($corrections !== [])
        ->and(ddtEcran())->not->toContain('confirmation_humaine')
        ->and(json_encode([ddtCopie('site', DDT_AUTRE), ddtCopie('console', DDT_AUTRE)]))->toContain('Voisin')->not->toContain('confirmation_humaine')->not->toContain((string) $this->par->id);
    // L'effacement qu'il demanderait ensuite garde la trace : la décision a bien été prise.
    ddtEffacer('site', DDT_AUTRE);
    expect(json_decode(ddtLigne((int) $l->id)->charge, true))->toHaveKeys(['mise_a_l_ecart', 'confirmation_humaine']);
})->with(['rattacher', 'mettre à jour'])->with(['telle que reçue' => [[]], 'corrigée' => [['fonction' => 'Autre fonction']]]);

test('confirmation envoyée sans qu’aucune alerte ne la demande : aucune trace, rien n’a été levé', function () {
    $id = B::file($this->ws, [], ddtPersonne('Paul Voisin', DDT_AUTRE));
    $charge = ddtLigne($id)->charge;
    ddtValider($id, choix: ['creer_nouvelle' => true, 'confirme_autre_personne' => true]);
    expect(ddtLigne($id)->charge)->toBe($charge);
});

test('sans effacement dans le carnet, rien n’est signalé ni demandé', function () {
    ddtEffaceePuisRefusee('console');
    $l = ddtRecevoir('site:carnet-interlocuteur:' . Str::uuid(), ddtPersonne('Paul Voisin', DDT_AUTRE, DDT_TEL_AUTRE));
    expect(ddtAlerte((int) $l->id))->toBeNull();
    ddtValider((int) $l->id);
});

test('par la vraie route : refus 409 avec son message, puis confirmation', function () {
    $carnet = ddtEffaceePuisRefusee('console');
    $entreprise = B::fiche($this->ws);
    $l = ddtRecevoir($carnet, ddtPersonne('Paul Voisin', DDT_AUTRE, DDT_TEL_AUTRE), 1768903200002);
    config(['crm.ingest.business_workspace' => 'axion-ia']);
    $url = "/api/v1/crm/reseau/a-valider/{$l->id}";
    $corps = ['action' => 'rattacher', 'cible_entreprise_id' => $entreprise, 'empreinte' => $this->getJson($url)->assertOk()->assertJsonPath('data.alerte', 'effacement_dans_le_carnet')->json('data.empreinte')];
    $this->postJson("{$url}/valider", $corps)->assertStatus(409)->assertJsonPath('erreur', 'effacement_dans_le_carnet');
    $this->postJson("{$url}/valider", $corps + ['confirme_autre_personne' => true])->assertOk();
});

test('un effacement ne vide jamais, même plus tard : lot annulé ensuite, la ligne passe à annulée et garde sa charge ; une vraie opposition, elle, vide', function (string $porte, bool $opposition) {
    $id = B::file($this->ws, [], ddtPersonne('Jeanne Exemple', DDT_ELLE, DDT_TEL));
    $lot = ddtValider($id);
    ddtEffacer($porte, DDT_ELLE);
    $opposition && ddtConsole('opposition', DDT_ELLE);
    $charge = ddtLigne($id)->charge;
    app(AnnulerLotEnrichissement::class)->annuler($this->ws, $lot, $this->par);
    expect([ddtLigne($id)->statut, ddtLigne($id)->charge])->toBe($opposition ? ['opposee', '{}'] : ['annulee', $charge])->and(ddtEcran())->not->toContain(DDT_ELLE)->not->toContain(DDT_TEL);
})->with('ddt_portes')->with(['effacement seul' => false, 'puis opposition' => true]);

test('un effacement ne vide jamais : décidée ensuite au doute, la ligne est écartée sans être vidée', function (string $porte) {
    B::file($this->ws, [], ddtPersonne('Jeanne Exemple', DDT_ELLE));
    $paul = B::file($this->ws, [], ddtPersonne('Paul Voisin', DDT_ELLE)); // même adresse : on ne sait pas qui parle
    ddtEffacer($porte, DDT_ELLE);
    $charge = ddtLigne($paul)->charge;
    expect(fn () => ddtValider($paul))->toThrow(EnrichissementRefuse::class);
    expect([ddtLigne($paul)->statut, ddtLigne($paul)->charge])->toBe(['opposee', $charge])->and(ddtEcran())->not->toContain('Voisin');
})->with('ddt_portes');

test('un carnet passé de Jeanne à Paul : l’effacement de Jeanne n’écarte que sa version, Paul reste à la décision humaine', function (string $porte, string $etat) {
    $jeanne = ddtDansLEtat($etat, ddtPersonne('Jeanne Exemple', DDT_ELLE, DDT_TEL));
    $carnet = json_decode(ddtLigne($jeanne)->charge, true)['carnet_ref'];
    $paul = ddtRecevoir($carnet, ddtPersonne('Paul Voisin', DDT_AUTRE, DDT_TEL_AUTRE));
    expect($paul->statut)->toBeIn(['a_valider', 'a_arbitrer']);
    expect(ddtCopie($porte, DDT_ELLE)['a_verifier'])->toBe(1);

    ddtEffacer($porte, DDT_ELLE);
    expect(ddtLigne((int) $paul->id))->toEqual($paul);
    // Jeanne, retransmise dans ce carnet sous une autre adresse : refusée, sans rien fermer ni vider pour Paul.
    expect(ddtRecevoir($carnet, ddtPersonne('Jeanne Exemple', DDT_CORRIGEE), 1768903200002)->statut)->toBe('opposee');
    expect(ddtLigne((int) $paul->id)->charge)->toBe($paul->charge)->and(ddtLigne((int) $paul->id)->statut)->toBe($paul->statut);

    $entreprise = DB::table('companies')->value('id');
    $choix = ['creer_nouvelle' => true] + ($entreprise === null ? [] : ['entreprise_id' => (int) $entreprise]);
    // Jamais en silence : l'écran le signale, et l'humain confirme que ce n'est pas elle.
    expect(ddtAlerte((int) $paul->id))->toBe('effacement_dans_le_carnet')->and(ddtRefus(fn () => ddtValider((int) $paul->id, choix: $choix)))->toBe('effacement_dans_le_carnet')
        ->and(ddtLigne((int) $paul->id))->toEqual($paul);
    ddtValider((int) $paul->id, choix: $choix + ['confirme_autre_personne' => true]);
    $c = DB::table('contacts')->where('last_name', 'Voisin')->sole();
    expect([$c->email, $c->phone, $c->deleted_at])->toBe([DDT_AUTRE, DDT_TEL_AUTRE, null]);
})->with('ddt_portes')->with(['remplacee', 'refusee', 'validee']);

test('relevé deux fois : ce qui a été vu à elle le reste, même si le lien disparaît ; une adresse qui n’est plus rendue est à vérifier, jamais opposée', function () {
    $id = B::file($this->ws, [], ddtPersonne('Jeanne Exemple', DDT_ELLE, DDT_TEL));
    ddtValider($id, ['email' => DDT_CORRIGEE]);
    $fiche = (int) ddtLigne($id)->cible_contact_id;
    DB::table('contacts')->where('id', $fiche)->update(['email' => DDT_AUTRE]);
    $t = new TransmissionsDuDemandeur;
    $vu = $t->relever($this->ws, DDT_AUTRE);
    expect(array_column($vu['siennes'], 'id'))->toBe([$id])->and($vu['adresses'])->toEqualCanonicalizing([DDT_ELLE, DDT_CORRIGEE])->and($vu['douteuses'])->toBe([]);

    DB::table('contacts')->where('id', $fiche)->update(['email' => 'ailleurs@example.test']);
    $relu = $t->relever($this->ws, DDT_AUTRE);
    expect((new TransmissionsDuDemandeur)->relever($this->ws, DDT_AUTRE)['siennes'])->toBe([])
        ->and(array_column($relu['siennes'], 'id'))->toBe([$id])->and($relu['fiches'])->toBe([$fiche])->and($relu['telephones'])->toBe($vu['telephones'])->and($relu['noms'])->toBe($vu['noms'])
        ->and($relu['adresses'])->toBe([])->and($relu['douteuses'])->toEqualCanonicalizing([DDT_ELLE, DDT_CORRIGEE])->and($t->releves())->toBe([$this->ws => $relu]);
});

test('une vraie opposition ferme toujours tout le carnet, même à côté d’un effacement, et ne vide rien', function () {
    $jeanne = B::file($this->ws, [], ddtPersonne('Jeanne Exemple', DDT_ELLE));
    $carnet = json_decode(ddtLigne($jeanne)->charge, true)['carnet_ref'];
    $paul = ddtRecevoir($carnet, ddtPersonne('Paul Voisin', DDT_AUTRE));
    ddtEffacer('console', DDT_ELLE);
    ddtConsole('opposition', DDT_AUTRE);
    expect(ddtRecevoir($carnet, ddtPersonne('Paul Voisin', DDT_AUTRE), 1768903200002)->statut)->toBe('opposee')
        ->and(ddtLigne((int) $paul->id)->statut)->toBe('opposee')->and(ddtLigne((int) $paul->id)->charge)->toBe($paul->charge)
        ->and(app(ReseauEnrichissementIngest::class)->carnetOppose($this->ws, $carnet))->toBeTrue();
});

test('opposition : l’adresse corrigée portée dans un AUTRE espace par quelqu’un d’autre n’est pas opposée, elle est comptée sans dire où', function (string $ou, bool $opposee) {
    ddtValider(B::file($this->ws, [], ddtPersonne('Jeanne Exemple', DDT_ELLE)), ['email' => DDT_CORRIGEE]);
    $ailleurs = B::espace();
    if ($ou === 'candidat du vivier') {
        $vivier = (string) (DB::table('workspaces')->where('slug', Taxonomy::VIVIER_WORKSPACE_SLUG)->value('id') ?? Workspace::create(['id' => (string) Str::uuid(), 'slug' => Taxonomy::VIVIER_WORKSPACE_SLUG, 'name' => 'V', 'settings' => []])->id);
        B::dans($vivier, fn () => DB::table('candidates')->insert(['workspace_id' => $vivier, 'first_name' => 'Paul', 'last_name' => 'Voisin', 'email' => DDT_CORRIGEE, 'relation_type' => 'candidat_commercial', 'lifecycle_stage' => 'nouveau', 'created_at' => now(), 'updated_at' => now()]));
    } elseif ($ou === 'ligne personnes') {
        B::dans($ailleurs, fn () => DB::table('personnes')->insert(['workspace_id' => $ailleurs, 'person_key' => CleDePersonne::pour(DDT_CORRIGEE), 'email' => DDT_CORRIGEE, 'email_hash' => ListeSuppression::empreinte(DDT_CORRIGEE), 'first_name' => 'Paul', 'last_name' => 'Voisin',
            'premiere_source' => 'test', 'premiere_source_at' => now(), 'derniere_interaction_at' => now(), 'legal_basis' => 'consent']));
    } elseif ($ou === 'transmission') {
        B::file($ailleurs, [], ddtPersonne('Paul Voisin', DDT_CORRIGEE));
    } else {
        B::contact($ailleurs, B::fiche($ailleurs), ['first_name' => $opposee ? 'Jeanne' : 'Paul', 'last_name' => $opposee ? 'Exemple' : 'Voisin', 'email' => DDT_CORRIGEE]);
    }
    $r = ddtConsole('opposition', DDT_ELLE);
    expect(DB::table('opt_out')->where('email_hash', ListeSuppression::empreinte(DDT_CORRIGEE))->exists())->toBe($opposee)
        ->and($r['result']['adresses_liees'])->toBe($opposee ? 1 : 0)->and($r['result']['transmissions_a_verifier'])->toBe($opposee ? 0 : 1)
        ->and(json_encode($r))->not->toContain($ailleurs)->not->toContain('Voisin')->not->toContain(DDT_CORRIGEE);
})->with(['contact' => ['contact', false], 'ligne personnes' => ['ligne personnes', false], 'transmission' => ['transmission', false], 'candidat du vivier' => ['candidat du vivier', false], 'la même personne' => ['contact', true]]);

// ── L'opposition (art. 21) à une adresse que seule une transmission relie à la fiche ─────

test('opposition après un rebond : la fiche sans adresse refuse les appels, son portable est opposé', function (bool $creation) {
    DB::table('email_suppressions')->insert(['scope' => 'business', 'email_hash' => ListeSuppression::empreinte(DDT_ELLE), 'reason' => ListeSuppression::REBOND_DUR, 'source' => 'test', 'occurrences' => 1]);
    $entreprise = B::fiche($this->ws);
    $fiche = $creation ? null : B::contact($this->ws, $entreprise);
    $id = B::file($this->ws, ['candidats' => $creation ? B::candidats($entreprise) : B::candidats($entreprise, $fiche)], ddtPersonne('Jeanne Exemple', DDT_ELLE, '+33600000010'));
    ddtValider($id, choix: ['entreprise_id' => $entreprise] + ($creation ? ['creer_nouvelle' => true] : ['contact_id' => $fiche]));
    $collegue = B::contact($this->ws, $entreprise, ['first_name' => 'Paul', 'last_name' => 'Voisin', 'email' => DDT_AUTRE, 'phone' => '+33600000011']);
    $c = DB::table('contacts')->where('last_name', 'Exemple')->sole();
    expect([$c->email, $c->phone])->toBe([null, '+33600000010']);

    $r = ddtConsole('opposition', DDT_ELLE);
    expect(json_decode((string) DB::table('contacts')->where('id', $c->id)->value('metadata'), true))->toHaveKey('telephone_ecarte_le')
        ->and(DB::table('opt_out')->whereNotNull('phone')->distinct()->pluck('phone')->all())->toBe(['+33600000010'])
        ->and(B::lire($this->ws, 'contacts', ['id' => $collegue])->metadata)->not->toContain('telephone_ecarte_le')->and(json_encode($r['result']))->not->toContain('@');
})->with(['fiche créée' => true, 'fiche complétée' => false]);

test('opposition après un rebond, numéro que la file donne aussi à un autre : la fiche refuse les appels, le numéro n’est pas opposé', function () {
    DB::table('email_suppressions')->insert(['scope' => 'business', 'email_hash' => ListeSuppression::empreinte(DDT_ELLE), 'reason' => ListeSuppression::REBOND_DUR, 'source' => 'test', 'occurrences' => 1]);
    ddtValider(B::file($this->ws, [], ddtPersonne('Jeanne Exemple', DDT_ELLE, '+33600000010')));
    B::file($this->ws, [], ddtPersonne('Paul Voisin', DDT_AUTRE, '+33600000010'));
    ddtConsole('opposition', DDT_ELLE);
    expect((string) DB::table('contacts')->sole()->metadata)->toContain('telephone_ecarte_le')->and(DB::table('opt_out')->whereNotNull('phone')->count())->toBe(0);
});

test('opposition à l’ancienne adresse d’une transmission corrigée : l’adresse corrigée est opposée aussi, sauf si un autre la porte', function (bool $creation, string $cas) {
    $entreprise = B::fiche($this->ws);
    $fiche = $creation ? null : B::contact($this->ws, $entreprise);
    $id = B::file($this->ws, ['candidats' => $creation ? B::candidats($entreprise) : B::candidats($entreprise, $fiche)], ddtPersonne('Jeanne Exemple', DDT_ELLE, '+33600000010'));
    ddtValider(
        $id,
        $cas === 'nom et adresse' ? ['prenom' => 'Paul', 'nom' => 'Voisin', 'email' => DDT_CORRIGEE] : ['email' => DDT_CORRIGEE],
        ['entreprise_id' => $entreprise] + ($creation ? ['creer_nouvelle' => true] : ['contact_id' => $fiche]),
    );
    $cas === 'partagée' && B::contact($this->ws, B::fiche($this->ws, ['siren' => '732829320', 'denomination' => 'Ailleurs']), ['first_name' => 'Paul', 'last_name' => 'Voisin', 'email' => DDT_CORRIGEE]);
    $r = ddtConsole('opposition', DDT_ELLE)['result'];
    $opposee = DB::table('opt_out')->where('scope', 'business')->where('email_hash', ListeSuppression::empreinte(DDT_CORRIGEE))->exists();
    expect($opposee)->toBe($cas === 'seule')->and($r['adresses_liees'])->toBe($cas === 'seule' ? 1 : 0)->and($r['transmissions_a_verifier'])->toBe($cas === 'seule' ? 0 : 1);
    if ($cas === 'nom et adresse') { // la fiche est peut-être celle d'un autre : pas touchée
        expect((string) DB::table('contacts')->value('metadata'))->not->toContain('telephone_ecarte_le');
    }
})->with(['fiche créée' => true, 'fiche complétée' => false])->with(['seule', 'partagée', 'nom et adresse']);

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
