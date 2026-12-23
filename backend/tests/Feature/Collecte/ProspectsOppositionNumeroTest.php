<?php

use App\Crm\Campagnes\Segments;
use App\Crm\Collecte\DecisionRefusee;
use App\Crm\Collecte\IngestionCommerciauxCollectes;
use App\Crm\Collecte\OppositionParCanal;
use App\Crm\Collecte\PropositionsCommerciaux;
use App\Crm\ProvenanceTiers\EmpreinteTelephone;
use App\Crm\Scraping\ScrapedRecordIngestService;
use App\Http\Controllers\Api\ProspectsApporteursController;
use App\Http\Controllers\Api\ProspectsPropositionsController;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Audit\AuditHashChain;
use App\Services\Dedup\DeduplicationService;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/*
 * V2-04 — une opposition gagne toujours : quelle que soit l'écriture du numéro (outre-mer compris) et sa portée, et même posée pendant ou
 * après une fusion ou une correction. Numéros et noms inventés.
 */
uses(TestCase::class, RefreshDatabase::class);

const PON_CLE = 'cle-fictive-de-test-0123456789-abcdef';

const PON_LIBRE = '+33612345678';

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    config()->set('crm.provenance_tiers.cle_empreinte_telephone', PON_CLE);
});

/** Chaque numéro de fiche, avec toutes les écritures sous lesquelles son refus a pu être rangé. */
dataset('refus', function () {
    foreach (['262' => '692123456', '590' => '690123456', '594' => '694123456', '596' => '696123456'] as $indicatif => $reste) {
        foreach (["0{$reste}", "+33{$reste}", "0033{$reste}", "+{$indicatif}{$reste}", "00{$indicatif}{$reste}"] as $ecriture) {
            yield "+{$indicatif} refusé en {$ecriture}" => ["+{$indicatif}{$reste}", $ecriture];
        }
    }
});

/** @return array{0: string, 1: string} [espace, site], compte administrateur connecté */
function ponEspace(): array
{
    $e = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'pon-' . Str::random(8), 'name' => 'Pon'])->id;
    $site = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $site, 'workspace_id' => $e, 'domaine' => 's-' . Str::lower(Str::random(8)) . '.exemple.test']);
    $u = User::create([
        'id' => (string) Str::uuid(), 'email' => 'u-' . Str::random(8) . '@exemple.test', 'name' => 'Compte test',
        'password_hash' => password_hash('MotDePasseDeTest2026!', PASSWORD_BCRYPT, ['cost' => 4]),
        'current_workspace_id' => $e, 'first_login_completed_at' => now(),
    ]);
    DB::table('user_workspaces')->insert(['user_id' => $u->id, 'workspace_id' => $e, 'role_slug' => 'admin']);
    setPermissionsTeamId($e);
    $u->assignRole('admin');
    Sanctum::actingAs($u);

    return [$e, $site];
}

/** Deux homonymes (une question de fusion), ou la même page vue avec deux numéros (un désaccord). @return list<string> fiches, dans l'ordre des pages */
function ponRecevoir(string $e, string $site, array ...$lignes): array
{
    (new IngestionCommerciauxCollectes)->recevoir($e, $site, array_map(fn (array $l): array => ['url' => "https://exemple.test/{$l[0]}", 'telephone' => $l[1], 'nom' => 'Agent Fictif', 'code_postal' => '38000'], $lignes));

    return DB::table('commerciaux_collectes')->where('workspace_id', $e)->orderBy('url')->pluck('id')->map(fn ($i) => (string) $i)->all();
}

function ponRefuser(?string $phone, string $portee = 'business', ?string $hash = null): void
{
    DB::table('opt_out')->insert(['phone' => $phone, 'phone_hash' => $hash, 'scope' => $portee, 'source' => 'test', 'created_at' => now()]);
}

function ponDecider($test, string $choix, array $plus = [])
{
    $p = $test->getJson('/api/v1/prospects-apporteurs/propositions')->assertOk()->json('data.0');

    return $test->postJson("/api/v1/prospects-apporteurs/propositions/{$p['id']}/decision", $plus + ['choix' => $choix, 'empreinte' => $p['empreinte']]);
}

/** Fermée partout où on lit : l'écran, et le contrôle fait au moment de contacter (segments). */
function ponAttendreFermee($test, string $e, string $fiche): void
{
    expect($test->getJson("/api/v1/prospects-apporteurs/{$fiche}")->assertOk()->json('data.oppositions'))->toBe(['appel', 'sms'])
        ->and(Segments::contactsEligibles($e, 'appel', [$fiche]))->toBe([])
        ->and(Segments::contactsEligibles($e, 'sms', [$fiche]))->toBe([]);
}

test('fusion : le refus du doublon ferme la fiche gardée', function (string $numero, string $ecriture) {
    [$e, $site] = ponEspace();
    [$a, $b] = ponRecevoir($e, $site, ['a', PON_LIBRE], ['b', $numero]);
    ponRefuser($ecriture);
    ponDecider($this, 'fusionner', ['principale' => $a])->assertOk();
    ponAttendreFermee($this, $e, $a);
    expect(DB::table('commerciaux_collectes_oppositions_canaux')->where('commercial_id', $a)->count())->toBe(2);
})->with('refus');

test('remplacer un numéro refusé : le nouveau reste fermé', function (string $numero, string $ecriture) {
    [$e, $site] = ponEspace();
    [$f] = ponRecevoir($e, $site, ['a', $numero], ['a', PON_LIBRE]);
    ponRefuser($ecriture);
    ponDecider($this, 'remplacer')->assertOk();
    ponAttendreFermee($this, $e, $f);
})->with('refus');

