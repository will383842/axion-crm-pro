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
use App\Envoi\Gardes\RessembleAUnRefus;
use App\Envoi\Information\EligibiliteInformation;
use App\Envoi\Information\MessageInformation;
use App\Envoi\PasserelleLocale;
use App\Envoi\Reglages\DepotReglages;
use App\Envoi\Sequence\Evenement;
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

test('un faux mot dans le champ du profil n\'est jamais une clé : deux inconnus ne sont pas la même personne', function (string $valeur) {
    rurPersonne($this, 'zoe@ancienne.example.test', ['linkedin_url' => $valeur]);
    rurJournaliste($this, ['linkedin_slug' => mb_strtolower($valeur), 'last_name' => 'Presse', 'email' => 'presse@ancienne.example.test']);
    $c = rurPersonne($this, 'z@nouvelle.example.test', ['last_name' => 'Autre', 'linkedin_url' => $valeur]);
    rurStop('zoe@ancienne.example.test');
    rurStop('presse@ancienne.example.test');

    expect(rurLot($this, $c)['retenus'])->toBe(1);
    rurInscrire($this, $c);
    expect(rurCycle($this))->toBe([Sequenceur::ENVOYE => 1]);
})->with(['inconnu', 'Néant', 'non-renseigne', 'Non renseigné', 'aucun', 'pas-de-profil', '000', '---']);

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
dataset('rur_pannes', ['autres fiches' => ['contacts_portant_identite'], 'autres tables' => ['autres_fiches_au_numero'], 'refus' => ["type IN ('opposition', 'erasure')"]]);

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

    expect(rurCycle($this))->toBe([Sequenceur::ERREUR => 1])->and($panne->lectures)->toBe(2)->and($this->faux->appels)->toBe(0) // la lecture du lot, puis la sonde : c'est bien une panne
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
    $lire = fn (string $ws, string $liste = "'{33639980001}'", string $contacts = "'{}'"): array => DB::select("SELECT origine, ligne FROM public.autres_fiches_au_numero(?::uuid, {$liste}::text[], {$contacts}::bigint[]) ORDER BY ligne", [$ws]);
    $siennes = DB::table('personnes')->where('workspace_id', $this->ws)->orderBy('id')->pluck('id')->all();
    expect(array_column(rurApp($this->ws, fn (): array => $lire($this->ws)), 'ligne'))->toBe($siennes)->and(rurApp($this->ws, fn (): array => $lire($this->ws, "'{}'")))->toBe([]);

    foreach ([[$this->ws, $autre, "'{33639980001}'", '42501'], [null, $this->ws, "'{33639980001}'", '42501'], [$this->ws, $this->ws, 'NULL', '22004'], [$this->ws, $this->ws, "'{}'", '22004', 'NULL']] as $cas) {
        [$contexte, $demande, $liste, $code, $contacts] = $cas + [4 => "'{}'"];
        $contexte === null ? WorkspaceContext::clear() : WorkspaceContext::set($contexte);
        try {
            DB::transaction(fn () => $lire($demande, $liste, $contacts));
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

/*
 * Reprise de la relecture de #1340.
 */

/** Au départ, puis à la sélection : retenue sur un doute (comptée, jamais inscrite comme un refus), ou servie. */
function rurAttendre(object $t, int $contact, bool $retenue): void
{
    $avant = rurRegistres();
    expect(rurLot($t, $contact))->toBe(['retenus' => $retenue ? 0 : 1, 'ressemble' => $retenue ? 1 : 0, 'opposition' => 0]);
    rurInscrire($t, $contact);
    expect(rurCycle($t))->toBe([$retenue ? Sequenceur::REFUSE : Sequenceur::ENVOYE => 1])->and($t->faux->appels)->toBe($retenue ? 0 : 1)->and(rurRegistres())->toBe($avant);
}

test('profil écrit nu d\'un côté, en URL de l\'autre : la même personne', function (string $opposee, string $autre) {
    rurPersonne($this, 'zoe@ancienne.example.test', ['linkedin_url' => $opposee]);
    rurStop('zoe@ancienne.example.test');
    rurAttendre($this, rurPersonne($this, 'z@nouvelle.example.test', ['last_name' => 'Marital', 'linkedin_url' => $autre]), true);
})->with([['zoe-fictif-1a2b3c', RUR_PROFIL], [RUR_PROFIL, ' Zoe-Fictif-1a2b3c '], ['zoefictif', 'https://www.linkedin.com/in/ZoeFictif'], ['zoé-fictif', 'https://www.linkedin.com/in/zo%C3%A9-fictif/']]);

test('profil écrit nu : un journaliste opposé au même profil est retrouvé', function () {
    rurJournaliste($this, ['linkedin_slug' => 'zoe-fictif-1a2b3c', 'email' => 'zoe@ancienne.example.test']);
    rurStop('zoe@ancienne.example.test');
    rurAttendre($this, rurPersonne($this, 'z@nouvelle.example.test', ['linkedin_url' => 'zoe-fictif-1a2b3c']), true);
});

test('titres ôtés des deux noms, sur un fixe de cabinet aussi ; une collègue au même fixe est servie', function (array $opposee, array $autre, bool $retenue) {
    $fixe = ['phone' => '01 99 00 00 70', 'last_name' => 'Fictif'];
    rurPersonne($this, 'zoe@ancienne.example.test', $opposee + $fixe);
    rurStop('zoe@ancienne.example.test');
    rurAttendre($this, rurPersonne($this, 'z@nouvelle.example.test', $autre + $fixe), $retenue);
})->with([
    '« Dr » d\'un côté' => [[], ['first_name' => 'Dr Zoé'], true],
    '« Me » de l\'autre' => [['first_name' => 'Me Zoé'], [], true],
    'deux titres différents' => [['first_name' => 'Pr. Zoé'], ['first_name' => 'Mme Zoé'], true],
    '« M. » peut être une initiale' => [['first_name' => 'Marc'], ['first_name' => 'M.'], true],
    'rien d\'autre qu\'un titre : le nom d\'origine' => [['first_name' => 'Dr', 'last_name' => 'Maître'], ['first_name' => 'Maître', 'last_name' => 'Dr'], true],
    'collègue' => [[], ['first_name' => 'Dr Noé', 'last_name' => 'Collegue'], false],
    'même famille, autre prénom' => [[], ['first_name' => 'Dr Noé'], false],
    'titre en commun seulement' => [['first_name' => 'Dr', 'last_name' => 'Fictif'], ['first_name' => 'Dr', 'last_name' => 'Collegue'], false],
]);

test('même portable, nom collé ou séparé : retenue', function (array $opposee, array $autre) {
    foreach ([[$opposee, $autre], [$autre, $opposee]] as $i => [$a, $b]) {
        $tel = ['phone' => "06 39 98 00 1{$i}"];
        rurPersonne($this, "zoe{$i}@ancienne.example.test", $a + $tel);
        rurStop("zoe{$i}@ancienne.example.test");
        expect(rurLot($this, rurPersonne($this, "z{$i}@nouvelle.example.test", $b + $tel)))->toBe(['retenus' => 0, 'ressemble' => 1, 'opposition' => 0]);
    }
})->with([
    [['last_name' => 'Le Goff'], ['last_name' => 'Legoff']],
    [['last_name' => 'de La Tour'], ['last_name' => 'Delatour']],
    [['last_name' => 'D\'Almeida'], ['last_name' => 'Dalmeida']],
    [['first_name' => 'Jean-Paul', 'last_name' => 'Fictif'], ['first_name' => 'Jeanpaul', 'last_name' => 'Fictif']],
    'dans l\'autre ordre, deux fois, avec un titre' => [['first_name' => 'Jean-Paul', 'last_name' => 'Legoff'], ['first_name' => 'Dr Le Goff', 'last_name' => 'Jeanpaul']],
    'coupé ailleurs' => [['last_name' => 'Dela Tour'], ['last_name' => 'De Latour']],
    'et nom marital' => [['last_name' => 'Le Goff'], ['last_name' => 'Legoff-Marital']],
    [['last_name' => 'Müller'], ['last_name' => 'Mueller']],
]);

test('nom collé ou séparé : un autre prénom, un fixe partagé, « ß » et « ss » restent servis', function (array $opposee, array $autre) {
    rurPersonne($this, 'zoe@ancienne.example.test', $opposee + ['phone' => RUR_TEL]);
    rurStop('zoe@ancienne.example.test');
    rurAttendre($this, rurPersonne($this, 'z@nouvelle.example.test', $autre + ['phone' => RUR_TEL]), false);
})->with([
    [['last_name' => 'Le Goff'], ['first_name' => 'Noé', 'last_name' => 'Legoff']],
    [['last_name' => 'Le Goff', 'phone' => '01 99 00 00 70'], ['last_name' => 'Legoff', 'phone' => '01 99 00 00 70']],
    [['last_name' => 'Le Strauß'], ['last_name' => 'Lestrauss']],
    'une particule n\'est pas une initiale' => [['last_name' => 'D\'Almeida'], ['last_name' => 'Dupont']],
    'une lettre entre deux chiffres n\'est pas une initiale' => [['last_name' => 'Fictif'], ['last_name' => 'ZZa3F9']],
    'même particule, autre nom' => [['last_name' => 'Le Goff'], ['last_name' => 'Le Gall']],
]);

/** @param  array<string, mixed>  $ligne */
function rurProspect(object $t, array $ligne = []): string
{
    $site = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $site, 'workspace_id' => $t->ws, 'domaine' => 'annonces' . Str::lower(Str::random(6)) . '.example.test', 'nom' => 'ZZ annonces']);
    $id = (string) Str::uuid();
    DB::table('commerciaux_collectes')->insert($ligne + ['id' => $id, 'workspace_id' => $t->ws, 'site_id' => $site, 'url' => "https://annonces.example.test/{$id}", 'nom' => 'Zoé Fictif Essai', 'telephone' => '+33639980001', 'moteur' => 'http']);

    return $id;
}

