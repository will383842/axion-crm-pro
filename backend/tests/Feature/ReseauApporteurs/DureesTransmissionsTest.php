<?php

/**
 * MC-18 — les durées des contenus transmis par les apporteurs : à blanc par défaut, écriture seulement avec --confirmer ET CRM_PURGE_ENABLED=true,
 * jamais planifiée, aucune opposition ni preuve touchée. Données fictives.
 */

use App\Crm\Ingest\AnnulerLotEnrichissement;
use App\Crm\Ingest\AppliquerEnrichissement;
use App\Crm\Ingest\EnrichissementRefuse;
use App\Crm\Ingest\RefuserEnrichissement;
use App\Crm\Ingest\ReseauEnrichissementIngest;
use App\Crm\ProvenanceTiers\EmpreinteTelephone;
use App\Crm\Rgpd\DureesTransmissions;
use App\Crm\Rgpd\TransmissionsDuDemandeur;
use App\Support\ListeSuppression;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BancMicroCrm as B;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const DT_COMMANDE = 'crm:transmissions:durees';
const DT_PAR = '00000000-0000-4000-8000-0000000000b1';

beforeEach(function (): void {
    B::ouvrir();
    Carbon::setTestNow('2026-12-15 12:00:00');
    config(['crm.purges_enabled' => false]);
    // Un nettoyage de PostgreSQL sur une table de refus fait garder le lot, par prudence. Ce verrou, le même que celui du vidage, l'écarte jusqu'à la fin de l'essai. Pas un mode
    // plus faible : un nettoyage en attente derrière lui suffirait à refuser celui du vidage. Un vrai refus concurrent se joue dans `DureesTransmissionsCourseTest`.
    DB::statement('LOCK TABLE ' . (new ReflectionClassConstant(DureesTransmissions::class, 'A_FERMER'))->getValue() . ' IN SHARE MODE');
    $this->ws = B::espace();
});

afterEach(fn () => Carbon::setTestNow());

/** Une ligne décidée à cette date. Opposée : jamais décidée, la date est celle de son dernier changement. */
function dtLigne(string $statut, string $le, array $plus = [], ?array $personne = [], ?string $ws = null): int
{
    $ws ??= test()->ws;
    $entreprise = (int) (B::lire($ws, 'companies', ['workspace_id' => $ws, 'siren' => B::SIREN])->id ?? B::fiche($ws));
    $jeanne = (int) (B::lire($ws, 'contacts', ['company_id' => $entreprise])->id ?? B::contact($ws, $entreprise)); // une vraie fiche : absente, elle vaudrait refus
    $decidee = in_array($statut, ['validee', 'refusee'], true) ? ['decidee_par' => DT_PAR, 'decidee_le' => $le] : [];

    return B::file($ws, $plus + $decidee + ['statut' => $statut, 'updated_at' => $le, 'candidats' => B::candidats($entreprise, $jeanne)], $personne);
}

function dtJournal(int $ligne, string $le, array $plus = [], ?string $ws = null): int
{
    $ws ??= test()->ws;

    return B::dans($ws, fn (): int => (int) DB::table('reseau_enrichissements_journal')->insertGetId($plus + ['workspace_id' => $ws, 'lot_id' => (string) Str::uuid(), 'enrichissement_id' => $ligne,
        'entite' => 'personne', 'entite_id' => 2, 'geste' => 'champ_remplace', 'champ' => 'phone', 'valeur_avant' => '0600000001', 'valeur_apres' => '0600000000', 'origine_avant' => 'collected', 'par' => DT_PAR, 'le' => $le]));
}

/** @return array{0: int, 1: string} code de sortie et texte */
function dtJouer(bool $confirmer = false, ?bool $ouvert = null): array
{
    if ($ouvert !== null) {
        config(['crm.purges_enabled' => $ouvert]);
    }
    $code = Artisan::call(DT_COMMANDE, $confirmer ? ['--confirmer' => true] : []);

    return [$code, Artisan::output()];
}

function dtLire(int $id, string $table = 'reseau_enrichissements'): stdClass
{
    return B::lire(test()->ws, $table, ['id' => $id]);
}

/** Le compte affiché pour une durée, dans un espace. */
function dtCompte(string $sortie, string $duree, ?string $ws = null): int
{
    preg_match('/' . preg_quote($ws ?? test()->ws, '/') . '\s*\|\s*' . preg_quote($duree, '/') . '[^|]*\|\s*(\d+)/', $sortie, $m);

    return (int) ($m[1] ?? 0);
}

function dtDemande(string $statut, string $type = 'opposition', ?string $ws = null): int
{
    $ws ??= test()->ws;

    return B::dans($ws, fn (): int => (int) DB::table('rgpd_requests')->insertGetId(['workspace_id' => $ws, 'type' => $type, 'status' => $statut, 'subject_email' => 'demande@example.test', 'metadata' => '{}']));
}

/** @return array<string, mixed> transmise de nouveau dans ce carnet */
function dtRetransmettre(string $carnet, string $prenom, string $nom): string
{
    $id = (string) Str::uuid();

    return B::dans(test()->ws, fn (): string => app(ReseauEnrichissementIngest::class)->recevoir(test()->ws, ['event_id' => $id, 'subject_ref' => 'site:transmission:' . $id, 'carnet_ref' => $carnet, 'apporteur_ref' => B::APPORTEUR,
        'sequence' => 1768903200009, 'entreprise' => ['siren' => B::SIREN, 'denomination' => 'Exemple SAS', 'est_media' => false],
        'personne' => ['prenom' => $prenom, 'nom' => $nom, 'email' => 'ailleurs@example.test', 'telephone' => null, 'fonction' => null], 'information_art14' => ['version' => 'information-article-14/v5']]));
}

function dtCarnet(int $id): string
{
    return json_decode(dtLire($id)->charge, true)['carnet_ref'];
}

/** @param  list<int>  $versions */
function dtMarquer(int $id, array $versions, array $plus = []): void
{
    B::dans(test()->ws, fn () => DB::update('UPDATE reseau_enrichissements SET charge = charge || ?::jsonb WHERE id = ?', [json_encode($plus + [TransmissionsDuDemandeur::MARQUE => ['le' => '2026-01-05', 'motif' => 'demande_effacement', 'versions' => $versions]]), $id]));
}