test('remplacer VERS un numéro refusé : 409, rien ne change', function (string $numero, string $ecriture) {
    [$e, $site] = ponEspace();
    [$f] = ponRecevoir($e, $site, ['a', PON_LIBRE], ['a', $numero]);
    ponRefuser($ecriture);
    ponDecider($this, 'remplacer')->assertStatus(409);
    expect(DB::table('commerciaux_collectes')->where('id', $f)->value('telephone'))->toBe(PON_LIBRE);
})->with('refus');

test('corriger DEPUIS un numéro refusé : la fiche reste fermée', function (string $numero, string $ecriture) {
    [$e, $site] = ponEspace();
    [$f] = ponRecevoir($e, $site, ['a', $numero]);
    ponRefuser($ecriture);
    $this->putJson("/api/v1/prospects-apporteurs/{$f}", ['telephone' => PON_LIBRE])->assertOk();
    ponAttendreFermee($this, $e, $f);
})->with('refus');

test('corriger VERS un numéro refusé : la fiche se ferme', function (string $numero, string $ecriture) {
    [$e, $site] = ponEspace();
    [$f] = ponRecevoir($e, $site, ['a', PON_LIBRE]);
    ponRefuser($ecriture);
    $this->putJson("/api/v1/prospects-apporteurs/{$f}", ['telephone' => $numero])->assertOk();
    ponAttendreFermee($this, $e, $f);
})->with('refus');

test('un refus ferme quelle que soit sa portée, en clair ou en empreinte', function (string $portee, bool $clair) {
    [$e, $site] = ponEspace();
    [$f] = ponRecevoir($e, $site, ['a', '+262692123456']);
    $clair ? ponRefuser('0692123456', $portee) : ponRefuser(null, $portee, EmpreinteTelephone::de('00262692123456'));
    ponAttendreFermee($this, $e, $f);
})->with(['business', 'vivier'])->with([true, false]);

test('un refus arrivé APRÈS la correction, sur l\'ancien numéro, ferme la fiche', function () {
    [$e, $site] = ponEspace();
    [$f] = ponRecevoir($e, $site, ['a', '+262692123456']);
    $this->putJson("/api/v1/prospects-apporteurs/{$f}", ['telephone' => PON_LIBRE])->assertOk();
    expect($this->getJson("/api/v1/prospects-apporteurs/{$f}")->json('data.oppositions'))->toBe([]);
    ponRefuser('0692123456');
    ponAttendreFermee($this, $e, $f);
});

test('un refus arrivé APRÈS la fusion, sur le numéro (actuel ou ancien) d\'une fiche rattachée, même de proche en proche, ferme la fiche gardée', function (string $refuse) {
    [$e, $site] = ponEspace();
    [$a, $b, $c] = ponRecevoir($e, $site, ['a', PON_LIBRE], ['b', '+590690123456'], ['c', '+594694123456']);
    $this->putJson("/api/v1/prospects-apporteurs/{$c}", ['telephone' => '+596696123456'])->assertOk();
    $this->postJson("/api/v1/prospects-apporteurs/{$c}/rattacher", ['vers' => $b])->assertOk();
    $this->postJson("/api/v1/prospects-apporteurs/{$b}/rattacher", ['vers' => $a])->assertOk();
    expect($this->getJson("/api/v1/prospects-apporteurs/{$a}")->json('data.oppositions'))->toBe([]);
    ponRefuser($refuse);
    ponAttendreFermee($this, $e, $a);
})->with(['0690123456', '0694123456', '0696123456']);

test('une opposition demandée sur une fiche déjà rattachée est posée sur la fiche gardée', function () {
    [$e, $site] = ponEspace();
    [$a, $b] = ponRecevoir($e, $site, ['a', PON_LIBRE], ['b', '+33687654321']);
    $this->postJson("/api/v1/prospects-apporteurs/{$b}/rattacher", ['vers' => $a])->assertOk();
    $this->postJson("/api/v1/prospects-apporteurs/{$b}/opposition", ['canal' => 'appel'])->assertOk()->assertJsonPath('data', ['id' => $a, 'oppositions' => ['appel']]);
    expect($this->getJson("/api/v1/prospects-apporteurs/{$a}")->json('data.oppositions'))->toBe(['appel']);
});

test('une opposition restée sur la fiche rattachée (canal, ou fiche opposée en entier) ferme aussi la fiche gardée', function () {
    [$e, $site] = ponEspace();
    [$a, $b] = ponRecevoir($e, $site, ['a', PON_LIBRE], ['b', '+33687654321']);
    $this->postJson("/api/v1/prospects-apporteurs/{$b}/rattacher", ['vers' => $a])->assertOk();
    (new OppositionParCanal)->enregistrer($e, $b, 'sms', 'test');
    expect($this->getJson("/api/v1/prospects-apporteurs/{$a}")->json('data.oppositions'))->toBe(['sms'])
        ->and(Segments::contactsEligibles($e, 'sms', [$a]))->toBe([])->and(Segments::contactsEligibles($e, 'appel', [$a]))->toBe([$a]);
    DB::statement('ALTER TABLE commerciaux_collectes DISABLE TRIGGER USER');
    DB::table('commerciaux_collectes')->where('id', $b)->update(['oppose_le' => now()]);
    DB::statement('ALTER TABLE commerciaux_collectes ENABLE TRIGGER USER');
    expect($this->getJson("/api/v1/prospects-apporteurs/{$a}")->json('data.oppositions'))->toBe(['appel', 'email', 'sms']);
});