test('refus porté par la ligne elle-même, sans empreinte d\'adresse ; un refus d\'appel seul n\'en est pas un', function (Closure $semer, bool $retenue) {
    $semer($this);
    rurAttendre($this, rurPersonne($this, 'z@nouvelle.example.test', ['phone' => RUR_TEL]), $retenue);
})->with([
    'abonnée opposée' => [fn (object $t) => rurLettre($t, ['phone' => RUR_TEL, 'opposition_at' => now()]), true],
    'abonnée sans refus' => [fn (object $t) => rurLettre($t, ['phone' => RUR_TEL]), false],
    'prospect opposé' => [fn (object $t) => rurProspect($t, ['oppose_le' => now()]), true],
    'prospect effacé, dont le nom et le numéro restent' => [fn (object $t) => DB::table('commerciaux_collectes')->where('id', rurProspect($t))->update(['efface_le' => now()]), true],
    'prospect sans refus' => [fn (object $t) => rurProspect($t), false],
    'prospect qui refuse les appels' => [fn (object $t) => DB::table('commerciaux_collectes_oppositions_canaux')->insert(['workspace_id' => $t->ws, 'commercial_id' => rurProspect($t), 'canal' => 'appel', 'source' => 'test']), false],
]);

test('refus posé sur la ligne pendant le cycle : relu à chaque départ', function () {
    rurLettre($this, ['phone' => RUR_TEL]);
    $prospect = rurProspect($this, ['telephone' => '+33639980002']);
    $c = array_map(fn (string $tel): int => rurPersonne($this, Str::random(5) . '@nouvelle.example.test', ['phone' => $tel]), [RUR_TEL, '0639980002']);
    $lu = rurApp($this->ws, fn (): RessembleAUnRefus => RessembleAUnRefus::lire($this->ws, $c));
    expect(rurApp($this->ws, fn (): array => $lu->retenus($c)))->toBe([]);
    DB::table('personnes')->update(['opposition_at' => now()]);
    DB::table('commerciaux_collectes')->where('id', $prospect)->update(['oppose_le' => now()]);

    expect(array_keys(rurApp($this->ws, fn (): array => $lu->retenus($c))))->toEqualCanonicalizing($c);
});

