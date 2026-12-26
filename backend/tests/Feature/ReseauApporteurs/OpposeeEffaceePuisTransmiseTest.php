<?php

/**
 * Une personne s'oppose, demande ENSUITE son effacement, puis un apporteur transmet son adresse avec un numéro : ce numéro est opposé, comme si elle
 * n'avait jamais demandé l'effacement. De même si elle s'oppose APRÈS l'effacement, par n'importe quelle voie. Une personne seulement effacée, elle, ne ferme pas les numéros des autres fiches (décision du 24/12/2026).
 * Joué par les vrais services, sous le rôle applicatif (RLS). Données fictives.
 */

use App\Crm\Identite\CleDePersonne;
use App\Crm\Ingest\ReseauEnrichissementIngest;
use App\Crm\Opposition\StatutTelephone;
use App\Crm\Rgpd\MiseAEcart;
use App\Crm\Rgpd\SiteGdprService;
use App\Models\Workspace;
use App\Services\Rgpd\GdprErasureService;
use App\Support\ListeSuppression;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\BancMicroCrm as B;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const OET_ADRESSE = 'zoe@example.test';
const OET_TEL = '+33600000010';
// Valeur de banc tirée au hasard à chaque lancement : aucune valeur fixe dans le dépôt.
define('OET_SECRET', 'oet-' . bin2hex(random_bytes(24)));

beforeEach(function (): void {
    B::ouvrir();
    Http::fake(['*' => Http::response(['ok' => true])]);
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'axion-ia', 'name' => 'WS', 'settings' => []])->id;
    config(['crm.ingest.business_workspace' => 'axion-ia']);
});

/** La fiche `personnes` de la demandeuse, et son AUTRE fiche, vivante : même nom, autre adresse, un numéro. @return int l'autre fiche */
function oetMonter(string $ws, bool $opposee, ?string $motif = null): int
{
    B::dans($ws, fn () => DB::table('personnes')->insert(['workspace_id' => $ws, 'person_key' => CleDePersonne::pour(OET_ADRESSE), 'email' => OET_ADRESSE, 'email_hash' => ListeSuppression::empreinte(OET_ADRESSE),
        'first_name' => 'Zoe', 'last_name' => 'Exemple', 'premiere_source' => 'test', 'premiere_source_at' => now(), 'legal_basis' => 'consent', 'opposition_at' => $opposee ? now()->subDay() : null, 'opposition_motif' => $motif]));

    return B::contact($ws, B::fiche($ws), ['first_name' => 'Zoe', 'last_name' => 'Exemple', 'email' => 'autre@example.test', 'phone' => OET_TEL, 'person_key' => CleDePersonne::pour('autre@example.test')]);
}

function oetEffacer(string $par): void
{
    B::sousRls(fn () => $par === 'console' ? app(GdprErasureService::class)->erase(OET_ADRESSE) : app(SiteGdprService::class)->erase('cle-inconnue', OET_ADRESSE));
}

function oetTransmettre(string $ws): void
{
    $e = (string) Str::uuid();
    B::sousRls(fn () => B::dans($ws, fn (): string => app(ReseauEnrichissementIngest::class)->recevoir($ws, ['event_id' => $e, 'subject_ref' => 'site:transmission:' . $e, 'carnet_ref' => 'site:carnet-interlocuteur:' . $e,
        'apporteur_ref' => B::APPORTEUR, 'sequence' => 1768903200001, 'entreprise' => ['siren' => B::SIREN, 'denomination' => 'Exemple SAS', 'est_media' => false],
        'personne' => ['prenom' => 'Zoe', 'nom' => 'Exemple', 'email' => OET_ADRESSE, 'telephone' => OET_TEL, 'fonction' => null], 'information_art14' => ['version' => 'information-article-14/v5']])));
}

function oetTelephone(string $ws, int $contact): string
{
    return B::sousRls(fn () => B::dans($ws, fn () => (new StatutTelephone)->pourContact($ws, $contact)))['etat'];
}