test('les numéros d\'un autre espace ne ferment rien ici', function () {
    [$e2] = $autre = ponEspace();
    ponRecevoir($e2, $autre[1], ['a', PON_LIBRE]);
    (new OppositionParCanal)->inscrireTelephone($e2, PON_LIBRE, 'test', 'test');
    [$e, $site] = ponEspace();
    [$f] = ponRecevoir($e, $site, ['a', PON_LIBRE]);
    expect($this->getJson("/api/v1/prospects-apporteurs/{$f}")->json('data.oppositions'))->toBe([])
        ->and(Segments::contactsEligibles($e, 'sms', [$f]))->toBe([$f]);
});

test('remplacer sans clé d\'empreinte : 503, rien n\'est écrit ; la fiche se lit, appel et SMS fermés', function () {
    [$e, $site] = ponEspace();
    [$f] = ponRecevoir($e, $site, ['a', PON_LIBRE], ['a', '+33687654321']);
    config()->set('crm.provenance_tiers.cle_empreinte_telephone', null);
    ponDecider($this, 'remplacer')->assertStatus(503);
    expect(DB::table('commerciaux_collectes')->where('id', $f)->value('telephone'))->toBe(PON_LIBRE)
        ->and(DB::table('commerciaux_collectes_historique')->count())->toBe(0)
        ->and(DB::table('commerciaux_collectes_oppositions_canaux')->count())->toBe(0)
        ->and(DB::table('commerciaux_collectes_propositions')->value('statut'))->toBe('en_attente')
        ->and(DB::table('audit_logs')->where('event_type', 'PROSPECT_PROPOSITION_DECIDEE')->count())->toBe(0);
    expect($this->getJson("/api/v1/prospects-apporteurs/{$f}")->json('data.oppositions'))->toBe(['appel', 'sms']);
});

test('sans clé d\'empreinte, une fiche sans numéro mais qui en tient un d\'une fiche rattachée est montrée fermée, jamais en erreur', function () {
    [$e, $site] = ponEspace();
    [$a, $b] = ponRecevoir($e, $site, ['a', null], ['b', '+33687654321']);
    $this->postJson("/api/v1/prospects-apporteurs/{$b}/rattacher", ['vers' => $a])->assertOk();
    config()->set('crm.provenance_tiers.cle_empreinte_telephone', null);
    expect($this->getJson("/api/v1/prospects-apporteurs/{$a}")->assertOk()->json('data.oppositions'))->toBe(['appel', 'sms']);
});

test('collecte : un numéro au registre de l\'espace, ou refusé sous une écriture d\'outre-mer, n\'est pas gardé', function () {
    [$e, $site] = ponEspace();
    (new OppositionParCanal)->inscrireTelephone($e, '0692123456', 'test', 'test');
    ponRefuser('+596697123456'); // préfixe que la forme internationale range en +33
    ponRecevoir($e, $site, ['a', '+262692123456'], ['b', '0697123456']);
    expect(DB::table('commerciaux_collectes')->pluck('telephone')->all())->toBe([null, null]);
});

test('collecte : le numéro d\'une fiche opposée ne recrée pas de fiche, même s\'il est aussi dans opt_out', function () {
    [$e, $site] = ponEspace();
    [$f] = ponRecevoir($e, $site, ['a', '+262692123456']);
    DB::table('commerciaux_collectes')->where('id', $f)->update(['oppose_le' => now()]);
    ponRefuser('0692123456');
    ponRecevoir($e, $site, ['b', '0692123456']);
    expect(DB::table('commerciaux_collectes')->count())->toBe(1);
});

test('les autres contrôles d\'opposition du CRM reconnaissent aussi l\'outre-mer', function (string $numero, string $ecriture) {
    ponRefuser($ecriture);
    expect(app(DeduplicationService::class)->isOptedOut(null, $numero))->toBeTrue()
        ->and(app(ScrapedRecordIngestService::class)->estOppose(null, $numero))->toBeTrue()
        ->and(app(DeduplicationService::class)->isOptedOut(null, PON_LIBRE))->toBeFalse();
})->with('refus');

test('opposition sans clé d\'empreinte : jamais refusée ; l\'anomalie est journalisée sans le numéro, l\'ancien numéro reste fermé', function () {
    [$e, $site] = ponEspace();
    [$f] = ponRecevoir($e, $site, ['a', '+33687654321']);
    $this->putJson("/api/v1/prospects-apporteurs/{$f}", ['telephone' => PON_LIBRE])->assertOk();
    config()->set('crm.provenance_tiers.cle_empreinte_telephone', null);
    $journal = Log::spy();
    $this->postJson("/api/v1/prospects-apporteurs/{$f}/opposition", ['canal' => 'appel'])->assertOk()->assertJsonPath('data.oppositions', ['appel', 'sms']);
    $journal->shouldHaveReceived('error')->withArgs(fn (string $m, array $c = []): bool => str_starts_with($m, 'prospects.opposition')
        && ! str_contains($m . json_encode($c), '87654321') && ! str_contains($m . json_encode($c), '12345678'))->once();
    config()->set('crm.provenance_tiers.cle_empreinte_telephone', PON_CLE);
    ponRecevoir($e, $site, ['z', '0687654321']);
    expect(DB::table('commerciaux_collectes')->where('telephone', '+33687654321')->count())->toBe(0);
});

