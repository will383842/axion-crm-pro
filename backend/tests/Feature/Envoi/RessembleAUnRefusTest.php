<?php

use App\Crm\Doublons\FusionFiches;
use App\Crm\Doublons\Rapprochement;
use App\Crm\FichesProtegees;
use App\Crm\Rgpd\MiseAEcart;
use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Campagnes\SelectionDestinataires;
use App\Envoi\Campagnes\SelectionRefusee;
use App\Envoi\Conformite\RegistreOppositionLinkedin;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\PasserelleLocale;
use App\Envoi\Reglages\DepotReglages;
use App\Envoi\Sequence\Inscriptions;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Envoi\Sequence\Sequenceur;
use App\Envoi\Sequence\SourceExpeditionDb;
use App\Envoi\Simulateur\FauxServeurEnvoi;
use App\Socle\Espace\FonctionsEspace;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Support\AuteurRegistre;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

/*
 * Recette D3 : une personne qui a refusé n'est pas recontactée à une autre adresse, par une fiche en double. Au doute l'envoi est retenu,
 * jamais inscrit comme un refus. Vraies classes, rôle applicatif (RLS), serveur d'envoi simulé. Données inventées.
 */
uses(TestCase::class, RefreshDatabase::class)->group('envoi');

const RUR_TEL = '+33 6 39 98 00 01';
const RUR_PROFIL = 'https://www.linkedin.com/in/zoe-fictif-1a2b3c/';

beforeEach(function () {
    $this->lundi = new DateTimeImmutable('2026-11-16 10:00:00', new DateTimeZone('Europe/Paris'));
    config(['envoi.cle_desinscription' => str_repeat('k', 40), 'envoi.desinscription_hote' => 'app', 'envoi.desinscription_hotes' => ['app' => 'https://app.example.test', 'api' => 'https://api.example.test'], 'envoi.liens.domaines_clients' => []]);
    $this->ws = AuteurRegistre::espace('zz-rur');
    FonctionsEspace::regler($this->ws, 'federations', true);
    (new DepotSocleDb)->eteindreTemoins($this->ws, 'test');
    WorkspaceContext::set($this->ws);
    app(DepotReglages::class)->enregistrerIdentite($this->ws, ['raison_sociale' => 'ZZ Expediteur', 'forme' => 'SAS', 'adresse_postale' => '1 rue de l\'Exemple, 00000 Ville-Test',
        'signature' => 'Equipe ZZ', 'lien_rendez_vous' => null, 'bloc_information' => 'Source publique (article 14 du RGPD).'], 'test');
    DB::table('envoi_domaines')->insert(['workspace_id' => $this->ws, 'nom' => 'zz-a.example.test', 'achete_le' => '2026-01-01', 'flux' => 'prospection']);
    DB::table('envoi_boites')->insert(['workspace_id' => $this->ws, 'adresse' => 'contact@zz-a.example.test', 'hote' => 'imap.example.test', 'port' => 587, 'identifiants_chiffres' => 'x']);
    $this->faux = new FauxServeurEnvoi;
});

afterEach(fn () => WorkspaceContext::clear());

function rurApp(string $ws, Closure $f): mixed
{
    WorkspaceContext::set($ws);
    DB::statement('SET ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
    try {
        return $f();
    } finally {
        DB::statement('RESET ROLE');
    }
}

/** @param  array<string, mixed>  $contact */
function rurPersonne(object $t, string $email, array $contact = [], ?string $ws = null): int
{
    $ws ??= $t->ws;
    $avant = $t->lundi->modify('-3 days')->format('c');
    $e = F::fiche($ws, 'ZZ Entreprise', ['country_code' => 'FR', 'first_info_at' => $avant]);
    F::lier($ws, $e, F::tag($ws, FichesProtegees::TAG_FEDERATIONS));

    return (int) DB::table('contacts')->insertGetId($contact + ['workspace_id' => $ws, 'company_id' => $e, 'first_name' => 'Zoé', 'last_name' => 'Fictif-Essai', 'email' => $email,
        'email_status' => 'valid', 'created_at' => $avant, 'first_info_at' => $avant]);
}

function rurStop(string $email): void
{
    DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte($email), 'source' => 'test', 'created_at' => now()]);
}