test('opposée, effacée, puis transmise par un apporteur : son numéro est opposé, sa fiche marquée, le registre le garde', function (string $par, ?string $motif, bool $refus) {
    $fiche = oetMonter($this->ws, true, $motif);
    $refus && DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte(OET_ADRESSE), 'scope' => 'business', 'source' => 'site', 'reason' => 'gdpr_art21', 'created_at' => now()->subDay()]);
    oetEffacer($par);
    expect(oetTelephone($this->ws, $fiche))->toBe(StatutTelephone::OUVERT);
    oetTransmettre($this->ws);

    expect(oetTelephone($this->ws, $fiche))->toBe(StatutTelephone::OPPOSE)
        ->and((string) DB::table('contacts')->where('id', $fiche)->value('metadata'))->toContain('telephone_ecarte_le')
        ->and(DB::table('envoi_oppositions_registre')->where('workspace_id', $this->ws)->where('portee', 'telephone')->count())->toBe(1)
        ->and(DB::table('reseau_enrichissements')->where('workspace_id', $this->ws)->pluck('statut')->all())->toBe(['opposee']);
})->with(['par la console' => ['console'], 'depuis le site' => ['site']])
    ->with(['sans motif' => [null], 'avec un motif' => ['opposition']])->with(['sans ligne de refus' => [false], 'avec une ligne de refus' => [true]]);

test('effacée deux fois, puis transmise : l’opposition d’origine n’est toujours pas oubliée', function () {
    $fiche = oetMonter($this->ws, true);
    oetEffacer('console');
    oetEffacer('site');
    oetTransmettre($this->ws);
    expect(oetTelephone($this->ws, $fiche))->toBe(StatutTelephone::OPPOSE);
});

test('seulement effacée, puis transmise : l’autre fiche reste appelable, comme décidé', function (string ...$par) {
    $fiche = oetMonter($this->ws, false);
    array_map(oetEffacer(...), $par);
    oetTransmettre($this->ws);
    expect(oetTelephone($this->ws, $fiche))->toBe(StatutTelephone::OUVERT)
        ->and((string) DB::table('contacts')->where('id', $fiche)->value('metadata'))->not->toContain('telephone_ecarte_le');
})->with([['console'], ['site'], 'deux fois par la console' => ['console', 'console'], 'par le site, puis la console' => ['site', 'console']]);

/** Un message signé du site sur cette adresse, reçu par la vraie route, sous le rôle applicatif. */
function oetMessage(string $type, bool $oppose, string $adresse = OET_ADRESSE): void
{
    oetRecevoir($type, $type === 'newsletter_optout' ? 'site:newsletter_subscriber:' : 'site:guide_request:', ['opposition' => $oppose ? ['actif' => true, 'date' => now()->toIso8601ZuluString()] : ['actif' => false]], $adresse);
}

/** @param  array<string, mixed>  $plus */
function oetRecevoir(string $type, string $sujet, array $plus = [], string $adresse = OET_ADRESSE): void
{
    config(['crm.ingest.enabled' => true, 'crm.ingest.personnes_enabled' => true, 'crm.ingest.hmac_secret' => OET_SECRET]);
    $corps = json_encode($plus + ['schema_version' => 2, 'event_id' => (string) Str::uuid(), 'event_type' => $type, 'occurred_at' => now()->toIso8601ZuluString(),
        'subject_ref' => $sujet . Str::uuid(), 'person' => ['person_key' => CleDePersonne::pour($adresse), 'email' => $adresse]], JSON_THROW_ON_ERROR);
    $h = (string) time();
    B::sousRls(fn () => test()->call('POST', '/api/internal/site-sync', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_SITE_TIMESTAMP' => $h,
        'HTTP_X_SITE_SIGNATURE' => hash_hmac('sha256', $h . '.' . $corps, OET_SECRET)], $corps))->assertSuccessful();
}

/** @return array{opposition_at: string, opposition_motif: ?string} */
function oetMarque(string $ws, string $adresse = OET_ADRESSE): array
{
    return (array) DB::table('personnes')->where('workspace_id', $ws)->where('email', $adresse)->first(['opposition_at', 'opposition_motif']);
}

const OET_EFFACEMENTS = ['par la console' => [['console']], 'depuis le site' => [['site']], 'les deux' => [['console', 'site']]];