test('les anciens numéros entrent au registre de l\'espace : à l\'opposition, et à la fusion avec une fiche déjà opposée', function () {
    [$e, $site] = ponEspace();
    [$a, $b] = ponRecevoir($e, $site, ['a', '+33687654321'], ['b', '+33687654322']);
    $inscrits = fn (): array => DB::table('envoi_oppositions_registre')->where('workspace_id', $e)->pluck('empreinte')->sort()->values()->all();
    $empreintes = fn (string ...$n): array => collect($n)->map(EmpreinteTelephone::de(...))->sort()->values()->all();
    $this->putJson("/api/v1/prospects-apporteurs/{$a}", ['telephone' => PON_LIBRE])->assertOk();
    $this->putJson("/api/v1/prospects-apporteurs/{$b}", ['telephone' => '+33687654323'])->assertOk();
    $this->postJson("/api/v1/prospects-apporteurs/{$a}/opposition", ['canal' => 'email'])->assertOk()->assertJsonPath('data.oppositions', ['email']);
    expect($inscrits())->toBe([]); // un refus d'e-mail ne dit rien du téléphone
    $this->postJson("/api/v1/prospects-apporteurs/{$a}/opposition", ['canal' => 'appel'])->assertOk();
    expect($inscrits())->toBe($empreintes('+33687654321'));
    $this->postJson("/api/v1/prospects-apporteurs/{$b}/rattacher", ['vers' => $a])->assertOk();
    expect($inscrits())->toBe($empreintes('+33687654321', '+33687654322'));
});

test('opposer rend tous les canaux fermés, comme la fiche, même demandée avec un identifiant en majuscules', function () {
    [$e, $site] = ponEspace();
    [$f] = ponRecevoir($e, $site, ['a', '+33687654321']);
    $this->putJson("/api/v1/prospects-apporteurs/{$f}", ['telephone' => PON_LIBRE])->assertOk();
    $rendus = $this->postJson('/api/v1/prospects-apporteurs/' . strtoupper($f) . '/opposition', ['canal' => 'appel'])->assertOk()->json('data.oppositions');
    expect($rendus)->toBe(['appel', 'sms']);
    ponAttendreFermee($this, $e, $f);
});

test('le numéro actuel d\'une fiche opposée, revu sous un autre indicatif, n\'ouvre pas de seconde fiche', function () {
    [$e, $site] = ponEspace();
    [$f] = ponRecevoir($e, $site, ['a', null]); // le « 0697 » national se range en +596 ou +33, pas en +262
    DB::table('commerciaux_collectes')->where('id', $f)->update(['telephone' => '+262697123456']);
    $this->postJson("/api/v1/prospects-apporteurs/{$f}/opposition", ['canal' => 'appel'])->assertOk()->assertJsonPath('data.oppositions', ['appel']);
    ponRecevoir($e, $site, ['z', '0697123456']);
    expect(DB::table('commerciaux_collectes')->whereNotNull('telephone')->pluck('id')->all())->toBe([$f]);
});

test('e-mail du doublon refusé dans une liste, avant ou après la fusion : la fiche gardée est fermée', function (bool $avant, bool $cle) {
    [$e, $site] = ponEspace();
    [$a, $b] = ponRecevoir($e, $site, ['a', null], ['b', null]);
    $adresses = [$a => 'gardee@exemple.test', $b => 'doublon@exemple.test'];
    foreach ($adresses as $id => $adresse) {
        DB::table('commerciaux_collectes')->where('id', $id)->update(['email_empreinte' => ListeSuppression::empreinte($adresse)]);
    }
    config()->set('crm.provenance_tiers.cle_empreinte_telephone', $cle ? PON_CLE : null);
    $refuser = fn () => ListeSuppression::inscrire('doublon@exemple.test', ListeSuppression::MANUEL, 'test');
    $avant ? $refuser() : null;
    $this->postJson("/api/v1/prospects-apporteurs/{$b}/rattacher", ['vers' => $a])->assertOk();
    if (! $avant) {
        expect(Segments::contactsEligibles($e, 'email', [$a]))->toBe([$a]);
        $refuser();
    }
    expect($this->getJson("/api/v1/prospects-apporteurs/{$a}")->assertOk()->json('data.oppositions'))->toBe(['email'])
        ->and(Segments::contactsEligibles($e, 'email', [$a]))->toBe([])
        ->and(DB::table('commerciaux_collectes_oppositions_canaux')->where('commercial_id', $a)->pluck('canal')->all())->toBe($avant ? ['email'] : []);
})->with([true, false])->with([true, false]);

test('export : une colonne « Oppositions » dit la même chose que chaque fiche, avec ou sans clé d\'empreinte', function () {
    [$e, $site] = ponEspace();
    [$a, $b, $c] = ponRecevoir($e, $site, ['a', PON_LIBRE], ['b', '+262692123456'], ['c', '+33687654321']);
    $this->postJson("/api/v1/prospects-apporteurs/{$a}/opposition", ['canal' => 'sms'])->assertOk();
    ponRefuser('0692123456');
    foreach ([PON_CLE, null] as $cle) {
        config()->set('crm.provenance_tiers.cle_empreinte_telephone', $cle);
        $lignes = array_map(str_getcsv(...), explode("\n", trim($this->get('/api/v1/prospects-apporteurs/export')->assertOk()->streamedContent())));
        $colonne = array_search('Oppositions', $lignes[0], true);
        expect($colonne)->toBeInt();
        $lues = array_column(array_slice($lignes, 1), $colonne, 5); // par page
        foreach (['a' => $a, 'b' => $b, 'c' => $c] as $page => $id) {
            expect($lues["https://exemple.test/{$page}"])->toBe(implode(', ', $this->getJson("/api/v1/prospects-apporteurs/{$id}")->json('data.oppositions')));
        }
        expect($lues['https://exemple.test/a'])->toBe($cle === null ? 'appel, sms' : 'sms')->and($lues['https://exemple.test/c'])->toBe($cle === null ? 'appel, sms' : '');
    }
});