/** @return array{retenus: int, ressemble: int, opposition: int} */
function rurLot(object $t, int ...$contacts): array
{
    $liste = (int) DB::table('listes_manuelles')->insertGetId(['workspace_id' => $t->ws, 'nom' => 'Liste ' . Str::random(6)]);
    foreach ($contacts as $c) {
        DB::table('listes_manuelles_membres')->insert(['workspace_id' => $t->ws, 'liste_id' => $liste, 'contact_id' => $c, 'origine' => 'coche']);
    }
    $campagne = app(DepotCampagnes::class)->creer($t->ws, 'Campagne fictive', ['type' => 'liste', 'reference' => (string) $liste, 'libelle' => 'Cible fictive'], [], 1, [], 'test');
    $n = rurApp($t->ws, fn () => (new SelectionDestinataires)->lot($t->ws, $campagne, 'entreprises'))->compteurs;
    expect($n['membres'])->toBe($n['retenus'] + array_sum(array_map(fn (string $m): int => $n[$m], SelectionDestinataires::MOTIFS)));

    return ['retenus' => $n['retenus'], 'ressemble' => $n['ressemble_a_un_refus'] ?? 0, 'opposition' => $n['opposition']];
}

function rurInscrire(object $t, int $contact, int $etapes = 1): string
{
    $email = (string) DB::table('contacts')->where('id', $contact)->value('email');
    $s = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $s, 'workspace_id' => $t->ws, 'nom' => 'Séquence ZZ', 'fenetre_debut' => 9, 'fenetre_fin' => 17]);
    foreach (range(1, $etapes) as $rang) {
        DB::table('envoi_sequence_etapes')->insert(['workspace_id' => $t->ws, 'sequence_id' => $s, 'rang' => $rang, 'delai_jours_ouvres' => $rang - 1, 'sujet' => 'Sujet', 'corps' => "Corps {$rang} {$s}"]);
    }
    DB::table('envoi_verdicts_adresse')->insert(['workspace_id' => $t->ws, 'empreinte_adresse' => ListeSuppression::empreinte($email), 'verdict' => 'valide', 'verifie_le' => $t->lundi->modify('-2 days')->format('c'), 'source' => 'test']);

    return (new Inscriptions(new LecteurFicheDb))->inscrire($t->ws, $s, $contact, $t->lundi);
}

/** @return array<string, int> */
function rurCycle(object $t, ?DateTimeImmutable $quand = null): array
{
    $quand ??= $t->lundi;
    DB::table('envoi_domaines')->where('workspace_id', $t->ws)->update(array_fill_keys(['dmarc_verifie_le', 'spf_verifie_le', 'dkim_verifie_le'], $quand->format('c')));

    return rurApp($t->ws, function () use ($t, $quand): array {
        $p = new PasserelleLocale($t->faux, new DepotSocleDb, true, 300, fn () => $quand, $t->ws, 300, fn () => WorkspaceContext::current());

        return app(SourceExpeditionDb::class)->sequenceurPour($t->ws, $p, new LecteurFicheDb, 'prospection')->executer($t->ws, $quand);
    });
}

/** Tout ce qui peut porter un refus : ne doit pas bouger quand on retient sur un doute. */
function rurRegistres(): array
{
    return array_map(fn (string $t): int => DB::table($t)->count(), ['opt_out', 'envoi_oppositions', 'envoi_oppositions_registre', 'envoi_oppositions_linkedin', 'email_suppressions', 'envoi_inscriptions_evenements']);
}

dataset('rur_memes', [
    'même nom, même numéro écrit autrement' => [['phone' => '0639980001']],
    'nom et prénom inversés, sans accent ni trait d\'union' => [['first_name' => 'FICTIF ESSAI', 'last_name' => 'Zoe', 'phone' => '06.39.98.00.01']],
    'initiale du prénom' => [['first_name' => 'Z.', 'phone' => RUR_TEL]],
    'numéro parmi deux dans le champ' => [['phone' => '01 99 00 00 70 / 06 39 98 00 01']],
    'même profil LinkedIn, sans numéro, autre nom' => [['last_name' => 'Marital', 'linkedin_url' => 'http://fr.linkedin.com/in/Zoe-Fictif-1a2b3c?trk=x']],
]);