test('effacée, puis opposée par un message du site, puis transmise : son numéro est opposé', function (array $effacements, string $type) {
    $fiche = oetMonter($this->ws, false);
    $temoins = oetTemoins($this->ws, B::espace());
    $this->travel(-2)->days();
    array_map(oetEffacer(...), $effacements);
    $this->travelBack();
    $avant = [oetMarque($this->ws), ...array_map(fn (array $t): array => oetMarque(...$t), $temoins)];
    expect(array_column($avant, 'opposition_motif'))->toBe(array_fill(0, 4, MiseAEcart::MOTIF_EFFACEMENT));

    oetMessage($type, true);
    // Seul le motif change, et seulement pour elle : la date de sa mise à l'écart reste.
    expect(oetMarque($this->ws))->toBe([...$avant[0], 'opposition_motif' => MiseAEcart::MOTIF_OPPOSEE_EFFACEE])
        ->and(array_map(fn (array $t): array => oetMarque(...$t), $temoins))->toBe(array_slice($avant, 1));

    oetTransmettre($this->ws);
    expect(oetTelephone($this->ws, $fiche))->toBe(StatutTelephone::OPPOSE)
        ->and((string) DB::table('contacts')->where('id', $fiche)->value('metadata'))->toContain('telephone_ecarte_le')
        ->and(DB::table('reseau_enrichissements')->where('workspace_id', $this->ws)->pluck('statut')->all())->toBe(['opposee']);
})->with(OET_EFFACEMENTS)->with(['demande de guide' => ['lead_magnet_requested'], 'désabonnement de la lettre' => ['newsletter_optout']]);

test('effacée, puis un message du site SANS opposition : rien ne change, l’autre fiche reste appelable', function (array $effacements, string $type) {
    $fiche = oetMonter($this->ws, false);
    array_map(oetEffacer(...), $effacements);
    $avant = oetMarque($this->ws);
    oetMessage($type, false);
    expect(oetMarque($this->ws))->toBe($avant);
    oetTransmettre($this->ws);
    expect(oetTelephone($this->ws, $fiche))->toBe(StatutTelephone::OUVERT);
})->with(OET_EFFACEMENTS)->with(['demande de guide' => ['lead_magnet_requested'], 'désabonnement de la lettre' => ['newsletter_optout']]);

test('opposition reçue du site : le motif déjà écrit d’une personne opposée ne change pas, et une première opposition n’en invente pas', function (bool $opposee, ?string $motif) {
    oetMonter($this->ws, $opposee, $motif);
    oetMessage('lead_magnet_requested', true);
    expect(oetMarque($this->ws)['opposition_motif'])->toBe($motif)->and(oetMarque($this->ws)['opposition_at'])->not->toBeNull();
})->with(['opposée avec un motif' => [true, 'opposition'], 'opposée sans motif' => [true, null], 'déjà opposée et effacée' => [true, MiseAEcart::MOTIF_OPPOSEE_EFFACEE], 'pas encore opposée' => [false, null]]);

test('message SANS opposition qui n’a pas encore vu un effacement traité au même instant : il ne le transforme pas en opposition', function () {
    oetMonter($this->ws, false, MiseAEcart::MOTIF_EFFACEMENT); // le motif est écrit, la lecture de la fiche ne l'a pas arrêté
    oetMessage('lead_magnet_requested', false);
    expect(oetMarque($this->ws)['opposition_motif'])->toBe(MiseAEcart::MOTIF_EFFACEMENT);
});

/** Les autres voies d'une opposition GÉNÉRALE, par les vraies routes et commandes. `partout` : elle vaut pour tous les espaces, comme sa ligne de refus. */
function oetVoies(): array
{
    $console = static function (string $ws, string $chemin): void {
        test()->actingAs(B::compte($ws));
        B::sousRls(fn () => test()->postJson('/api/v1/' . $chemin)->assertOk());
    };

    return [
        'site, opposition générale' => [static fn () => oetRecevoir('opt_out', 'site:email_opposition:'), false],
        'site, désinscription générale' => [static fn () => oetRecevoir('newsletter_optout', 'site:email_opposition:'), false],
        'demande art. 21 traitée dans un autre espace' => [static function (string $ws, string $autre) use ($console): void {
            $id = DB::table('rgpd_requests')->insertGetId(['workspace_id' => $autre, 'type' => 'opposition', 'status' => 'pending', 'subject_email' => OET_ADRESSE, 'requested_at' => now(), 'metadata' => '{}']);
            $console($autre, "rgpd/requests/{$id}/process");
        }, true],
        'console presse' => [static function (string $ws) use ($console): void {
            $id = DB::table('journalists')->insertGetId(['workspace_id' => $ws, 'first_name' => 'Zoe', 'last_name' => 'Exemple', 'email' => OET_ADRESSE, 'source' => 'test', 'created_at' => now(), 'updated_at' => now()]);
            $console($ws, "journalists/{$id}/opt-out");
        }, true],
        'retour de campagne, désinscription' => [static function (): void {
            $f = (string) tempnam(sys_get_temp_dir(), 'oet');
            file_put_contents($f, json_encode(['type' => 'desinscription', 'email' => OET_ADRESSE, 'campagne' => 'essai']) . "\n");
            expect(B::sousRls(fn (): int => Artisan::call('crm:campagne:retours', ['file' => $f])))->toBe(0);
            unlink($f);
        }, true],
    ];
}