// ── Numéro vu sur la page de la personne, mais seulement PROPOSÉ (jamais retenu sur sa fiche) ────────────────────────

/** Fiches joignables sur ce numéro, par appel ou par SMS. @return list<string> */
function ponJoignables(string $e, string $numero): array
{
    $ids = DB::table('commerciaux_collectes')->where('workspace_id', $e)->where('telephone', $numero)->pluck('id')->map(fn ($i) => (string) $i)->all();

    return [...Segments::contactsEligibles($e, 'appel', $ids), ...Segments::contactsEligibles($e, 'sms', $ids)];
}

dataset('proposes', ['mobile' => ['+33687654321', '0687654321'], 'fixe' => ['+33412345678', '04 12 34 56 78'], 'mobile d\'outre-mer' => ['+262692123456', '0692123456']]);

test('un numéro seulement proposé d\'une personne opposée n\'est joignable nulle part, quel que soit l\'ordre', function (array $gestes, string $canal, string $numero, string $national) {
    [$e, $site] = ponEspace();
    [$a, $b] = ponRecevoir($e, $site, ['a', PON_LIBRE], ['b', '+33612345679']);
    foreach ($gestes as $geste) {
        match ($geste) {
            'proposer' => ponRecevoir($e, $site, ['a', $numero]),
            'proposer sur le doublon' => ponRecevoir($e, $site, ['b', $numero]),
            'opposer' => $this->postJson("/api/v1/prospects-apporteurs/{$a}/opposition", ['canal' => $canal])->assertOk(),
            'opposer le doublon' => $this->postJson("/api/v1/prospects-apporteurs/{$b}/opposition", ['canal' => $canal])->assertOk(),
            'rattacher' => $this->postJson("/api/v1/prospects-apporteurs/{$b}/rattacher", ['vers' => $a])->assertOk(),
            'garder' => ponTrancher($this, $a, 'garder')->assertOk(),
            'revoir ailleurs' => ponRecevoir($e, $site, ['z', $national]),
        };
    }
    expect(DB::table('commerciaux_collectes_valeurs')->where('valeur', $numero)->whereIn('commercial_id', [$a, $b])->exists())->toBeTrue()
        ->and(DB::table('commerciaux_collectes')->whereIn('id', [$a, $b])->where('telephone', $numero)->exists())->toBeFalse()
        ->and(DB::table('commerciaux_collectes')->where('url', 'https://exemple.test/z')->exists())->toBeTrue()
        ->and(ponJoignables($e, $numero))->toBe([]);
})->with([
    'proposé, opposé, revu' => [['proposer', 'opposer', 'revoir ailleurs']],
    'opposé, proposé, revu' => [['opposer', 'proposer', 'revoir ailleurs']],
    'revu, proposé, opposé' => [['revoir ailleurs', 'proposer', 'opposer']],
    'opposé, revu, proposé' => [['opposer', 'revoir ailleurs', 'proposer']],
    'écarté par Garder, puis opposé' => [['proposer', 'garder', 'opposer', 'revoir ailleurs']],
    'opposé, puis écarté par Garder' => [['proposer', 'opposer', 'garder', 'revoir ailleurs']],
    'proposé sur une fiche rattachée' => [['proposer sur le doublon', 'rattacher', 'opposer', 'revoir ailleurs']],
    'rattachée après l\'opposition' => [['opposer', 'proposer sur le doublon', 'rattacher', 'revoir ailleurs']],
    'opposition demandée sur la fiche rattachée' => [['proposer', 'opposer le doublon', 'rattacher', 'revoir ailleurs']],
])->with(['appel', 'sms'])->with('proposes');

/** Tranche le désaccord de téléphone de cette fiche. */
function ponTrancher($test, string $fiche, string $choix)
{
    $p = collect($test->getJson("/api/v1/prospects-apporteurs/propositions?prospect={$fiche}")->assertOk()->json('data'))->firstWhere('champ', 'telephone');

    return $test->postJson("/api/v1/prospects-apporteurs/propositions/{$p['id']}/decision", ['choix' => $choix, 'empreinte' => $p['empreinte']]);
}

test('« Remplacer » après l\'opposition reste possible sur la même fiche, qui reste fermée', function (string $canal, string $numero, string $national) {
    [$e, $site] = ponEspace();
    [$a] = ponRecevoir($e, $site, ['a', PON_LIBRE], ['a', $numero]);
    $this->postJson("/api/v1/prospects-apporteurs/{$a}/opposition", ['canal' => $canal])->assertOk();
    ponTrancher($this, $a, 'remplacer')->assertOk();
    expect(DB::table('commerciaux_collectes')->where('id', $a)->value('telephone'))->toBe($numero);
    ponAttendreFermee($this, $e, $a);
    ponRecevoir($e, $site, ['y', $national], ['z', PON_LIBRE]); // les deux numéros, sur d'autres pages
    expect([...ponJoignables($e, $numero), ...ponJoignables($e, PON_LIBRE)])->toBe([]);
    ponAttendreFermee($this, $e, $a);
})->with(['appel', 'sms'])->with('proposes');