test('à blanc par défaut : compte par durée et par espace, sans donnée de personne, et n’écrit rien', function (bool $ouvert) {
    $autre = B::espace();
    $v = dtLigne('validee', '2025-12-14 12:00:00');
    dtLigne('refusee', '2026-09-14 12:00:00');
    dtLigne('refusee', '2026-09-01 12:00:00');
    dtLigne('opposee', '2026-09-14 12:00:00');
    dtLigne('validee', '2025-01-01 12:00:00', ws: $autre);
    dtJournal($v, '2026-09-15 12:00:00');
    $avant = [B::photo($this->ws), B::photo($autre)];

    [$code, $sortie] = dtJouer(ouvert: $ouvert);

    expect($code)->toBe(0)->and([B::photo($this->ws), B::photo($autre)])->toBe($avant)->and($sortie)->toContain('À blanc')
        ->and(array_map(fn (string $d): int => dtCompte($sortie, $d), ['validées', 'refusées', 'opposées', 'journal']))->toBe([1, 2, 1, 1])
        ->and(array_map(fn (string $d): int => dtCompte($sortie, $d, $autre), ['validées', 'refusées', 'opposées', 'journal']))->toBe([1, 0, 0, 0]);
    foreach (['Jeanne', 'Exemple', 'exemple.test', '0600000000', '0600000001', B::APPORTEUR, 'site:'] as $donnee) {
        expect(stripos($sortie, $donnee))->toBeFalse($donnee);
    }
})->with(['drapeau fermé' => false, 'drapeau ouvert' => true]);

test('chaque durée court depuis la décision, au jour près, fin de mois comprise', function (string $maintenant, string $statut, string $le, int $echue) {
    Carbon::setTestNow($maintenant);
    dtLigne($statut, $le);
    $duree = ['validee' => 'validées', 'refusee' => 'refusées', 'opposee' => 'opposées'][$statut];
    expect(dtCompte(dtJouer()[1], $duree))->toBe($echue);
})->with([
    'validée, 12 mois passés' => ['2026-12-15 12:00', 'validee', '2025-12-15 11:59', 1], 'validée, pas encore' => ['2026-12-15 12:00', 'validee', '2025-12-15 12:01', 0],
    'refusée, 3 mois passés' => ['2026-12-15 12:00', 'refusee', '2026-09-15 11:59', 1], 'refusée, pas encore' => ['2026-12-15 12:00', 'refusee', '2026-09-15 12:01', 0],
    'opposée, 3 mois passés' => ['2026-12-15 12:00', 'opposee', '2026-09-15 11:59', 1], 'opposée, pas encore' => ['2026-12-15 12:00', 'opposee', '2026-09-15 12:01', 0],
    'le 31 mai, trois mois ne finissent pas en mars' => ['2027-05-31 12:00', 'refusee', '2027-03-02 12:00', 0], 'le 31 mai, fin février est échue' => ['2027-05-31 12:00', 'refusee', '2027-02-28 11:00', 1],
]);

test('opposée après sa décision : les 3 mois partent de l’opposition', function () {
    dtLigne('opposee', '2026-12-01 12:00:00', ['decidee_par' => DT_PAR, 'decidee_le' => '2026-01-01 12:00:00']);
    expect(dtCompte(dtJouer()[1], 'opposées'))->toBe(0);
});

test('--confirmer sans CRM_PURGE_ENABLED : refus en clair, code non nul, rien d’écrit', function (mixed $drapeau) {
    config(['crm.purges_enabled' => $drapeau]);
    dtJournal(dtLigne('validee', '2025-01-01 12:00:00'), '2025-01-01 12:00:00');
    $avant = B::photo($this->ws);
    [$code, $sortie] = dtJouer(confirmer: true);
    expect($code)->toBe(1)->and($sortie)->toContain('CRM_PURGE_ENABLED')->toContain('rien n’a été écrit')->and(B::photo($this->ws))->toBe($avant);
})->with(['faux' => false, 'absent' => null, 'un texte n’ouvre pas' => 'false', 'ni un nombre' => 1]);

test('le service refuse aussi d’écrire, quel que soit l’appelant : seul un vrai « vrai » ouvre', function (mixed $drapeau) {
    config(['crm.purges_enabled' => $drapeau]);
    dtLigne('validee', '2025-01-01 12:00:00');
    $avant = B::photo($this->ws);
    expect(fn () => app(DureesTransmissions::class)->passer($this->ws, true))->toThrow(LogicException::class)->and(B::photo($this->ws))->toBe($avant);
})->with(['faux' => false, 'absent' => null, 'texte' => 'true', 'nombre' => 1]);

test('le drapeau est faux par défaut', function () {
    expect(file_get_contents(config_path('crm.php')))->toContain("'purges_enabled' => env('CRM_PURGE_ENABLED', false)")
        ->and(file_get_contents(base_path('../.env.example')))->toContain('CRM_PURGE_ENABLED=false');
});

test('confirmée et ouverte : le contenu échu est vidé, la ligne et sa décision restent, le reste ne bouge pas ; rejouable', function (bool $sousRls) {
    $lot = (string) Str::uuid();
    $cible = B::contact($this->ws, $e = B::fiche($this->ws));
    $echues = [dtLigne('validee', '2025-12-01 12:00:00', ['lot_id' => $lot, 'cible_entreprise_id' => $e, 'cible_contact_id' => $cible]), dtLigne('refusee', '2026-09-01 12:00:00'), dtLigne('opposee', '2026-09-01 12:00:00')];
    $gardees = [dtLigne('validee', '2026-06-01 12:00:00'), dtLigne('refusee', '2026-12-01 12:00:00')];
    foreach (['a_valider', 'a_arbitrer', 'remplacee', 'annulee'] as $statut) { // aucune durée décidée
        $gardees[] = dtLigne($statut, '2020-01-01 12:00:00');
    }
    $avant = array_map(dtLire(...), $echues);
    $intactes = array_map(dtLire(...), $gardees);
    $jouer = fn (bool $confirmer): array => $sousRls ? B::sousRls(fn (): array => dtJouer($confirmer, true)) : dtJouer($confirmer, true);
    $comptes = fn (string $s): array => array_map(fn (string $d): int => dtCompte($s, $d), ['validées', 'refusées', 'opposées']);

    $aBlanc = $jouer(false)[1];
    [$code, $sortie] = $jouer(true);

    expect($code)->toBe(0)->and($comptes($sortie))->toBe([1, 1, 1])->and($comptes($aBlanc))->toBe([1, 1, 1])->and(array_map(dtLire(...), $gardees))->toEqual($intactes);
    foreach ($echues as $i => $id) {
        // Tout le reste est inchangé, `updated_at` compris : pour une opposée, c'est la date de l'opposition.
        expect(dtLire($id))->toEqual((object) (['charge' => '{}', 'candidats' => '[]'] + (array) $avant[$i]));
    }
    $photo = B::photo($this->ws);
    [$code, $sortie] = $jouer(true);
    expect($code)->toBe(0)->and($comptes($sortie))->toBe([0, 0, 0])->and(B::photo($this->ws))->toBe($photo);
})->with(['propriétaire' => false, 'rôle applicatif, sous RLS' => true]);

