<?php

use App\Crm\Doublons\FusionFiches;
use App\Crm\Doublons\Rapprochement;
use App\Crm\FichesProtegees;
use App\Crm\Rgpd\MiseAEcart;
use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Campagnes\SelectionDestinataires;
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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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
        $lectures += str_contains($q->sql, 'FROM contacts') && str_contains($q->sql, 'phone !~') ? 1 : 0;
    });

    expect(rurCycle($this))->toEqualCanonicalizing([Sequenceur::REFUSE => 1, Sequenceur::ENVOYE => 1])->and($lectures)->toBe(1);
});