/** Témoins, eux aussi seulement effacés : une voisine, une homonyme ailleurs, la même adresse dans un autre espace. @return list<array{string, string}> */
function oetTemoins(string $ws, string $autre): array
{
    $temoins = [[$ws, 'zoé@example.test'], [$ws, 'zoe@homonyme.example.test'], [$autre, OET_ADRESSE]];
    foreach ($temoins as [$espace, $adresse]) {
        DB::table('personnes')->insert(['workspace_id' => $espace, 'person_key' => CleDePersonne::pour($adresse), 'email' => $adresse, 'email_hash' => ListeSuppression::empreinte($adresse), 'first_name' => 'Zoe', 'last_name' => 'Exemple',
            'premiere_source' => 'test', 'premiere_source_at' => now(), 'legal_basis' => 'consent', 'opposition_at' => now()->subDay(), 'opposition_motif' => MiseAEcart::MOTIF_EFFACEMENT]);
    }

    return $temoins;
}

test('effacée, puis opposée par une AUTRE voie, puis transmise : son numéro est opposé', function (array $effacements, string $voie) {
    [$geste, $partout] = oetVoies()[$voie];
    $fiche = oetMonter($this->ws, false);
    $autre = B::espace();
    $temoins = oetTemoins($this->ws, $autre);
    $this->travel(-2)->days();
    array_map(oetEffacer(...), $effacements);
    $this->travelBack();
    $avant = [oetMarque($this->ws), ...array_map(fn (array $t): array => oetMarque(...$t), $temoins)];
    expect(array_column($avant, 'opposition_motif'))->toBe(array_fill(0, 4, MiseAEcart::MOTIF_EFFACEMENT));

    $geste($this->ws, $autre);
    // Le motif seul change ; dans l'autre espace, seulement si la voie vaut pour tous.
    $opposee = ['opposition_motif' => MiseAEcart::MOTIF_OPPOSEE_EFFACEE];
    expect(oetMarque($this->ws))->toBe([...$avant[0], ...$opposee])
        ->and(oetMarque(...$temoins[0]))->toBe($avant[1])->and(oetMarque(...$temoins[1]))->toBe($avant[2])
        ->and(oetMarque(...$temoins[2]))->toBe([...$avant[3], ...($partout ? $opposee : [])]);

    oetTransmettre($this->ws);
    expect(oetTelephone($this->ws, $fiche))->toBe(StatutTelephone::OPPOSE)
        ->and((string) DB::table('contacts')->where('id', $fiche)->value('metadata'))->toContain('telephone_ecarte_le')
        ->and(DB::table('reseau_enrichissements')->where('workspace_id', $this->ws)->pluck('statut')->all())->toBe(['opposee']);
})->with(OET_EFFACEMENTS)->with(['site, opposition générale', 'site, désinscription générale', 'demande art. 21 traitée dans un autre espace', 'console presse', 'retour de campagne, désinscription']);

test('jamais effacée, ou déjà opposée : aucune de ces voies ne touche à sa fiche', function (string $voie, bool $opposee, ?string $motif) {
    oetMonter($this->ws, $opposee, $motif);
    $autre = B::espace();
    $lire = fn (): array => [oetMarque($this->ws), DB::table('personnes')->where('workspace_id', $this->ws)->value('updated_at')];
    DB::table('personnes')->where('workspace_id', $this->ws)->update(['updated_at' => '2026-01-01']);
    $avant = $lire();
    oetVoies()[$voie][0]($this->ws, $autre);
    expect($lire())->toBe($avant);
})->with(['site, opposition générale', 'demande art. 21 traitée dans un autre espace', 'console presse', 'retour de campagne, désinscription'])
    ->with(['jamais opposée' => [false, null], 'opposée, avec un motif' => [true, 'opposition'], 'opposée, sans motif' => [true, null], 'déjà les deux' => [true, MiseAEcart::MOTIF_OPPOSEE_EFFACEE]]);