test('sous RLS, passer sur un espace n’écrit rien dans un autre', function () {
    config(['crm.purges_enabled' => true]);
    $autre = B::espace();
    dtJournal(dtLigne('validee', '2025-01-01 12:00:00', ws: $autre), '2025-01-01 12:00:00', ws: $autre);
    dtJournal($ici = dtLigne('validee', '2025-01-01 12:00:00'), '2025-01-01 12:00:00');
    $avant = B::photo($autre);
    B::sousRls(fn () => app(DureesTransmissions::class)->passer($this->ws, true));
    expect(B::photo($autre))->toBe($avant)->and(dtLire($ici)->charge)->toBe('{}');
});

test('journal : les valeurs de plus de 90 jours s’effacent, le geste reste ; la fenêtre « Annuler ce lot » n’est jamais entamée', function () {
    expect(DureesTransmissions::JOURNAL_JOURS)->toBe(90)->toBe(AnnulerLotEnrichissement::JOURS);
    $ligne = dtLigne('validee', '2026-08-01 12:00:00');
    $vieux = dtJournal($ligne, '2026-09-16 11:59:00');
    $sansAvant = dtJournal($ligne, '2026-09-16 11:59:00', ['valeur_avant' => null]);
    $sansValeur = dtJournal($ligne, '2026-09-16 11:59:00', ['geste' => 'rattachement', 'valeur_avant' => null, 'valeur_apres' => null]);
    $recent = dtJournal($ligne, '2026-09-16 12:01:00');
    $lire = fn (int $id): stdClass => dtLire($id, 'reseau_enrichissements_journal');
    $avant = array_combine($ids = [$vieux, $sansAvant, $sansValeur, $recent], array_map($lire, $ids));

    expect(dtCompte(dtJouer()[1], 'journal'))->toBe(2);
    [$code, $sortie] = B::sousRls(fn (): array => dtJouer(true, true));

    expect($code)->toBe(0)->and(dtCompte($sortie, 'journal'))->toBe(2)
        ->and($lire($vieux))->toEqual((object) (['valeur_avant' => '[effacé]', 'valeur_apres' => '[effacé]'] + (array) $avant[$vieux]))
        ->and($lire($sansAvant))->toEqual((object) (['valeur_apres' => '[effacé]'] + (array) $avant[$sansAvant]))
        ->and($lire($sansValeur))->toEqual($avant[$sansValeur])->and($lire($recent))->toEqual($avant[$recent])
        ->and(dtCompte(dtJouer(true)[1], 'journal'))->toBe(0);
});

test('par petits lots : plus de lignes qu’un lot, une transaction et un verrou par lot', function () {
    $n = DureesTransmissions::LOT + 3;
    for ($i = 0; $i < $n; $i++) {
        dtJournal(dtLigne('refusee', '2026-01-01 12:00:00'), '2026-01-01 12:00:00');
    }
    $verrous = 0;
    DB::listen(function ($q) use (&$verrous): void {
        $verrous += str_contains($q->sql, 'pg_advisory_xact_lock') ? 1 : 0;
    });
    [, $sortie] = dtJouer(true, true);
    expect(DureesTransmissions::LOT)->toBeLessThanOrEqual(500)->and(dtCompte($sortie, 'refusées'))->toBe($n)->and(dtCompte($sortie, 'journal'))->toBe($n)->and($verrous)->toBeGreaterThanOrEqual(4);
});

test('en écriture, chaque ligne est verrouillée avant d’être lue ; à blanc, aucune', function () {
    dtLigne('refusee', '2026-01-01 12:00:00');
    $lectures = [];
    DB::listen(function ($q) use (&$lectures): void {
        if (str_starts_with($q->sql, 'select "id", "charge" from "reseau_enrichissements"')) {
            $lectures[] = str_ends_with($q->sql, 'for update');
        }
    });
    dtJouer();
    expect($lectures)->not->toBe([])->not->toContain(true);
    $lectures = [];
    dtJouer(true, true);
    expect($lectures)->not->toBe([])->not->toContain(false);
});

test('jamais planifiée, et rien d’autre ne la lance', function () {
    Artisan::call('list');
    expect(array_keys(Artisan::all()))->toContain(DT_COMMANDE);
    $taches = array_map(static fn ($e): string => $e->command . ' ' . $e->description, app(Schedule::class)->events());
    expect(count($taches))->toBeGreaterThan(20)->and(array_filter($taches, static fn (string $t): bool => str_contains($t, DT_COMMANDE) || str_contains($t, 'TransmissionsDurees')))->toBe([]);
    $citent = [];
    foreach ([app_path(), base_path('routes'), base_path('bootstrap'), base_path('../.github'), base_path('../infra')] as $dossier) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dossier, FilesystemIterator::SKIP_DOTS)) as $f) {
            if (preg_match('/crm:transmissions:durees|TransmissionsDurees|DureesTransmissions/', (string) file_get_contents((string) $f)) === 1) {
                $citent[] = basename((string) $f);
            }
        }
    }
    sort($citent);
    expect($citent)->toBe(['DureesTransmissions.php', 'RegistreCollectes.php', 'TransmissionsDurees.php']);
});