test('destinataire lui-même relié à une ligne qui a refusé sous une autre adresse : retenu, sans numéro ni profil commun', function (Closure $relier, bool $retenue) {
    $c = rurPersonne($this, 'z@nouvelle.example.test');
    $relier($this, $c);
    rurAttendre($this, $c, $retenue);
})->with([
    'journaliste' => [function (object $t, int $c): void {
        rurJournaliste($t, ['email' => 'zoe@ancienne.example.test', 'contact_id' => $c]);
        rurStop('zoe@ancienne.example.test');
    }, true],
    'abonnée' => [function (object $t, int $c): void {
        rurLettre($t, ['email' => 'zoe@ancienne.example.test', 'contact_id' => $c]);
        rurStop('zoe@ancienne.example.test');
    }, true],
    'abonnée opposée, sans adresse' => [fn (object $t, int $c) => rurLettre($t, ['contact_id' => $c, 'opposition_at' => now()]), true],
    'journaliste sans refus' => [fn (object $t, int $c) => rurJournaliste($t, ['email' => 'zoe@ancienne.example.test', 'contact_id' => $c]), false],
]);

test('la recherche des lignes reliées ne sort pas de l\'espace demandé', function () {
    $c = rurPersonne($this, 'z@nouvelle.example.test');
    rurLettre($this, ['contact_id' => $c]);
    $autre = F::espace('zz-rur-autre');
    rurLettre($this, ['workspace_id' => $autre, 'contact_id' => $c, 'opposition_at' => now()]); // incohérence : le lien traverse deux espaces
    expect(rurApp($this->ws, fn (): array => DB::select("SELECT origine FROM public.autres_fiches_au_numero(?::uuid, '{}'::text[], ?::bigint[])", [$this->ws, "{{$c}}"])))->toHaveCount(1);
    rurAttendre($this, $c, false);
});