test('effacée, puis un message qui ne refuse pas toute sollicitation : le motif ne change pas, l’autre fiche reste appelable', function (string $type, string $sujet, array $plus) {
    $fiche = oetMonter($this->ws, false);
    oetEffacer('console');
    $avant = oetMarque($this->ws);
    oetRecevoir($type, $sujet, $plus);
    oetTransmettre($this->ws);
    expect(oetMarque($this->ws))->toBe($avant)->and(oetTelephone($this->ws, $fiche))->toBe(StatutTelephone::OUVERT);
})->with(['inscription à la lettre' => ['newsletter_optin', 'site:newsletter_subscriber:', []], 'refus du vivier seul' => ['opt_out', 'site:job_application:', ['payload' => ['scope' => 'vivier']]],
    'refus de la lettre du réseau seule' => ['opt_out', 'site:apporteur:', ['payload' => ['scope' => 'reseau']]]]);

test('effacée puis opposée sans adresse dans le message, ou fiche connue sous une autre clé : le refus est gardé', function (bool $adresse) {
    oetMonter($this->ws, false);
    oetEffacer('console');
    $adresse && DB::table('personnes')->where('workspace_id', $this->ws)->update(['person_key' => 'ancienne-cle']);
    // Témoin : une autre personne effacée, dont on n'a pas l'adresse.
    DB::table('personnes')->insert(['workspace_id' => $this->ws, 'person_key' => 'autre-cle', 'premiere_source' => 'test', 'premiere_source_at' => now(), 'legal_basis' => 'consent', 'opposition_at' => now(), 'opposition_motif' => MiseAEcart::MOTIF_EFFACEMENT]);
    oetRecevoir('opt_out', 'site:email_opposition:', ['person' => ['person_key' => CleDePersonne::pour(OET_ADRESSE)] + ($adresse ? ['email' => OET_ADRESSE] : [])]);
    expect(oetMarque($this->ws)['opposition_motif'])->toBe(MiseAEcart::MOTIF_OPPOSEE_EFFACEE)
        ->and(DB::table('personnes')->where('person_key', 'autre-cle')->value('opposition_motif'))->toBe(MiseAEcart::MOTIF_EFFACEMENT);
})->with(['clé seule' => [false], 'adresse seule' => [true]]);

test('fiche presse effacée par la console : ce n’est pas un refus de plus, le motif ne change pas', function () {
    oetMonter($this->ws, false);
    oetEffacer('console');
    $id = DB::table('journalists')->insertGetId(['workspace_id' => $this->ws, 'first_name' => 'Zoe', 'last_name' => 'Exemple', 'email' => OET_ADRESSE, 'source' => 'test', 'created_at' => now(), 'updated_at' => now()]);
    $this->actingAs(B::compte($this->ws));
    B::sousRls(fn () => $this->deleteJson("/api/v1/journalists/{$id}")->assertNoContent());
    expect(oetMarque($this->ws)['opposition_motif'])->toBe(MiseAEcart::MOTIF_EFFACEMENT);
});

/** Une prospecte connue par sa SEULE fiche `contacts`, sans ligne dans `personnes`, et son autre fiche, qui porte le numéro. @return int l'autre fiche */
function oetMonterContact(string $ws): int
{
    B::contact($ws, B::fiche($ws, ['siren' => '100000009', 'denomination' => 'Ancien employeur']), ['first_name' => 'Zoe', 'last_name' => 'Exemple', 'email' => OET_ADRESSE, 'person_key' => CleDePersonne::pour(OET_ADRESSE)]);

    return B::contact($ws, B::fiche($ws), ['first_name' => 'Zoe', 'last_name' => 'Exemple', 'email' => 'autre@example.test', 'phone' => OET_TEL, 'person_key' => CleDePersonne::pour('autre@example.test')]);
}

/** Toutes les voies d'une opposition générale : celles d'{@see oetVoies()}, et le champ `opposition` d'un message du site. */
function oetOpposer(string $voie, string $ws, string $autre): void
{
    match ($voie) {
        'site, champ opposition (guide)' => oetMessage('lead_magnet_requested', true),
        'site, champ opposition (lettre)' => oetMessage('newsletter_optout', true),
        default => oetVoies()[$voie][0]($ws, $autre),
    };
}

/** @return list<array<string, mixed>> */
function oetRefus(): array
{
    return DB::table('opt_out')->orderBy('id')->get()->map(static fn (stdClass $l): array => (array) $l)->all();
}