test('aucune opposition ni empreinte touchée : lignes vidées, empreinte du nom, listes de refus', function () {
    $carnet = 'site:carnet-interlocuteur:' . Str::uuid();
    dtLigne('opposee', '2020-01-01 12:00:00', ['charge' => '{}', 'candidats' => '[]', 'lot_id' => ReseauEnrichissementIngest::empreinteCarnet($carnet)]);
    dtLigne('opposee', '2020-01-01 12:00:00', ['charge' => json_encode(TransmissionsDuDemandeur::traceDuNom($carnet, ['prenom' => 'Zoe', 'nom' => 'Exemple'], false)), 'candidats' => '[]', 'lot_id' => ReseauEnrichissementIngest::empreinteEffacement($carnet)]);
    dtLigne('validee', '2020-01-01 12:00:00');
    DB::table('opt_out')->insert(['email_hash' => hash('sha256', 'oppose@example.test'), 'scope' => 'business', 'source' => 'test', 'reason' => 'gdpr_art21']);
    dtDemande('done');
    $photo = fn (): string => (string) json_encode([array_map(static fn (string $t): array => B::dans(test()->ws, fn (): array => DB::table($t)->orderBy('id')->get()->all()), ['opt_out', 'rgpd_requests', 'email_suppressions', 'envoi_oppositions', 'envoi_oppositions_registre', 'personnes']),
        B::dans(test()->ws, fn (): array => DB::table('reseau_enrichissements')->where('statut', 'opposee')->orderBy('id')->get()->all())]);
    $avant = $photo();
    [$code, $sortie] = dtJouer(true, true);
    expect($code)->toBe(0)->and(dtCompte($sortie, 'opposées'))->toBe(0)->and(dtCompte($sortie, 'validées'))->toBe(1)->and($photo())->toBe($avant)
        ->and(dtRetransmettre($carnet, 'Paul', 'Autre'))->toBe('opposee');
});

test('mise à l’écart par un effacement : le contenu part, la preuve reste, et la même personne est toujours refusée', function (string $statut) {
    $id = dtLigne($statut, '2025-01-01 12:00:00');
    $carnet = dtCarnet($id);
    dtMarquer($id, [0]);
    $marque = json_decode(dtLire($id)->charge, true)[TransmissionsDuDemandeur::MARQUE];

    expect(dtJouer(true, true)[0])->toBe(0);

    $l = dtLire($id);
    $charge = json_decode($l->charge, true);
    ksort($charge);
    expect($l->statut)->toBe($statut)->and(array_keys($charge))->toBe(['carnet_ref', 'mise_a_l_ecart', 'nom_efface'])->and($charge['mise_a_l_ecart'])->toBe($marque)->and($l->candidats)->toBe('[]')
        ->and($l->charge)->not->toMatch('/Jeanne|Exemple|exemple\.test|0600000000|Paris/')
        ->and(dtRetransmettre($carnet, 'Jeanne', 'Exemple'))->toBe('opposee')->and(dtRetransmettre($carnet, 'Paul', 'Autre'))->toBe('queued');
    $photo = B::photo($this->ws);
    dtJouer(true, true);
    expect(B::photo($this->ws))->toBe($photo);
})->with(['validee', 'refusee', 'opposee']);

test('preuve impossible à garder sans le contenu : la ligne n’est pas vidée, et c’est dit', function (array $versions, array $plus) {
    $id = dtLigne('validee', '2025-01-01 12:00:00');
    dtMarquer($id, $versions, $plus);
    $avant = B::photo($this->ws);
    [$code, $sortie] = dtJouer(true, true);
    expect($code)->toBe(0)->and(B::photo($this->ws))->toBe($avant)->and(dtCompte($sortie, 'validées'))->toBe(0)->and($sortie)->toMatch('/1 ligne\(s\) gardée\(s\)/');
})->with(['deux noms à l’écart' => [[0, 1], ['personne_corrigee' => ['prenom' => 'Zoe', 'nom' => 'Autre']]], 'carnet illisible' => [[0], ['carnet_ref' => null]], 'sans nom' => [[0], ['personne' => ['prenom' => null, 'nom' => '']]]]);

test('une demande RGPD ouverte, dans n’importe quel espace, retient toute écriture ; traitée, elle ne retient plus', function (string $type, string $statut, bool $ailleurs) {
    dtJournal(dtLigne('validee', '2025-01-01 12:00:00'), '2025-01-01 12:00:00');
    $ws = $ailleurs ? B::espace() : $this->ws;
    $demande = dtDemande($statut, $type, $ws);
    $avant = B::photo($this->ws);
    [$code, $sortie] = B::sousRls(fn (): array => dtJouer(true, true));
    expect($code)->toBe(1)->and($sortie)->toContain('demande(s) RGPD')->not->toContain('demande@example.test')->and(B::photo($this->ws))->toBe($avant)
        ->and(fn () => app(DureesTransmissions::class)->passer($ws, true))->toThrow(LogicException::class)
        ->and(dtJouer()[0])->toBe(0); // à blanc : toujours possible
    B::dans($ws, fn () => DB::table('rgpd_requests')->where('id', $demande)->update(['status' => 'done']));
    expect(dtJouer(true, true)[0])->toBe(0)->and(B::photo($this->ws))->not->toBe($avant);
})->with([['opposition', 'pending', false], ['erasure', 'processing', true], ['access', 'pending', false]]);

/** Reçue par la vraie réception, entreprise au SIREN donné. */
function dtRecevoir(string $carnet, int $sequence, string $email, ?string $telephone, string $siren): int
{
    $id = (string) Str::uuid();
    B::dans(test()->ws, fn (): string => app(ReseauEnrichissementIngest::class)->recevoir(test()->ws, ['event_id' => $id, 'subject_ref' => 'site:transmission:' . $id, 'carnet_ref' => $carnet, 'apporteur_ref' => B::APPORTEUR,
        'sequence' => $sequence, 'entreprise' => ['siren' => $siren, 'denomination' => 'Exemple SAS ' . $siren, 'est_media' => false],
        'personne' => ['prenom' => 'Jeanne', 'nom' => 'Exemple', 'email' => $email, 'telephone' => $telephone, 'fonction' => null], 'information_art14' => ['version' => 'information-article-14/v5']]));

    return (int) B::lire(test()->ws, 'reseau_enrichissements', ['event_id' => $id])->id;
}