/** Trois inscriptions, dont une seule fait échouer sa lecture. @return array{list<string>, string} */
function rurUneIllisible(object $t, string $lecture): array
{
    $contacts = array_map(fn (int $i): int => rurPersonne($t, "z{$i}@nouvelle{$i}.example.test", ['last_name' => "Suite{$i}", 'phone' => "06 39 98 00 2{$i}"]), [1, 2, 3]);
    $ins = array_map(fn (int $c): string => rurInscrire($t, $c), $contacts);
    DB::table('envoi_inscriptions')->where('id', $ins[1])->update(['prochaine_echeance' => $t->lundi->modify('-1 minute')->format('c')]);
    DB::connection()->beforeExecuting(function (string $sql, array $liaisons) use ($lecture, $contacts): void {
        if (str_contains($sql, $lecture) && array_filter($liaisons, fn (mixed $l): bool => is_string($l) && preg_match('/[{,"]' . $contacts[1] . '[",}]/', $l) === 1) !== []) {
            throw new RuntimeException('donnée illisible simulée');
        }
    });

    return [$ins, $ins[1]];
}

test('erreur propre à un seul contact : les autres partent, et l\'alerte dit quelle inscription regarder', function (bool $enTete) {
    Log::spy();
    [$ins, $fautive] = rurUneIllisible($this, 'AS homonymes');
    $enTete || DB::table('envoi_inscriptions')->where('id', $fautive)->update(['prochaine_echeance' => $this->lundi->format('c')]);
    $enTete || DB::table('envoi_inscriptions')->whereIn('id', array_diff($ins, [$fautive]))->update(['prochaine_echeance' => $this->lundi->modify('-1 minute')->format('c')]);

    expect(rurCycle($this))->toEqualCanonicalizing([Sequenceur::ERREUR => 1, Sequenceur::ENVOYE => 2])->and($this->faux->appels)->toBe(2);
    $l = DB::table('envoi_inscriptions')->where('id', $fautive)->first();
    expect([$l->statut, (int) $l->echecs])->toBe(['active', 1]);
    Log::shouldHaveReceived('critical')->withArgs(fn (string $m, array $c): bool => str_starts_with($m, 'envoi.refus_illisibles') && ($c['inscription_id'] ?? null) === $fautive && ! str_contains(json_encode($c), 'example.test'))->once();
    expect(DB::table('envoi_inscriptions')->whereIn('id', $ins)->sum('echecs'))->toEqual(1);
})->with(['la première' => [true], 'la dernière' => [false]]);

test('panne pendant que la première inscription n\'a ni numéro ni profil : elle ne part pas non plus', function () {
    $sans = rurInscrire($this, rurPersonne($this, 'z@nouvelle.example.test', ['last_name' => 'Sans']));
    DB::table('envoi_inscriptions')->where('id', $sans)->update(['prochaine_echeance' => $this->lundi->modify('-1 minute')->format('c')]);
    rurInscrire($this, rurPersonne($this, 'y@autre.example.test', ['last_name' => 'Avec', 'phone' => RUR_TEL]));
    rurPanne('autres_fiches_au_numero');

    expect(rurCycle($this))->toBe([Sequenceur::ERREUR => 1])->and($this->faux->appels)->toBe(0);
});