test('fiche en double d\'une personne opposée : retenue à la sélection et au départ, comptée à part, aucun refus inscrit', function (array $double) {
    rurPersonne($this, 'zoe@ancienne.example.test', ['phone' => RUR_TEL, 'linkedin_url' => RUR_PROFIL]);
    $c = rurPersonne($this, 'z.fictif@nouvelle.example.test', $double);
    $temoin = rurPersonne($this, 't@temoin.example.test', ['last_name' => 'Temoin']);
    rurStop('zoe@ancienne.example.test');
    $avant = rurRegistres();

    expect(rurLot($this, $c, $temoin))->toBe(['retenus' => 1, 'ressemble' => 1, 'opposition' => 0]);
    $ins = rurInscrire($this, $c);
    expect(rurCycle($this))->toBe([Sequenceur::REFUSE => 1])->and($this->faux->appels)->toBe(0)->and(rurRegistres())->toBe($avant)
        ->and(DB::table('envoi_inscriptions')->where('id', $ins)->value('motif_arret'))->toBe('garde:ressemble_a_un_refus');
})->with('rur_memes');

dataset('rur_autres', [
    'homonyme sans autre lien' => [['phone' => '+33 6 39 98 00 99']],
    'homonyme sans numéro' => [[]],
    'standard partagé, autre nom' => [['first_name' => 'Noé', 'last_name' => 'Collegue', 'phone' => RUR_TEL]],
    'même page d\'entreprise au lieu d\'un profil' => [['last_name' => 'Autre', 'linkedin_url' => 'https://www.linkedin.com/company/zz-fictif']],
]);

test('homonyme, collègue au même standard : servis normalement', function (array $autre) {
    rurPersonne($this, 'zoe@ancienne.example.test', ['phone' => RUR_TEL, 'linkedin_url' => RUR_PROFIL]);
    rurPersonne($this, 'page@ancienne.example.test', ['last_name' => 'Page', 'linkedin_url' => 'https://www.linkedin.com/company/zz-fictif']);
    $c = rurPersonne($this, 'autre@nouvelle.example.test', $autre);
    rurStop('zoe@ancienne.example.test');
    rurStop('page@ancienne.example.test');

    expect(rurLot($this, $c)['retenus'])->toBe(1);
    rurInscrire($this, $c);
    expect(rurCycle($this))->toBe([Sequenceur::ENVOYE => 1]);
})->with('rur_autres');

test('« ß » et « ss » au même numéro : deux personnes', function (string $opposee, string $autre, bool $retenue) {
    rurPersonne($this, 'a@ancienne.example.test', ['last_name' => $opposee, 'phone' => RUR_TEL]);
    $c = rurPersonne($this, 'b@nouvelle.example.test', ['last_name' => $autre, 'phone' => RUR_TEL]);
    rurStop('a@ancienne.example.test');

    expect(rurLot($this, $c)['ressemble'])->toBe($retenue ? 1 : 0);
})->with([['Strauß', 'Strauss', false], ['Strauss', 'Strauß', false], ['Strauß', 'STRAUẞ', true]]);

test('personne opposée d\'un autre espace : aucun effet, sous la RLS', function () {
    $autre = F::espace('zz-rur-autre');
    rurPersonne($this, 'zoe@ancienne.example.test', ['phone' => RUR_TEL, 'linkedin_url' => RUR_PROFIL], $autre);
    rurStop('zoe@ancienne.example.test');
    $c = rurPersonne($this, 'z@nouvelle.example.test', ['phone' => RUR_TEL, 'linkedin_url' => RUR_PROFIL]);

    expect(rurLot($this, $c)['retenus'])->toBe(1);
    rurInscrire($this, $c);
    expect(rurCycle($this))->toBe([Sequenceur::ENVOYE => 1]);
});