/** @return string 'acceptee', ou le motif du refus ; refusée dès l'arrivée, elle est déjà opposée */
function dtValider(int $id, int $entreprise): string
{
    if (dtLire($id)->statut === 'opposee') {
        return EnrichissementRefuse::OPPOSEE;
    }
    try {
        app(AppliquerEnrichissement::class)->appliquer(test()->ws, $id, DT_PAR, ['entreprise_id' => $entreprise, 'creer_nouvelle' => true]);
    } catch (EnrichissementRefuse $e) {
        return $e->motif;
    }

    return 'acceptee';
}

test('un refus ne se perd pas : opposée après la décision, puis passage, la personne retransmise ailleurs est toujours refusée', function (string $statut, string $siren, string $refus) {
    Carbon::setTestNow('2025-01-10 12:00:00');
    $fiches = [B::SIREN => B::fiche($this->ws), '732829320' => B::fiche($this->ws, ['siren' => '732829320', 'denomination' => 'Autre SAS'])];
    $carnet = 'site:carnet-interlocuteur:' . Str::uuid();
    $id = dtRecevoir($carnet, 1, 'ancienne@example.test', '+33600000010', B::SIREN);
    $statut === 'validee' ? expect(dtValider($id, $fiches[B::SIREN]))->toBe('acceptee') : app(RefuserEnrichissement::class)->refuser($this->ws, $id, DT_PAR);
    if ($refus !== 'témoin') {
        DB::table('opt_out')->insert(['scope' => 'business', 'source' => 'test', 'reason' => 'gdpr_art21'] + ($refus === 'adresse' ? ['email_hash' => ListeSuppression::empreinte('ancienne@example.test')] : ['phone' => '+33600000010']));
    }
    $avant = dtLire($id);

    Carbon::setTestNow('2026-12-15 12:00:00');
    [$code, $sortie] = dtJouer(true, true);
    expect($code)->toBe(0);
    if ($refus === 'témoin') { // sans refus : vidée, et rien n'est retenu
        expect(dtLire($id)->charge)->toBe('{}')->and($sortie)->not->toContain('gardée(s)');

        return;
    }
    expect(dtValider(dtRecevoir($carnet, 2, 'nouvelle@example.test', null, $siren), $fiches[$siren]))->toBe(EnrichissementRefuse::OPPOSEE)
        ->and(dtLire($id))->toEqual($avant)->and($sortie)->toContain('1 ligne(s) gardée(s)');
})->with(['refusee', 'validee'])->with(['même SIREN' => B::SIREN, 'autre SIREN' => '732829320'])->with(['adresse', 'numéro', 'témoin']);

test('la version corrigée compte aussi : son adresse refusée garde la ligne entière', function () {
    $id = dtLigne('validee', '2025-01-01 12:00:00');
    B::dans($this->ws, fn () => DB::update('UPDATE reseau_enrichissements SET charge = charge || ?::jsonb WHERE id = ?', [json_encode(['personne_corrigee' => ['prenom' => 'Jeanne', 'nom' => 'Exemple', 'email' => 'corrigee@example.test']]), $id]));
    DB::table('opt_out')->insert(['scope' => 'business', 'source' => 'test', 'email_hash' => ListeSuppression::empreinte('corrigee@example.test')]);
    $avant = dtLire($id);
    expect(dtJouer(true, true)[1])->toContain('1 ligne(s) gardée(s)')->and(dtLire($id))->toEqual($avant);
});

test('refus illisibles : la ligne est gardée entière, comptée, et le passage continue', function () {
    $id = dtLigne('validee', '2025-01-01 12:00:00');
    $sansPersonne = dtLigne('refusee', '2025-01-01 12:00:00', personne: null);
    $avant = dtLire($id);
    DB::statement('ALTER TABLE opt_out RENAME TO opt_out_illisible');
    [$code, $sortie] = dtJouer(true, true);
    expect($code)->toBe(0)->and($sortie)->toContain('1 ligne(s) gardée(s)')->and(dtCompte($sortie, 'refusées'))->toBe(1)
        ->and(dtLire($id))->toEqual($avant)->and(dtLire($sansPersonne)->charge)->toBe('{}');
});

test('un refus porté par la fiche ou connu du seul journal ne se perd pas : la ligne est gardée, la personne retransmise reste refusée', function (string $refus, array $passages) {
    Carbon::setTestNow('2025-01-10 12:00:00');
    $e = B::fiche($this->ws);
    $autre = B::fiche($this->ws, ['siren' => '732829320', 'denomination' => 'Autre SAS']);
    $carnet = 'site:carnet-interlocuteur:' . Str::uuid();
    $id = dtRecevoir($carnet, 1, 'ancienne@example.test', '+33600000010', B::SIREN);
    expect(dtValider($id, $e))->toBe('acceptee');
    $fiche = (int) dtLire($id)->cible_contact_id;
    dtJournal($id, '2025-01-10 12:00:00', ['champ' => 'email', 'entite_id' => $fiche, 'valeur_avant' => 'journal@example.test', 'valeur_apres' => 'ancienne@example.test']);
    // Corrigée dans le CRM : la transmission ne dit plus ses coordonnées d'aujourd'hui.
    $changer = fn (array $v): int => B::dans($this->ws, fn (): int => DB::table('contacts')->where('id', $fiche)->update($v));
    $changer(['email' => 'actuelle@example.test', 'phone' => '+33600000020', 'person_key' => null]);
    $opposer = fn (array $v): bool => DB::table('opt_out')->insert($v + ['scope' => 'business', 'source' => 'test', 'reason' => 'gdpr_art21']);
    match ($refus) {
        'adresse actuelle' => $opposer(['email_hash' => ListeSuppression::empreinte('actuelle@example.test')]),
        'numéro actuel' => $opposer(['phone' => '+33600000020']),
        'mise à l’écart' => $changer(['metadata' => json_encode(['mis_a_l_ecart_le' => '2025-02-01'])]),
        'corbeille' => $changer(['deleted_at' => '2025-02-01 12:00:00']),
        'adresse du journal' => $opposer(['email_hash' => ListeSuppression::empreinte('journal@example.test')]),
        'témoin' => null,
    };
    $avant = [dtLire($id), B::journal($this->ws, (string) dtLire($id)->lot_id)];
    $valeurs = fn (): array => B::dans($this->ws, fn (): array => DB::table('reseau_enrichissements_journal')->where('champ', 'email')->pluck('valeur_avant')->all());

    $gardees = [];
    foreach ($passages as $quand) {
        Carbon::setTestNow($quand);
        $aBlanc = dtJouer()[1];
        [$code, $sortie] = dtJouer(true, true);
        $gardees[] = str_contains($sortie, '1 ligne(s) gardée(s)');
        expect($code)->toBe(0)->and(str_contains($aBlanc, '1 ligne(s) gardée(s)'))->toBe(end($gardees));
    }
    if ($refus === 'témoin') {
        // En un passage ou en deux : vidée. À 90 jours, l'effacement du journal n'a eu lieu qu'une fois prouvé qu'aucun refus ne touchait l'ancienne adresse.
        expect($valeurs())->toContain('[effacé]')->not->toContain('journal@example.test')->and($gardees)->not->toContain(true)->and(dtLire($id)->charge)->toBe('{}');

        return;
    }
    $retransmise = dtRecevoir($carnet, 2, 'troisieme@example.test', null, '732829320');
    expect(dtValider($retransmise, $autre))->toBe($refus === 'corbeille' ? EnrichissementRefuse::CONFLIT_IDENTIFIANT : EnrichissementRefuse::OPPOSEE)
        ->and(dtLire($id))->toEqual($avant[0])->and(B::journal($this->ws, (string) $avant[0]->lot_id))->toEqual($avant[1])->and($valeurs())->toContain('journal@example.test')->and($gardees)->not->toContain(false);
})->with(['adresse actuelle', 'numéro actuel', 'mise à l’écart', 'corbeille', 'adresse du journal', 'témoin'])->with(['à 12 mois' => [['2026-12-15 12:00:00']], 'à 90 jours, puis à 12 mois' => [['2025-06-15 12:00:00', '2026-12-15 12:00:00']]]);