const OET_VOIES = ['site, opposition générale', 'site, désinscription générale', 'site, champ opposition (guide)', 'site, champ opposition (lettre)', 'demande art. 21 traitée dans un autre espace', 'console presse', 'retour de campagne, désinscription'];

test('contact seul, effacé, puis opposé, puis transmis : le refus est ajouté une fois à `opt_out`, et le numéro est opposé', function (array $effacements, string $voie) {
    $fiche = oetMonterContact($this->ws);
    $autre = B::espace();
    array_map(oetEffacer(...), $effacements);
    $avant = oetRefus();
    expect(array_column($avant, 'reason'))->not->toContain('gdpr_art21');

    oetOpposer($voie, $this->ws, $autre);
    $apres = oetRefus();
    // Ajout seul : les lignes de l'effacement restent telles quelles, UNE ligne générale dit le refus (la lettre a parfois la sienne, à part).
    $ajoutees = array_values(array_filter(array_slice($apres, count($avant)), static fn (array $l): bool => $l['scope'] === 'business'));
    expect(array_slice($apres, 0, count($avant)))->toBe($avant)->and($ajoutees)->toHaveCount(1)
        ->and($ajoutees[0])->toMatchArray(['email' => null, 'email_hash' => ListeSuppression::empreinte(OET_ADRESSE), 'phone' => null, 'source' => 'opposition_apres_effacement', 'reason' => 'gdpr_art21']);
    oetOpposer($voie, $this->ws, $autre); // rejouée : rien de plus
    expect(oetRefus())->toBe($apres);

    expect(oetTelephone($this->ws, $fiche))->toBe(StatutTelephone::OUVERT);
    oetTransmettre($this->ws);
    expect(oetTelephone($this->ws, $fiche))->toBe(StatutTelephone::OPPOSE)
        ->and(DB::table('reseau_enrichissements')->where('workspace_id', $this->ws)->pluck('statut')->all())->toBe(['opposee']);
})->with(OET_EFFACEMENTS)->with(OET_VOIES);

test('contact seul, effacé, puis transmis, sans refus ou avec celui d’une voisine : l’autre fiche reste appelable', function (bool $voisine) {
    $fiche = oetMonterContact($this->ws);
    oetEffacer('console');
    $avant = oetRefus();
    $voisine && oetMessage('lead_magnet_requested', true, 'zoé@example.test');
    expect(array_column(array_slice(oetRefus(), count($avant)), 'email_hash'))->toBe($voisine ? [ListeSuppression::empreinte('zoé@example.test')] : []);
    oetTransmettre($this->ws);
    expect(oetTelephone($this->ws, $fiche))->toBe(StatutTelephone::OUVERT);
})->with(['sans refus' => [false], 'refus d’une voisine' => [true]]);

test('jamais effacé, puis opposé deux fois : aucune ligne de plus que le refus lui-même', function (string $voie) {
    oetMonterContact($this->ws);
    $autre = B::espace();
    oetOpposer($voie, $this->ws, $autre);
    $lignes = oetRefus();
    oetOpposer($voie, $this->ws, $autre);
    expect(oetRefus())->toBe($lignes)->and(array_column($lignes, 'source'))->not->toContain('opposition_apres_effacement');
})->with(OET_VOIES);

test('opposée par une voie qui n’écrit que `opt_out`, PUIS effacée, puis transmise : le motif dit les deux, son numéro est opposé', function (array $effacements, string $voie) {
    $fiche = oetMonter($this->ws, false);
    $autre = B::espace();
    $temoins = oetTemoins($this->ws, $autre);
    oetOpposer($voie, $this->ws, $autre);
    $lignes = oetRefus();
    array_map(oetEffacer(...), $effacements);

    expect(oetMarque($this->ws)['opposition_motif'])->toBe(MiseAEcart::MOTIF_OPPOSEE_EFFACEE)
        ->and(array_slice(oetRefus(), 0, count($lignes)))->toBe($lignes) // le refus d'origine n'a pas bougé
        ->and(oetMarque(...$temoins[0])['opposition_motif'])->toBe(MiseAEcart::MOTIF_EFFACEMENT)->and(oetMarque(...$temoins[1])['opposition_motif'])->toBe(MiseAEcart::MOTIF_EFFACEMENT);
    oetTransmettre($this->ws);
    expect(oetTelephone($this->ws, $fiche))->toBe(StatutTelephone::OPPOSE);
})->with(OET_EFFACEMENTS)->with(['site, opposition générale', 'site, désinscription générale', 'console presse', 'retour de campagne, désinscription']);