/** Les autres façons de refuser. */
dataset('rur_refus', [
    'effacée : à la corbeille, marquée' => [fn (object $t, int $id) => MiseAEcart::contacts([$id], MiseAEcart::MOTIF_EFFACEMENT), true],
    'effacement demandé, en cours' => [fn (object $t) => DB::table('rgpd_requests')->insert(['workspace_id' => $t->ws, 'type' => 'erasure', 'status' => 'pending', 'subject_email' => 'zoe@ancienne.example.test']), true],
    'opposition art. 21' => [fn (object $t) => DB::table('rgpd_requests')->insert(['workspace_id' => $t->ws, 'type' => 'opposition', 'status' => 'done', 'subject_email' => 'zoe@ancienne.example.test']), true],
    'profil LinkedIn opposé' => [fn (object $t) => (new RegistreOppositionLinkedin)->inscrire($t->ws, RUR_PROFIL, 'test', 'test', 'manuel'), true],
    'opposition levée (demande rejetée)' => [fn (object $t) => DB::table('rgpd_requests')->insert(['workspace_id' => $t->ws, 'type' => 'opposition', 'status' => 'rejected', 'subject_email' => 'zoe@ancienne.example.test']), false],
    'simple demande d\'accès' => [fn (object $t) => DB::table('rgpd_requests')->insert(['workspace_id' => $t->ws, 'type' => 'access', 'status' => 'pending', 'subject_email' => 'zoe@ancienne.example.test']), false],
    'téléphone seul' => [fn (object $t, int $id) => DB::table('contacts')->where('id', $id)->update(['metadata' => '{"telephone_ecarte_le":"2026-11-01"}']), false],
    'simple rebond' => [fn () => ListeSuppression::inscrire('zoe@ancienne.example.test', ListeSuppression::REBOND_DUR, 'test'), false],
    'domaine de l\'organisation' => [fn (object $t) => F::opposerDomaine($t->ws, 'ancienne.example.test'), false],
]);

test('ce qui vaut un refus de la personne, et ce qui n\'en est pas un', function (Closure $refuser, bool $retenue) {
    $id = rurPersonne($this, 'zoe@ancienne.example.test', ['phone' => RUR_TEL, 'linkedin_url' => RUR_PROFIL]);
    $c = rurPersonne($this, 'z@nouvelle.example.test', ['phone' => RUR_TEL]);
    $refuser($this, $id);

    expect(rurLot($this, $c)['ressemble'])->toBe($retenue ? 1 : 0);
    rurInscrire($this, $c);
    expect(rurCycle($this))->toBe([$retenue ? Sequenceur::REFUSE : Sequenceur::ENVOYE => 1]);
})->with('rur_refus');

test('opposition levée : la même personne redevient joignable', function () {
    rurPersonne($this, 'zoe@ancienne.example.test', ['phone' => RUR_TEL]);
    $c = rurPersonne($this, 'z@nouvelle.example.test', ['phone' => RUR_TEL]);
    $demande = DB::table('rgpd_requests')->insertGetId(['workspace_id' => $this->ws, 'type' => 'opposition', 'status' => 'pending', 'subject_email' => 'zoe@ancienne.example.test']);
    expect(rurLot($this, $c)['ressemble'])->toBe(1);
    DB::table('rgpd_requests')->where('id', $demande)->update(['status' => 'rejected']);

    expect(rurLot($this, $c)['retenus'])->toBe(1);
});

test('opposée connue d\'une autre table (lettre), sans fiche contact : retenue', function () {
    DB::table('personnes')->insert(['workspace_id' => $this->ws, 'person_key' => 'zz-cle', 'email_hash' => ListeSuppression::empreinte('zoe@ancienne.example.test'), 'first_name' => 'Zoé', 'last_name' => 'Fictif Essai',
        'phone' => RUR_TEL, 'premiere_source' => 'test', 'premiere_source_at' => now(), 'legal_basis' => 'consent', 'opposition_at' => now()]);
    $c = rurPersonne($this, 'z@nouvelle.example.test', ['phone' => RUR_TEL]);

    expect(rurLot($this, $c)['ressemble'])->toBe(1);
});

test('fiches fusionnées : le refus de l\'homonyme absorbé retient la fiche gardée, même sans numéro commun', function () {
    [$garde, $absorbee] = [F::sansSiren($this->ws, 'ZZ Jumelle', ['country_code' => 'FR']), F::sansSiren($this->ws, 'ZZ Jumelle', ['country_code' => 'FR'])];
    F::lier($this->ws, $garde, F::tag($this->ws, FichesProtegees::TAG_FEDERATIONS));
    $c = F::contact($this->ws, $garde, 'Zoé', 'Fictif', ['email' => 'zoe@ancienne.example.test', 'first_info_at' => $this->lundi->modify('-3 days')]);
    F::contact($this->ws, $absorbee, 'Zoé', 'Fictif', ['email' => 'zoe@ancienne.example.test']);
    app(FusionFiches::class)->fusionner($this->ws, $garde, $absorbee, Rapprochement::NOM_CP, FusionFiches::MODE_MANUEL);
    DB::table('contacts')->where('id', $c)->update(['email' => 'z@nouvelle.example.test']);
    expect(rurLot($this, $c)['ressemble'])->toBe(0);
    rurStop('zoe@ancienne.example.test');

    expect(rurLot($this, $c)['ressemble'])->toBe(1);
});