test('témoin : validée avec sa fiche et son journal lisible, sans aucun refus, la ligne est vidée', function () {
    Carbon::setTestNow('2025-01-10 12:00:00');
    $e = B::fiche($this->ws);
    $id = dtRecevoir('site:carnet-interlocuteur:' . Str::uuid(), 1, 'ancienne@example.test', '+33600000010', B::SIREN);
    dtValider($id, $e);
    dtJournal($id, '2025-01-10 12:00:00');
    Carbon::setTestNow('2026-12-15 12:00:00');
    [$code, $sortie] = B::sousRls(fn (): array => dtJouer(true, true));
    expect($code)->toBe(0)->and($sortie)->not->toContain('gardée(s)')->and(dtLire($id)->charge)->toBe('{}')->and(dtCompte($sortie, 'validées'))->toBe(1)->and(dtCompte($sortie, 'journal'))->toBeGreaterThan(0);
});

test('autres refus que la validation connaît : la ligne est gardée entière', function (string $refus) {
    $id = dtLigne('refusee', '2026-01-01 12:00:00', $refus === 'fiche candidate absente' ? ['candidats' => B::candidats(999999991, 999999992)] : []);
    match ($refus) {
        'retirée du CRM' => B::dans($this->ws, fn () => DB::statement('INSERT INTO contacts_retires (workspace_id, siren, cle_nom) VALUES (?, ?, contacts_retires_empreinte(?, ?))', [$this->ws, B::SIREN, 'Jeanne', 'Exemple'])),
        'marque d’effacement et adresse refusée' => [dtMarquer($id, [0]), DB::table('opt_out')->insert(['scope' => 'business', 'source' => 'test', 'email_hash' => ListeSuppression::empreinte('jeanne@exemple.test')])],
        default => null,
    };
    $avant = dtLire($id);
    expect(dtJouer(true, true)[1])->toContain('1 ligne(s) gardée(s)')->and(dtLire($id))->toEqual($avant);
})->with(['retirée du CRM', 'fiche candidate absente', 'marque d’effacement et adresse refusée']);

test('journal effacé en partie, sans refus : la suite s’efface à son tour', function () {
    $id = dtLigne('validee', '2026-08-01 12:00:00');
    dtJournal($id, '2026-08-01 12:00:00', ['valeur_avant' => '[effacé]', 'valeur_apres' => '[effacé]']);
    dtJournal($id, '2026-08-02 12:00:00');
    [, $sortie] = dtJouer(true, true);
    expect(dtCompte($sortie, 'journal'))->toBe(1)->and($sortie)->not->toContain('gardée(s)');
});

test('la recherche des refus ne verrouille aucune fiche', function () {
    dtLigne('refusee', '2026-01-01 12:00:00');
    $fiches = [];
    DB::listen(function ($q) use (&$fiches): void {
        if (str_contains($q->sql, 'from "contacts"')) {
            $fiches[] = str_contains($q->sql, 'for update');
        }
    });
    dtJouer();
    expect($fiches)->not->toBe([])->not->toContain(true);
});

test('les numéros opposés ne sont relus qu’un nombre fixe de fois par lot, quel que soit le nombre de lignes', function (bool $ecrire) {
    config(['crm.purges_enabled' => true]);
    $compter = function (int $lignes) use ($ecrire): int {
        for ($i = 0; $i < $lignes; $i++) {
            dtLigne('refusee', '2026-01-01 12:00:00', personne: ['email' => "l{$lignes}x{$i}@example.test", 'telephone' => sprintf('+336000%05d', $lignes * 100 + $i)]);
        }
        $n = 0;
        DB::listen(function ($q) use (&$n): void {
            $n += preg_match('/from "?opt_out"?.*(regexp_replace\\(phone|phone_hash)/s', $q->sql);
        });
        $r = app(DureesTransmissions::class)->passer($this->ws, $ecrire);
        expect($r['refusees'])->toBeGreaterThanOrEqual($lignes)->and($r['gardees'])->toBe(0);

        return $n;
    };
    expect($compter(2))->toBeLessThanOrEqual(4)->and($compter(12))->toBeLessThanOrEqual(4);
})->with(['à blanc' => false, 'en écriture' => true]);