test('« Remplacer » vers un numéro proposé d\'une AUTRE personne opposée : 409, rien ne change', function (bool $rattachee) {
    [$e, $site] = ponEspace();
    [$a, $b, $c] = ponRecevoir($e, $site, ['a', PON_LIBRE], ['b', '+33612345679'], ['c', '+33612345670'], ['a', '+33687654321'], ['b', '+33687654321']);
    if ($rattachee) {
        $this->postJson("/api/v1/prospects-apporteurs/{$b}/rattacher", ['vers' => $c])->assertOk();
    }
    $this->postJson("/api/v1/prospects-apporteurs/{$b}/opposition", ['canal' => 'appel'])->assertOk();
    ponTrancher($this, $a, 'remplacer')->assertStatus(409);
    expect(DB::table('commerciaux_collectes')->where('id', $a)->value('telephone'))->toBe(PON_LIBRE);
})->with([true, false]);

test('un numéro proposé que porte une fiche rattachée à la même personne n\'ajoute aucun canal fermé', function () {
    [$e, $site] = ponEspace();
    [$a, $b] = ponRecevoir($e, $site, ['a', PON_LIBRE], ['b', '+33687654321'], ['a', '+33687654321']);
    $this->postJson("/api/v1/prospects-apporteurs/{$b}/rattacher", ['vers' => $a])->assertOk();
    $this->postJson("/api/v1/prospects-apporteurs/{$a}/opposition", ['canal' => 'sms'])->assertOk()->assertJsonPath('data.oppositions', ['sms']);
    expect(Segments::contactsEligibles($e, 'appel', [$a]))->toBe([$a]);
});

test('témoins : sans opposition téléphonique, ou dans un autre espace, un numéro proposé reste libre ; le numéro actuel garde ses canaux', function () {
    [$e2, $site2] = ponEspace();
    [$autre] = ponRecevoir($e2, $site2, ['a', PON_LIBRE], ['a', '+33687654321']);
    $this->postJson("/api/v1/prospects-apporteurs/{$autre}/opposition", ['canal' => 'appel'])->assertOk();
    [$e, $site] = ponEspace();
    [$a] = ponRecevoir($e, $site, ['a', PON_LIBRE], ['a', '+33687654321']);
    $this->postJson("/api/v1/prospects-apporteurs/{$a}/opposition", ['canal' => 'email'])->assertOk();
    ponRecevoir($e, $site, ['z', '0687654321']);
    expect(ponJoignables($e, '+33687654321'))->toHaveCount(2)
        ->and($this->postJson("/api/v1/prospects-apporteurs/{$a}/opposition", ['canal' => 'sms'])->assertOk()->json('data.oppositions'))->toBe(['email', 'sms'])
        ->and(Segments::contactsEligibles($e, 'appel', [$a]))->toBe([$a])
        ->and(ponJoignables($e, '+33687654321'))->toBe([]);
});

// ── Deux connexions réelles, sous le rôle applicatif ────────────────────────

/** Données VALIDÉES par le propriétaire (les autres processus ne voient pas la transaction du test). @return array{0: string, 1: list<string>} */
function ponValider(?string $numeroB): array
{
    $o = DB::connection('pgsql_owner');
    [$e, $site, $a, $b] = array_map(fn () => (string) Str::uuid(), range(1, 4));
    $o->table('workspaces')->insert(['id' => $e, 'slug' => 'pon-' . substr($e, 0, 8), 'name' => 'Pon', 'created_at' => now(), 'updated_at' => now()]);
    $o->table('collecte_sites')->insert(['id' => $site, 'workspace_id' => $e, 'domaine' => 's-' . substr($e, 0, 8) . '.exemple.test']);
    foreach ([$a => PON_LIBRE, $b => $numeroB] as $id => $tel) {
        $o->table('commerciaux_collectes')->insert(['id' => $id, 'workspace_id' => $e, 'site_id' => $site, 'url' => "https://exemple.test/{$id}", 'moteur' => 'http', 'telephone' => $tel]);
    }

    return [$e, [$a, $b]];
}

/** Retire les seules lignes d'essai de cet espace (base jetable) : les gardes « ajout seul » sont levées pour cette transaction. */
function ponNettoyer(string $e): void
{
    $o = DB::connection('pgsql_owner');
    $o->transaction(function () use ($o, $e): void {
        $o->statement("SET LOCAL session_replication_role = 'replica'");
        foreach (['propositions', 'valeurs', 'historique', 'oppositions_canaux', 'oppositions', 'sources'] as $t) {
            $o->table("commerciaux_collectes_{$t}")->where('workspace_id', $e)->delete();
        }
        foreach (['commerciaux_collectes', 'collecte_sites'] as $t) {
            $o->table($t)->where('workspace_id', $e)->delete();
        }
        $o->table('workspaces')->where('id', $e)->delete();
    });
}

/** @return array{0: resource, 1: array<int, resource>} */
function ponOuvrier(array $ordre): array
{
    $p = proc_open(
        [PHP_BINARY, base_path('tests/Support/ouvrier_prospects.php'), json_encode($ordre + ['cle' => PON_CLE], JSON_THROW_ON_ERROR)],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $tubes,
        base_path(),
        array_merge(getenv(), ['APP_ENV' => 'testing']),
    );
    expect(is_resource($p))->toBeTrue();

    return [$p, $tubes];
}