test('relance : le STOP donné entre-temps à l\'autre adresse la retient', function (bool $stop) {
    rurPersonne($this, 'zoe@ancienne.example.test', ['phone' => RUR_TEL]);
    $ins = rurInscrire($this, rurPersonne($this, 'z@nouvelle.example.test', ['phone' => RUR_TEL]), 2);
    expect(rurCycle($this))->toBe([Sequenceur::ENVOYE => 1]);
    $stop && rurStop('zoe@ancienne.example.test');
    $quand = (new DateTimeImmutable((string) DB::table('envoi_inscriptions')->where('id', $ins)->value('prochaine_echeance')))->modify('+1 minute');

    expect(rurCycle($this, $quand))->toBe([$stop ? Sequenceur::REFUSE : Sequenceur::ENVOYE => 1])->and($this->faux->appels)->toBe($stop ? 1 : 2);
})->with([true, false]);

test('un cycle ne cherche les autres fiches qu\'une fois, et un collègue n\'est pas arrêté par un doute', function () {
    rurPersonne($this, 'zoe@ancienne.example.test', ['phone' => RUR_TEL]);
    rurStop('zoe@ancienne.example.test');
    $c = rurPersonne($this, 'z@nouvelle.example.test', ['phone' => RUR_TEL]);
    $collegue = F::contact($this->ws, (int) DB::table('contacts')->where('id', $c)->value('company_id'), 'Noé', 'Collegue', ['email' => 'noe@nouvelle.example.test', 'phone' => '+33 6 39 98 00 42', 'email_status' => 'valid', 'created_at' => $this->lundi->modify('-3 days'), 'first_info_at' => $this->lundi->modify('-3 days')]);
    array_map(fn (int $id): string => rurInscrire($this, $id), [$c, $collegue]);
    $lectures = 0;
    DB::listen(function ($q) use (&$lectures): void {
        $lectures += str_contains($q->sql, 'contacts_portant_identite') ? 1 : 0;
    });

    expect(rurCycle($this))->toEqualCanonicalizing([Sequenceur::REFUSE => 1, Sequenceur::ENVOYE => 1])->and($lectures)->toBe(1);
});

/*
 * Suites de la relecture de #1331.
 */

/** @param  array<string, mixed>  $ligne */
function rurJournaliste(object $t, array $ligne): void
{
    DB::table('journalists')->insert($ligne + ['workspace_id' => $t->ws, 'first_name' => 'Zoé', 'last_name' => 'Fictif-Essai', 'created_at' => now()]);
}

/** @param  array<string, mixed>  $ligne */
function rurLettre(object $t, array $ligne): void
{
    DB::table('personnes')->insert($ligne + ['workspace_id' => $t->ws, 'person_key' => 'zz-' . Str::random(8), 'first_name' => 'Zoé', 'last_name' => 'Fictif-Essai',
        'premiere_source' => 'test', 'premiere_source_at' => now(), 'legal_basis' => 'consent']);
}

test('journaliste ou abonné trouvé par son numéro ou son profil : le refus de la fiche contact reliée compte aussi', function (Closure $relier) {
    // La fiche reliée ne partage rien avec le contact : ni numéro, ni profil, ni adresse.
    $reliee = rurPersonne($this, 'zoe@ancienne.example.test');
    $relier($this, $reliee);
    $c = rurPersonne($this, 'z@nouvelle.example.test', ['phone' => RUR_TEL, 'linkedin_url' => RUR_PROFIL]);
    expect(rurLot($this, $c)['retenus'])->toBe(1); // reliée, mais sans refus
    rurStop('zoe@ancienne.example.test');
    $avant = rurRegistres();

    expect(rurLot($this, $c))->toBe(['retenus' => 0, 'ressemble' => 1, 'opposition' => 0]);
    rurInscrire($this, $c);
    expect(rurCycle($this))->toBe([Sequenceur::REFUSE => 1])->and($this->faux->appels)->toBe(0)->and(rurRegistres())->toBe($avant);
})->with([
    'journaliste, par le numéro' => [fn (object $t, int $id) => rurJournaliste($t, ['phone' => '06 39 98 00 01', 'contact_id' => $id])],
    'journaliste, par le profil' => [fn (object $t, int $id) => rurJournaliste($t, ['linkedin_slug' => 'zoe-fictif-1a2b3c', 'contact_id' => $id])],
    'abonné de la lettre, par le numéro' => [fn (object $t, int $id) => rurLettre($t, ['phone' => '0639980001', 'contact_id' => $id])],
]);