test('la photo des numéros opposés refuse ce que la validation refuse : toutes écritures, toutes portées, registre, champ à plusieurs numéros', function (string $cas) {
    $id = dtLigne('refusee', '2026-01-01 12:00:00', personne: ['email' => null, 'telephone' => '06 00 00 00 51']);
    $opposer = fn (array $v): bool => DB::table('opt_out')->insert($v + ['scope' => 'business', 'source' => 'test']);
    match ($cas) {
        'international' => $opposer(['phone' => '0033600000051']),
        'autre portée' => $opposer(['phone' => '+33600000051', 'scope' => 'vivier']),
        'deux numéros' => $opposer(['phone' => '06 00 00 00 50 / 51']),
        'empreinte seule' => $opposer(['phone_hash' => EmpreinteTelephone::de('0600000051')]),
        'registre' => B::dans($this->ws, fn () => DB::table('envoi_oppositions_registre')->insert(['workspace_id' => $this->ws, 'portee' => 'telephone', 'empreinte' => EmpreinteTelephone::de('0600000051'), 'valeur_chiffree' => 'fictive', 'motif' => 'test', 'auteur' => 'test'])),
        'témoin' => $opposer(['phone' => '+33600000052']),
    };
    $sortie = B::sousRls(fn (): array => dtJouer(true, true))[1];
    expect(str_contains($sortie, '1 ligne(s) gardée(s)'))->toBe($cas !== 'témoin')->and(dtLire($id)->charge === '{}')->toBe($cas === 'témoin');
})->with(['international', 'autre portée', 'deux numéros', 'empreinte seule', 'registre', 'témoin']);

test('refus écrit juste après la lecture des numéros opposés : le lot le voit avant d’écrire ; une ligne sans personne est vidée quand même', function () {
    config(['crm.purges_enabled' => true]);
    $id = dtLigne('refusee', '2026-01-01 12:00:00');
    $sansPersonne = dtLigne('refusee', '2026-01-01 12:00:00', personne: null);
    $fait = false;
    DB::listen(function ($q) use (&$fait): void {
        if (! $fait && str_contains($q->sql, 'AS chiffres from "opt_out"')) {
            $fait = DB::table('opt_out')->insert(['scope' => 'business', 'source' => 'test', 'phone' => '0600000000']);
        }
    });
    $n = app(DureesTransmissions::class)->passer($this->ws, true);
    expect($fait)->toBeTrue()->and($n)->toMatchArray(['refusees' => 1, 'gardees' => 1])->and(dtLire($id)->charge)->not->toBe('{}')->and(dtLire($sansPersonne)->charge)->toBe('{}');
});

test('un lot lent rend le verrou de l’espace et le suivant reprend, rien n’est sauté ; un refus d’un tiers arrivé pendant le premier ne garde que celui-là', function (bool $refus) {
    config(['crm.purges_enabled' => true]);
    foreach (range(1, 5) as $i) {
        dtLigne('refusee', '2026-01-01 12:00:00');
    }
    $debuts = [];
    DB::listen(function ($q) use (&$debuts, &$refus): void {
        if (str_contains($q->sql, 'pg_advisory_xact_lock')) {
            $debuts[] = microtime(true);
        } elseif (str_contains($q->sql, 'from "companies"')) {
            usleep(800_000);
            $refus = $refus && ! DB::table('opt_out')->insert(['scope' => 'business', 'source' => 'test', 'phone' => '0600000099']);
        }
    });
    $attendu = $refus;
    $n = app(DureesTransmissions::class)->passer($this->ws, true);
    $durees = array_map(static fn (float $a, float $b): float => $b - $a, array_slice($debuts, 0, -1), array_slice($debuts, 1));
    expect($n['refusees'] + $n['gardees'])->toBe(5)->and($n['refusees'])->toBeGreaterThan(0)->and($n['gardees'] > 0)->toBe($attendu)
        ->and(max($durees))->toBeLessThan(DureesTransmissions::SECONDES + 1.5);
})->with(['sans refus' => false, 'refus d’un tiers' => true]);

test('au vidage, les fiches d’un autre nom déjà notées restent, celles de chaque adresse de la ligne s’y ajoutent', function () {
    $id = dtLigne('refusee', '2026-01-01 12:00:00');
    $presse = fn (string $nom, string $email): string => 'presse:' . B::dans($this->ws, fn () => DB::table('journalists')->insertGetId(['workspace_id' => $this->ws, 'first_name' => 'Paul', 'last_name' => $nom, 'email' => $email, 'created_at' => now(), 'updated_at' => now()]));
    [$recue, $corrigee] = [$presse('Voisin', 'jeanne@exemple.test'), $presse('Autre', 'corrigee@example.test')];
    $presse('Loin', 'ailleurs@example.test');
    B::dans($this->ws, fn () => DB::table('journalists')->insert(['workspace_id' => $this->ws, 'first_name' => 'Jeanne', 'last_name' => 'Exemple', 'email' => 'jeanne@exemple.test', 'created_at' => now(), 'updated_at' => now()])); // elle-même
    B::dans($this->ws, fn () => DB::update('UPDATE reseau_enrichissements SET charge = charge || ?::jsonb WHERE id = ?', [json_encode(['fiches_d_un_autre_nom' => ['candidature:7'],
        'personne_corrigee' => ['prenom' => 'Jeanne', 'nom' => 'Exemple', 'email' => 'Corrigee@example.test']]), $id]));
    B::sousRls(fn (): array => dtJouer(true, true));
    expect(json_decode(dtLire($id)->charge, true))->toBe(['fiches_d_un_autre_nom' => ['candidature:7', $recue, $corrigee]]);
});

test('fiches de l’adresse illisibles : la ligne est gardée entière, l’espace reste le bon et le passage continue', function () {
    $id = dtLigne('refusee', '2026-01-01 12:00:00');
    $sansPersonne = dtLigne('refusee', '2026-01-01 12:00:00', personne: null);
    $avant = dtLire($id);
    DB::statement('ALTER TABLE candidates RENAME TO candidates_illisibles');
    [$code, $sortie] = B::sousRls(fn (): array => dtJouer(true, true));
    expect($code)->toBe(0)->and($sortie)->toContain('1 ligne(s) gardée(s)')->and(dtLire($id))->toEqual($avant)->and(dtLire($sansPersonne)->charge)->toBe('{}');
});