/** Le doute levé : la demande d'opposition est rejetée. */
function rurDoute(object $t, string $statut): void
{
    DB::table('rgpd_requests')->updateOrInsert(['workspace_id' => $t->ws, 'type' => 'opposition', 'subject_email' => 'zoe@ancienne.example.test'], ['status' => $statut]);
}

function rurReinscrire(object $t, string $ins, DateTimeImmutable $quand): string
{
    $l = DB::table('envoi_inscriptions')->where('id', $ins)->first();

    return (new Inscriptions(new LecteurFicheDb))->inscrire($t->ws, $l->sequence_id, (int) $l->contact_id, $quand);
}

test('doute levé : une nouvelle campagne sert la personne', function () {
    rurPersonne($this, 'zoe@ancienne.example.test', ['phone' => RUR_TEL]);
    $c = rurPersonne($this, 'z@nouvelle.example.test', ['phone' => RUR_TEL]);
    rurDoute($this, 'pending');
    rurInscrire($this, $c);
    expect(rurCycle($this))->toBe([Sequenceur::REFUSE => 1]);
    rurDoute($this, 'rejected');
    DB::table('envoi_verdicts_adresse')->delete();

    rurAttendre($this, $c, false);
});

test('doute levé : la même séquence reprend où elle en était, sans rien renvoyer ; doute toujours là : retenue de nouveau', function (bool $relance) {
    rurPersonne($this, 'zoe@ancienne.example.test', ['phone' => RUR_TEL]);
    $c = rurPersonne($this, 'z@nouvelle.example.test', ['phone' => RUR_TEL]);
    $ins = rurInscrire($this, $c, $relance ? 2 : 1);
    $quand = $this->lundi;
    if ($relance) {
        expect(rurCycle($this))->toBe([Sequenceur::ENVOYE => 1]);
        $quand = $quand->modify('+1 day');
    }
    rurDoute($this, 'pending');
    expect(rurCycle($this, $quand))->toBe([Sequenceur::REFUSE => 1]);

    $quand = $quand->modify('+1 hour');
    expect(rurReinscrire($this, $ins, $quand))->toBe($ins)->and(rurCycle($this, $quand->modify('+1 day')))->toBe([Sequenceur::REFUSE => 1]);
    rurDoute($this, 'rejected');
    rurReinscrire($this, $ins, $quand);
    expect(rurCycle($this, $quand->modify('+1 day')))->toBe([Sequenceur::ENVOYE => 1])->and($this->faux->appels)->toBe($relance ? 2 : 1)
        ->and(DB::table('envoi_messages')->where('inscription_id', $ins)->where('statut', 'envoye')->count())->toBe($relance ? 2 : 1);
})->with(['premier message' => [false], 'relance' => [true]]);

test('une inscription arrêtée pour une autre raison ne reprend jamais, ni si l\'adresse a changé ou si le message était déjà parti', function (string $motif, ?string $adresse, string $message = 'refuse') {
    $c = rurPersonne($this, 'z@nouvelle.example.test');
    $ins = rurInscrire($this, $c);
    DB::table('envoi_inscriptions')->where('id', $ins)->update(['statut' => 'arretee', 'motif_arret' => $motif, 'arretee_le' => now()]);
    DB::table('envoi_messages')->insert(['workspace_id' => $this->ws, 'inscription_id' => $ins, 'etape' => 1, 'statut' => $message, 'refus' => $message === 'refuse' ? 'ressemble_a_un_refus' : null, 'message_id' => '<zz@zz-a.example.test>']);
    $adresse === null || DB::table('contacts')->where('id', $c)->update(['email' => $adresse]);

    expect(rurReinscrire($this, $ins, $this->lundi))->toBe($ins)->and(DB::table('envoi_inscriptions')->where('id', $ins)->value('statut'))->toBe('arretee');
})->with([['garde:opposition', null], ['stop', null], ['adresse_arretee', null], ['garde:ressemble_a_un_refus', 'autre@nouvelle.example.test'], ['garde:ressemble_a_un_refus', null, 'envoye']]);