test('même portable et nom contenu dans l\'autre : un doute, donc retenu ; compté, jamais inscrit comme un refus', function (array $opposee, array $autre) {
    rurPersonne($this, 'zoe@ancienne.example.test', $opposee + ['phone' => RUR_TEL]);
    $c = rurPersonne($this, 'z@nouvelle.example.test', $autre + ['phone' => '0639980001']);
    rurStop('zoe@ancienne.example.test');
    $avant = rurRegistres();

    expect(rurLot($this, $c))->toBe(['retenus' => 0, 'ressemble' => 1, 'opposition' => 0]);
    rurInscrire($this, $c);
    expect(rurCycle($this))->toBe([Sequenceur::REFUSE => 1])->and($this->faux->appels)->toBe(0)->and(rurRegistres())->toBe($avant);
})->with([
    'nom marital ajouté' => [['last_name' => 'Fictif'], ['last_name' => 'Fictif-Marital']],
    'nom marital retiré' => [['last_name' => 'Fictif-Marital'], ['last_name' => 'Fictif']],
    'titre devant le nom' => [['last_name' => 'Fictif'], ['first_name' => 'Dr Zoé', 'last_name' => 'Fictif']],
    'titre et initiale' => [['last_name' => 'Fictif'], ['first_name' => 'Dr Z.', 'last_name' => 'Fictif']],
    'titre à la place du prénom' => [['last_name' => 'Fictif'], ['first_name' => 'Dr', 'last_name' => 'Fictif']],
    'nom de famille seul' => [['last_name' => 'Fictif'], ['first_name' => null, 'last_name' => 'FICTIF']],
    '« ß » des deux côtés, nom marital' => [['last_name' => 'Strauß'], ['last_name' => 'Strauß-Marital']],
    'portable d\'outre-mer' => [['last_name' => 'Fictif', 'phone' => '+262 692 00 00 01'], ['last_name' => 'Fictif-Marital', 'phone' => '0692 00 00 01']],
]);

test('nom contenu dans l\'autre, sans même portable ou avec un autre mot : deux personnes, servies', function (array $opposee, array $autre) {
    rurPersonne($this, 'zoe@ancienne.example.test', $opposee + ['phone' => RUR_TEL]);
    $c = rurPersonne($this, 'z@nouvelle.example.test', $autre + ['phone' => RUR_TEL]);
    rurStop('zoe@ancienne.example.test');

    expect(rurLot($this, $c)['retenus'])->toBe(1);
})->with([
    'standard fixe partagé' => [['last_name' => 'Fictif', 'phone' => '01 99 00 00 70'], ['last_name' => 'Fictif-Marital', 'phone' => '01 99 00 00 70']],
    'autre portable' => [['last_name' => 'Fictif'], ['last_name' => 'Fictif-Marital', 'phone' => '06 39 98 00 02']],
    'même famille, autre prénom' => [['last_name' => 'Fictif'], ['first_name' => 'Noé', 'last_name' => 'Fictif-Marital']],
    'seule une initiale en commun' => [['last_name' => 'Fictif'], ['first_name' => 'Z.', 'last_name' => 'Autre-Marital']],
    '« ß » et « ss »' => [['last_name' => 'Strauß'], ['last_name' => 'Strauss-Marital']],
    '« ss » et « ß », un autre « ß » ailleurs' => [['last_name' => 'Strauss-Weiß'], ['last_name' => 'Strauß']],
]);

test('une valeur sans « /in/ » dans le champ du profil n\'est jamais une clé : deux inconnus ne sont pas la même personne', function (string $valeur) {
    rurPersonne($this, 'zoe@ancienne.example.test', ['linkedin_url' => $valeur]);
    rurJournaliste($this, ['linkedin_slug' => mb_strtolower($valeur), 'last_name' => 'Presse', 'email' => 'presse@ancienne.example.test']);
    $c = rurPersonne($this, 'z@nouvelle.example.test', ['last_name' => 'Autre', 'linkedin_url' => $valeur]);
    rurStop('zoe@ancienne.example.test');
    rurStop('presse@ancienne.example.test');

    expect(rurLot($this, $c)['retenus'])->toBe(1);
    rurInscrire($this, $c);
    expect(rurCycle($this))->toBe([Sequenceur::ENVOYE => 1]);
})->with(['inconnu', 'Néant', 'non-renseigne']);