test('gardée à cause d’un refus sans rapport, la ligne garde son journal : la relance suivante la vide', function (string $statut) {
    config(['crm.purges_enabled' => true]);
    $id = dtLigne($statut, '2025-01-01 12:00:00');
    $journal = dtJournal($id, '2025-01-01 12:00:00', ['champ' => 'email', 'valeur_avant' => 'journal@example.test', 'valeur_apres' => 'jeanne@exemple.test']);
    $avant = [dtLire($id), dtLire($journal, 'reseau_enrichissements_journal')];
    $fait = false;
    DB::listen(function ($q) use (&$fait): void {
        if (! $fait && str_contains($q->sql, 'AS chiffres from "opt_out"')) {
            $fait = DB::table('opt_out')->insert(['scope' => 'business', 'source' => 'test', 'phone' => '0600000099']);
        }
    });
    $passer = fn (): array => app(DureesTransmissions::class)->passer($this->ws, true);
    expect($passer())->toMatchArray(['validees' => 0, 'refusees' => 0, 'journal' => 0, 'gardees' => 1])->and([dtLire($id), dtLire($journal, 'reseau_enrichissements_journal')])->toEqual($avant)
        ->and($passer())->toMatchArray([$statut . 's' => 1, 'journal' => 1, 'gardees' => 0])->and(dtLire($id)->charge)->toBe('{}');
})->with(['validee', 'refusee']);

/** Validée le 10/01/2025 : la ligne a remplacé cette coordonnée d'une fiche. @return array{0: int, 1: int} ligne, journal */
function dtRemplacante(string $champ = 'email'): array
{
    $id = dtLigne('validee', '2025-01-10 12:00:00');

    return [$id, dtJournal($id, '2025-01-10 12:00:00', ['champ' => $champ, 'valeur_avant' => $champ === 'email' ? 'journal@example.test' : '0600000077', 'valeur_apres' => $champ === 'email' ? 'jeanne@exemple.test' : '0600000000'])];
}

/** @return array{validees: int, journal: int, gardees: int} un passage qui écrit, à cette date, sous le rôle de l'application */
function dtPasser(string $quand): array
{
    Carbon::setTestNow($quand);
    config(['crm.purges_enabled' => true]);

    return array_intersect_key(B::sousRls(fn (): array => app(DureesTransmissions::class)->passer(test()->ws, true)), ['validees' => 1, 'journal' => 1, 'gardees' => 1]);
}

test('coordonnée remplacée : le journal vidé à 90 jours sans refus, la ligne est vidée à 12 mois, sans rien laisser', function (string $champ) {
    [$id, $journal] = dtRemplacante($champ);
    $avant = dtLire($id);
    expect(dtPasser('2025-06-15 12:00:00'))->toBe(['validees' => 0, 'journal' => 1, 'gardees' => 0])->and(dtLire($journal, 'reseau_enrichissements_journal')->valeur_avant)->toBe('[effacé]')
        ->and(dtLire($id)->charge)->not->toContain('journal@example.test')->not->toContain('0600000077')->and(dtLire($id)->updated_at)->toBe($avant->updated_at);
    expect(dtPasser('2025-07-15 12:00:00'))->toBe(['validees' => 0, 'journal' => 0, 'gardees' => 0])
        ->and(dtPasser('2026-12-15 12:00:00'))->toBe(['validees' => 1, 'journal' => 0, 'gardees' => 0])->and(dtLire($id)->charge)->toBe('{}');
})->with(['email', 'phone']);

test('coordonnée remplacée : un refus connu à 90 jours garde la ligne et son journal, encore à 12 mois', function (string $champ) {
    [$id, $journal] = dtRemplacante($champ);
    DB::table('opt_out')->insert(['scope' => 'business', 'source' => 'test'] + ($champ === 'email' ? ['email_hash' => ListeSuppression::empreinte('journal@example.test')] : ['phone' => '+33600000077']));
    $avant = [dtLire($id), dtLire($journal, 'reseau_enrichissements_journal')];
    expect(dtPasser('2025-06-15 12:00:00'))->toBe(['validees' => 0, 'journal' => 0, 'gardees' => 1])->and(dtPasser('2026-12-15 12:00:00'))->toBe(['validees' => 0, 'journal' => 0, 'gardees' => 1])
        ->and([dtLire($id), dtLire($journal, 'reseau_enrichissements_journal')])->toEqual($avant);
})->with(['email', 'phone']);

test('coordonnée remplacée : un refus arrivé après les 90 jours sur ce que la ligne dit encore la garde entière', function () {
    [$id] = dtRemplacante();
    dtPasser('2025-06-15 12:00:00');
    DB::table('opt_out')->insert(['scope' => 'business', 'source' => 'test', 'email_hash' => ListeSuppression::empreinte('jeanne@exemple.test')]);
    $avant = dtLire($id);
    expect(dtPasser('2026-12-15 12:00:00'))->toBe(['validees' => 0, 'journal' => 0, 'gardees' => 1])->and(dtLire($id))->toEqual($avant);
});

test('coordonnée remplacée : une valeur effacée hors de ce contrôle, avant ou après lui, reste un doute et garde la ligne', function (string $quand) {
    [$id] = dtRemplacante();
    $aLaMain = fn (string $le): int => dtJournal($id, $le, ['champ' => 'email', 'valeur_avant' => '[effacé]', 'valeur_apres' => '[effacé]']);
    $quand === 'avant' && $aLaMain('2025-01-10 12:00:00');
    expect(dtPasser('2025-06-15 12:00:00')['journal'])->toBe(1);
    $quand === 'après' && $aLaMain('2025-06-20 12:00:00');
    expect(dtPasser('2026-12-15 12:00:00'))->toBe(['validees' => 0, 'journal' => 0, 'gardees' => 1])->and(dtLire($id)->charge)->toContain('Jeanne');
})->with(['avant', 'après']);

test('coordonnée remplacée : le contrôle à 90 jours ne vaut pas pour un geste plus récent, effacé ensuite sans lui', function () {
    [$id] = dtRemplacante();
    dtJournal($id, '2025-06-01 12:00:00', ['champ' => 'email', 'valeur_avant' => 'recente@example.test', 'valeur_apres' => 'jeanne@exemple.test']);
    expect(dtPasser('2025-06-15 12:00:00')['journal'])->toBe(1);
    DB::select("SELECT reseau_enrichissements_journal_effacer('2025-06-10 12:00:00'::timestamptz, ?::bigint)", [$id]);
    expect(dtPasser('2026-12-15 12:00:00'))->toBe(['validees' => 0, 'journal' => 0, 'gardees' => 1])->and(dtLire($id)->charge)->toContain('Jeanne');
});