/** @param  array{0: resource, 1: array<int, resource>}  $ouvrier */
function ponResultat(array $ouvrier): string
{
    [$p, $tubes] = $ouvrier;
    $sortie = (string) stream_get_contents($tubes[1]);
    $erreur = (string) stream_get_contents($tubes[2]);
    expect(proc_close($p))->toBe(0, "ouvrier en échec : {$erreur} {$sortie}");
    $r = json_decode(trim($sortie), true);
    expect($r['role'])->toBe('axion_app');

    return $r['resultat'];
}

test('deux connexions sous axion_app : une opposition posée PENDANT la fusion ferme la fiche gardée', function () {
    $this->mock(AuditHashChain::class)->shouldReceive('record')->andReturn(1); // chaîne partagée entre sessions : rien d'écrit ici
    [$e, [$a, $b]] = ponValider('+33687654321');
    $avant = DB::getDefaultConnection();
    try {
        $signal = random_int(1_000_000, 2_000_000_000);
        $ouvrier = ponOuvrier(['geste' => 'rattacher', 'espace' => $e, 'doublon' => $b, 'principale' => $a, 'signal' => $signal, 'tenir_us' => 1_500_000]);
        for ($i = 0, $tient = false; $i < 400 && ! $tient; $i++) {
            usleep(25_000);
            $tient = DB::selectOne("SELECT count(*) AS n FROM pg_locks WHERE locktype = 'advisory' AND objid = ? AND granted", [$signal])->n > 0;
        }
        expect($tient)->toBeTrue('la fusion n\'est pas en cours');

        DB::setDefaultConnection('pgsql_app');
        $r = Request::create('/', 'POST', content: json_encode(['canal' => 'appel'], JSON_THROW_ON_ERROR), server: ['CONTENT_TYPE' => 'application/json']);
        $reponse = WorkspaceContext::run($e, fn () => app(ProspectsApporteursController::class)->opposer($r, $b));
        expect(ponResultat($ouvrier))->toBe('fait')->and($reponse->getStatusCode())->toBe(200)
            ->and(DB::selectOne('SELECT current_user AS r')->r)->toBe('axion_app');

        $poses = WorkspaceContext::run($e, fn () => DB::table('commerciaux_collectes_oppositions_canaux')->where('commercial_id', $a)->pluck('canal')->all());
        expect($poses)->toBe(['appel'])
            ->and(WorkspaceContext::run($e, fn () => Segments::contactsEligibles($e, 'appel', [$a])))->toBe([]);
    } finally {
        DB::setDefaultConnection($avant);
        DB::connection('pgsql_app')->disconnect();
        ponNettoyer($e);
    }
});

test('décisions simultanées sous axion_app : une seule réponse gagne, les autres sont refusées', function () {
    [$e, [$a]] = ponValider(null);
    $o = DB::connection('pgsql_owner');
    try {
        $source = (string) Str::uuid();
        $site = $o->table('collecte_sites')->where('workspace_id', $e)->value('id');
        $o->table('commerciaux_collectes_sources')->insert(['id' => $source, 'workspace_id' => $e, 'commercial_id' => $a, 'site_id' => $site, 'url' => 'https://exemple.test/x']);
        $valeur = $o->table('commerciaux_collectes_valeurs')->insertGetId(['workspace_id' => $e, 'commercial_id' => $a, 'champ' => 'telephone', 'valeur' => '+33687654321', 'origine' => 'collecte', 'source_id' => $source]);
        $id = $o->table('commerciaux_collectes_propositions')->insertGetId(['workspace_id' => $e, 'type' => 'conflit', 'commercial_id' => $a, 'champ' => 'telephone', 'valeur_id' => $valeur]);
        $empreinte = PropositionsCommerciaux::empreinte($o->table('commerciaux_collectes_propositions')->find($id), $o->table('commerciaux_collectes')->find($a), null);

        $depart = microtime(true) + 2;
        $ouvriers = array_map(
            fn (string $choix): array => ponOuvrier(['geste' => 'decider', 'espace' => $e, 'proposition' => $id, 'choix' => $choix, 'empreinte' => $empreinte, 'depart' => $depart]),
            ['remplacer', 'garder', 'remplacer', 'garder'],
        );
        $resultats = array_map(ponResultat(...), $ouvriers);

        $gagnant = array_values(array_diff($resultats, ['refus 409']));
        expect($gagnant)->toHaveCount(1)->and($o->table('commerciaux_collectes_propositions')->where('id', $id)->value('statut'))->toBe($gagnant[0])
            ->and($o->table('commerciaux_collectes')->where('id', $a)->value('telephone'))->toBe($gagnant[0] === 'remplacee' ? '+33687654321' : PON_LIBRE)
            ->and($o->table('commerciaux_collectes_historique')->where('workspace_id', $e)->count())->toBe($gagnant[0] === 'remplacee' ? 1 : 0);
    } finally {
        ponNettoyer($e);
    }
});