test('champ à deux numéros dans une autre table : la personne y est retrouvée', function (Closure $semer) {
    $semer($this, '01 99 00 00 70 / 06 39 98 00 01');
    rurStop('zoe@ancienne.example.test');
    $c = rurPersonne($this, 'z@nouvelle.example.test', ['phone' => RUR_TEL]);

    expect(rurLot($this, $c))->toBe(['retenus' => 0, 'ressemble' => 1, 'opposition' => 0]);
    rurInscrire($this, $c);
    expect(rurCycle($this))->toBe([Sequenceur::REFUSE => 1])->and($this->faux->appels)->toBe(0);
})->with([
    'lettre' => [fn (object $t, string $tel) => rurLettre($t, ['email' => 'zoe@ancienne.example.test', 'phone' => $tel])],
    'presse' => [fn (object $t, string $tel) => rurJournaliste($t, ['email' => 'zoe@ancienne.example.test', 'phone' => $tel])],
    'santé' => [fn (object $t, string $tel) => DB::table('health_practitioners')->insert(['workspace_id' => $t->ws, 'prenom' => 'Zoé', 'nom' => 'Fictif Essai', 'email' => 'zoe@ancienne.example.test', 'phone' => $tel])],
]);

test('demande d\'effacement d\'une adresse que l\'on ne connaît que par son empreinte : retenue tant qu\'elle court', function (string $type, string $statut, bool $retenue) {
    rurLettre($this, ['email_hash' => ListeSuppression::empreinte('zoe@ancienne.example.test'), 'phone' => RUR_TEL]);
    DB::table('rgpd_requests')->insert(['workspace_id' => $this->ws, 'type' => $type, 'status' => $statut, 'subject_email' => 'Zoe@ancienne.example.test']);
    $c = rurPersonne($this, 'z@nouvelle.example.test', ['phone' => RUR_TEL]);

    expect(rurLot($this, $c)['ressemble'])->toBe($retenue ? 1 : 0);
})->with([['erasure', 'pending', true], ['erasure', 'done', true], ['opposition', 'pending', true], ['erasure', 'rejected', false], ['access', 'pending', false]]);

test('la demande d\'un autre espace, connue par la même empreinte, n\'a aucun effet', function () {
    $autre = F::espace('zz-rur-autre');
    rurLettre($this, ['email_hash' => ListeSuppression::empreinte('zoe@ancienne.example.test'), 'phone' => RUR_TEL]);
    DB::table('rgpd_requests')->insert(['workspace_id' => $autre, 'type' => 'erasure', 'status' => 'pending', 'subject_email' => 'zoe@ancienne.example.test']);
    $c = rurPersonne($this, 'z@nouvelle.example.test', ['phone' => RUR_TEL]);

    expect(rurLot($this, $c)['retenus'])->toBe(1);
});

/** Les lectures de la garde, chacune en panne : celle des autres fiches, puis celle des refus. */
dataset('rur_pannes', ['autres fiches' => ['contacts_portant_identite'], 'refus' => ["type IN ('opposition', 'erasure')"]]);

function rurPanne(string $lecture): stdClass
{
    $panne = (object) ['active' => true, 'lectures' => 0];
    DB::connection()->beforeExecuting(function (string $sql) use ($lecture, $panne): void {
        if ($panne->active && str_contains($sql, $lecture)) {
            $panne->lectures++;
            throw new RuntimeException('panne simulée');
        }
    });

    return $panne;
}

test('panne à la sélection : choix refusé, et zéro destinataire', function (string $lecture) {
    rurPersonne($this, 'zoe@ancienne.example.test', ['phone' => RUR_TEL]);
    $c = rurPersonne($this, 'z@nouvelle.example.test', ['phone' => RUR_TEL]);
    $panne = rurPanne($lecture);
    $recu = null;
    try {
        $recu = rurLot($this, $c);
    } catch (SelectionRefusee $e) {
        expect($e->motif)->toBe('lecture_opposition_impossible')->and($e->reessayable)->toBeTrue();
    }

    expect($recu)->toBeNull()->and($panne->lectures)->toBe(1)->and(DB::table('envoi_inscriptions')->count())->toBe(0);
})->with('rur_pannes');