test('message d\'information retenu par un doute : redevient possible une fois le doute levé, pas avant', function () {
    rurPersonne($this, 'zoe@ancienne.example.test', ['phone' => RUR_TEL]);
    $c = rurPersonne($this, 'z@nouvelle.example.test', ['phone' => RUR_TEL]);
    rurDoute($this, 'pending');
    $ins = rurInscrire($this, $c);
    $info = MessageInformation::sequence($this->ws);
    DB::table('envoi_sequences')->insert(['id' => $info, 'workspace_id' => $this->ws, 'nom' => MessageInformation::NOM_SEQUENCE]);
    DB::table('envoi_inscriptions')->where('id', $ins)->update(['sequence_id' => $info]);
    $deja = fn (): bool => rurApp($this->ws, fn (): bool => app(EligibiliteInformation::class)->dejaDestinataire($this->ws, (new LecteurFicheDb)->lire($this->ws, $c)));
    expect($deja())->toBeTrue(); // active
    DB::table('envoi_inscriptions')->where('id', $ins)->update(['statut' => 'arretee', 'motif_arret' => 'garde:ressemble_a_un_refus', 'arretee_le' => now()]);
    DB::table('envoi_messages')->insert(['workspace_id' => $this->ws, 'inscription_id' => $ins, 'etape' => 1, 'statut' => 'refuse', 'refus' => 'ressemble_a_un_refus', 'message_id' => '<zz@zz-a.example.test>']);
    expect($deja())->toBeTrue(); // le doute est toujours là
    rurDoute($this, 'rejected');
    expect($deja())->toBeFalse();
    DB::table('envoi_messages')->where('inscription_id', $ins)->update(['statut' => 'envoye', 'refus' => null]);
    expect($deja())->toBeTrue(); // déjà parti : un seul message
    DB::table('envoi_messages')->where('inscription_id', $ins)->update(['statut' => 'refuse', 'refus' => 'ressemble_a_un_refus']);
    DB::table('envoi_inscriptions')->where('id', $ins)->update(['motif_arret' => 'garde:opposition']);
    expect($deja())->toBeTrue();
});

test('fonction `autres_fiches_au_numero` absente (code servi avant la migration) : choix refusé, et rien ne part', function () {
    $c = rurPersonne($this, 'z@nouvelle.example.test', ['phone' => RUR_TEL]);
    DB::statement('DROP FUNCTION public.autres_fiches_au_numero');
    expect(fn () => DB::transaction(fn () => rurLot($this, $c)))->toThrow(SelectionRefusee::class);

    $ins = rurInscrire($this, $c);
    expect(rurCycle($this))->toBe([Sequenceur::ERREUR => 1])->and($this->faux->appels)->toBe(0)
        ->and(DB::table('envoi_inscriptions')->where('id', $ins)->value('statut'))->toBe('active');
});

test('au volume, la recherche dans les autres tables passe par ses six index et ne lit que quelques lignes', function () {
    $n = 3000;
    $tel = "'06 99 ' || lpad((g / 10000)::text, 2, '0') || ' ' || lpad((g / 100 % 100)::text, 2, '0') || ' ' || lpad((g % 100)::text, 2, '0')";
    DB::insert("INSERT INTO personnes (workspace_id, person_key, premiere_source, premiere_source_at, legal_basis, phone) SELECT ?::uuid, 'zz-volume-' || g, 'test', now(), 'consent', {$tel} FROM generate_series(1, {$n}) g", [$this->ws]);
    DB::insert("INSERT INTO journalists (workspace_id, last_name, phone, created_at) SELECT ?::uuid, 'ZZ ' || g, {$tel}, now() FROM generate_series(1, {$n}) g", [$this->ws]);
    DB::insert("INSERT INTO health_practitioners (workspace_id, nom, phone) SELECT ?::uuid, 'ZZ ' || g, {$tel} FROM generate_series(1, {$n}) g", [$this->ws]);
    foreach ([RUR_TEL, '01 99 00 00 70 / 06 39 98 00 01'] as $numero) {
        rurLettre($this, ['phone' => $numero]);
        rurJournaliste($this, ['phone' => $numero]);
        DB::table('health_practitioners')->insert(['workspace_id' => $this->ws, 'nom' => 'ZZ', 'phone' => $numero]);
    }
    $tables = "('personnes', 'journalists', 'health_practitioners')";
    $lues = static fn (): array => (array) DB::selectOne("SELECT sum(seq_tup_read)::int AS entieres, sum(coalesce(idx_tup_fetch, 0))::int AS par_index FROM pg_stat_xact_user_tables WHERE relname IN {$tables}");
    $index = static fn (): array => array_column(DB::select("SELECT relname, pg_stat_get_xact_numscans(oid) AS n FROM pg_class WHERE relname ~ '^idx_(personnes|journalists|health_practitioners)_numero_(chiffres|irregulier)$'"), 'n', 'relname');
    [$avant, $passages] = [$lues(), $index()];
    $trouvees = rurApp($this->ws, fn (): array => DB::select("SELECT origine, ligne FROM public.autres_fiches_au_numero(?::uuid, '{33639980001,0639980001}'::text[], '{0}'::bigint[])", [$this->ws]));
    $apres = $lues();

    expect(count($trouvees))->toBe(6)->and($apres['entieres'] - $avant['entieres'])->toBe(0)->and($apres['par_index'] - $avant['par_index'])->toBeLessThan(50)->and($passages)->toHaveCount(6);
    foreach ($index() as $nom => $n) {
        expect($n)->toBeGreaterThan($passages[$nom], $nom);
    }
});