test('interblocage avec un autre geste sur la même paire : 409 et rien d\'écrit, jamais 500', function (string $geste) {
    $this->mock(AuditHashChain::class)->shouldReceive('record')->andReturn(1);
    [$e, $fiches] = ponValider('+33687654321');
    sort($fiches);
    [$a, $b] = $fiches; // les décisions verrouillent dans cet ordre, l'ouvrier dans l'autre
    $o = DB::connection('pgsql_owner');
    $avant = DB::getDefaultConnection();
    try {
        $id = $o->table('commerciaux_collectes_propositions')->insertGetId(['workspace_id' => $e, 'type' => 'fusion', 'commercial_id' => $a, 'autre_id' => $b, 'motif' => 'meme_nom_code_postal']);
        $empreinte = PropositionsCommerciaux::empreinte($o->table('commerciaux_collectes_propositions')->find($id), $o->table('commerciaux_collectes')->find($a), $o->table('commerciaux_collectes')->find($b));
        $u = (new User)->forceFill(['id' => (string) Str::uuid(), 'current_workspace_id' => $e]);
        $signal = random_int(1_000_000, 2_000_000_000);
        // Il attend que le geste testé soit bloqué : bloqué le premier, c'est lui que la base annule.
        $ouvrier = ponOuvrier(['geste' => 'croiser', 'espace' => $e, 'premiere' => $b, 'seconde' => $a, 'signal' => $signal]);
        for ($i = 0, $tient = false; $i < 1600 && ! $tient; $i++) {
            usleep(5_000);
            $tient = DB::selectOne("SELECT count(*) AS n FROM pg_locks WHERE locktype = 'advisory' AND objid = ? AND granted", [$signal])->n > 0;
        }
        expect($tient)->toBeTrue('l\'autre geste n\'est pas en cours');

        DB::setDefaultConnection('pgsql_app');
        $r = Request::create('/', 'POST', $geste === 'rattacher' ? ['vers' => $a] : ['choix' => 'fusionner', 'principale' => $a, 'empreinte' => $empreinte]);
        $r->setUserResolver(fn () => $u);
        app()->instance('request', $r);
        $reponse = WorkspaceContext::run($e, fn () => $geste === 'rattacher'
            ? app(ProspectsApporteursController::class)->rattacher($r, $b)
            : app(ProspectsPropositionsController::class)->decider($r, (string) $id));
        expect($reponse->getStatusCode())->toBe(409)->and($reponse->getData(true)['message'])->toBe(DecisionRefusee::GESTE_CONCURRENT)
            ->and(ponResultat($ouvrier))->toBe('fait')
            ->and($o->table('commerciaux_collectes')->where('id', $b)->value('fusionnee_dans'))->toBeNull()
            ->and($o->table('commerciaux_collectes_propositions')->where('id', $id)->value('statut'))->toBe('en_attente');
    } finally {
        DB::setDefaultConnection($avant);
        DB::connection('pgsql_app')->disconnect();
        ponNettoyer($e);
    }
})->with(['rattacher', 'decider']);

test('interblocage pendant une opposition : elle est rejouée et jamais perdue', function (string $canal) {
    $this->mock(AuditHashChain::class)->shouldReceive('record')->once()->andReturn(1);
    [$e, [$gardee, $doublon]] = ponValider('+33687654321');
    $o = DB::connection('pgsql_owner');
    $o->table('commerciaux_collectes')->where('id', $doublon)->update(['fusionnee_dans' => $gardee]);
    $avant = DB::getDefaultConnection();
    try {
        $signal = random_int(1_000_000, 2_000_000_000);
        // L'opposition verrouille le doublon puis la fiche gardée ; l'ouvrier, l'inverse. Bloquée la première, c'est elle que la base annule.
        $ouvrier = ponOuvrier(['geste' => 'croiser', 'espace' => $e, 'premiere' => $gardee, 'seconde' => $doublon, 'signal' => $signal]);
        for ($i = 0, $tient = false; $i < 1600 && ! $tient; $i++) {
            usleep(5_000);
            $tient = DB::selectOne("SELECT count(*) AS n FROM pg_locks WHERE locktype = 'advisory' AND objid = ? AND granted", [$signal])->n > 0;
        }
        expect($tient)->toBeTrue('l\'autre geste n\'est pas en cours');

        $annulees = 0;
        Event::listen(function (TransactionRolledBack $x) use (&$annulees): void {
            $annulees += $x->connectionName === 'pgsql_app' ? 1 : 0;
        });
        DB::setDefaultConnection('pgsql_app');
        $r = Request::create('/', 'POST', content: json_encode(['canal' => $canal], JSON_THROW_ON_ERROR), server: ['CONTENT_TYPE' => 'application/json']);
        $reponse = WorkspaceContext::run($e, fn () => app(ProspectsApporteursController::class)->opposer($r, $doublon));
        expect(ponResultat($ouvrier))->toBe('fait')
            ->and($annulees)->toBeGreaterThan(0, 'témoin : la base doit avoir annulé le premier essai') // parfois deux : la reprise peut devancer l'autre
            ->and($reponse->getStatusCode())->toBe(200)->and($reponse->getData(true)['data'])->toBe(['id' => $gardee, 'oppositions' => [$canal]])
            ->and($o->table('commerciaux_collectes_oppositions_canaux')->where('workspace_id', $e)->get(['commercial_id', 'canal'])->map(fn ($l) => (array) $l)->all())
            ->toBe([['commercial_id' => $gardee, 'canal' => $canal]])
            ->and(WorkspaceContext::run($e, fn () => Segments::contactsEligibles($e, $canal, [$gardee])))->toBe([]);
    } finally {
        DB::setDefaultConnection($avant);
        DB::connection('pgsql_app')->disconnect();
        ponNettoyer($e);
    }
})->with(['appel', 'sms']);