test('panne au départ : erreur, inscriptions toujours actives, aucun appel au serveur ; le cycle s\'arrête au premier échec et le dit', function (string $lecture) {
    Log::spy();
    rurPersonne($this, 'zoe@ancienne.example.test', ['phone' => RUR_TEL]);
    $ins = array_map(fn (int $i): string => rurInscrire($this, rurPersonne($this, "z{$i}@nouvelle{$i}.example.test", ['last_name' => "Suite{$i}", 'phone' => RUR_TEL])), [1, 2, 3]);
    rurPersonne($this, 's@autre.example.test', ['last_name' => 'Suite1', 'phone' => RUR_TEL]);
    rurPersonne($this, 't@autre.example.test', ['last_name' => 'Suite2', 'phone' => RUR_TEL]);
    rurPersonne($this, 'u@autre.example.test', ['last_name' => 'Suite3', 'phone' => RUR_TEL]);
    $panne = rurPanne($lecture);

    expect(rurCycle($this))->toBe([Sequenceur::ERREUR => 1])->and($panne->lectures)->toBe(1)->and($this->faux->appels)->toBe(0)
        ->and(DB::table('envoi_inscriptions')->whereIn('id', $ins)->where('statut', 'active')->whereNull('motif_arret')->count())->toBe(3)
        ->and(DB::table('envoi_inscriptions')->whereIn('id', $ins)->sum('echecs'))->toEqual(1)
        ->and(DB::table('envoi_messages')->count())->toBe(0);
    Log::shouldHaveReceived('critical')->withArgs(fn (string $m): bool => str_starts_with($m, 'envoi.refus_illisibles'))->once();

    $panne->active = false; // la panne finie, les deux autres partent ; la première attend son heure
    expect(rurCycle($this))->toBe([Sequenceur::ENVOYE => 2])->and($this->faux->appels)->toBe(2);
})->with('rur_pannes');

test('la recherche dans les autres tables : son seul espace, réservée au rôle applicatif ; un autre espace, aucun, ou une liste absente sont des ERREURS', function () {
    $autre = F::espace('zz-rur-autre');
    foreach ([$this->ws, $autre] as $ws) {
        rurLettre($this, ['workspace_id' => $ws, 'phone' => '01 99 00 00 70 / 06 39 98 00 01']);
        rurLettre($this, ['workspace_id' => $ws, 'phone' => RUR_TEL]);
    }
    $lire = fn (string $ws, string $liste = "'{33639980001}'"): array => DB::select("SELECT origine, ligne FROM public.autres_fiches_au_numero(?::uuid, {$liste}::text[]) ORDER BY ligne", [$ws]);
    $siennes = DB::table('personnes')->where('workspace_id', $this->ws)->orderBy('id')->pluck('id')->all();
    expect(array_column(rurApp($this->ws, fn (): array => $lire($this->ws)), 'ligne'))->toBe($siennes)->and(rurApp($this->ws, fn (): array => $lire($this->ws, "'{}'")))->toBe([]);

    foreach ([[$this->ws, $autre, "'{33639980001}'", '42501'], [null, $this->ws, "'{33639980001}'", '42501'], [$this->ws, $this->ws, 'NULL', '22004']] as [$contexte, $demande, $liste, $code]) {
        $contexte === null ? WorkspaceContext::clear() : WorkspaceContext::set($contexte);
        try {
            DB::transaction(fn () => $lire($demande, $liste));
            $recu = 'aucune';
        } catch (QueryException $e) {
            $recu = (string) $e->getCode();
        }
        expect($recu)->toBe($code);
    }
    $f = DB::selectOne("SELECT prosecdef, to_json(proconfig) AS config, proacl::text AS droits FROM pg_proc WHERE proname = 'autres_fiches_au_numero'");
    expect($f->prosecdef)->toBeTrue()->and(json_decode((string) $f->config, true))->toBe(['search_path=pg_catalog, public, pg_temp', 'plan_cache_mode=force_custom_plan', 'enable_seqscan=off', 'jit=off'])
        ->and($f->droits)->toContain(config('database.connections.pgsql_app.username') . '=X/')->not->toMatch('/[{,]=X/');
});