test('fixe de Mayotte : un standard, sous toutes ses écritures', function (string $a, string $b) {
    rurPersonne($this, 'zoe@ancienne.example.test', ['last_name' => 'Fictif', 'phone' => $a]);
    rurStop('zoe@ancienne.example.test');
    expect(rurLot($this, rurPersonne($this, 'm@nouvelle.example.test', ['last_name' => 'Fictif-Marital', 'phone' => $b]))['retenus'])->toBe(1);
    rurAttendre($this, rurPersonne($this, 'z@nouvelle.example.test', ['last_name' => 'Fictif', 'phone' => $b]), true);
})->with([['0269 60 00 01', '0269600001'], ['+262 269 60 00 01', '02 69 60 00 01'], ['02 69 60 00 01', '+262 269 60 00 01'], ['+33 2 69 60 00 01', '00262 269 60 00 01']]);

test('journaliste opposé, sans adresse ni contact relié à un refus : son double est retenu ; sans opposition, servi', function (Closure $semer, bool $oppose) {
    $c = rurPersonne($this, 'z@nouvelle.example.test', ['phone' => RUR_TEL, 'linkedin_url' => RUR_PROFIL]);
    $semer($this, $c, $oppose);

    rurAttendre($this, $c, $oppose);
})->with([
    'par le portable' => [fn (object $t, int $c, bool $o) => rurJournaliste($t, ['phone' => '06 39 98 00 01', 'opt_out' => $o])],
    'par le profil' => [fn (object $t, int $c, bool $o) => rurJournaliste($t, ['linkedin_slug' => 'zoe-fictif-1a2b3c', 'opt_out' => $o])],
    'par le contact relié' => [fn (object $t, int $c, bool $o) => rurJournaliste($t, ['contact_id' => $c, 'opt_out' => $o])],
])->with(['opposé' => [true], 'sans opposition' => [false]]);

test('réponse ou arrêt reçu après la retenue : la réinscription ne relance pas', function (string $evenement) {
    rurPersonne($this, 'zoe@ancienne.example.test', ['phone' => RUR_TEL]);
    $c = rurPersonne($this, 'z@nouvelle.example.test', ['phone' => RUR_TEL]);
    $ins = rurInscrire($this, $c, 2);
    expect(rurCycle($this))->toBe([Sequenceur::ENVOYE => 1]);
    $quand = $this->lundi->modify('+1 day');
    rurDoute($this, 'pending');
    expect(rurCycle($this, $quand))->toBe([Sequenceur::REFUSE => 1]);

    (new Inscriptions(new LecteurFicheDb))->evenement($this->ws, $ins, $evenement, $quand->modify('+1 hour'));
    rurDoute($this, 'rejected');
    rurReinscrire($this, $ins, $quand->modify('+2 hours'));

    expect(DB::table('envoi_inscriptions')->where('id', $ins)->value('statut'))->toBe('arretee')
        ->and(rurCycle($this, $quand->modify('+1 day')))->toBe([])->and($this->faux->appels)->toBe(1);
})->with(Evenement::TOUS);
