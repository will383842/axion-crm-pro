<?php

use App\Crm\FichesProtegees;
use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Campagnes\LotDestinataires;
use App\Envoi\Campagnes\RaisonBlocage;
use App\Envoi\Campagnes\SelectionDestinataires;
use App\Envoi\Conformite\PuisJeEcrire;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\Gardes\DemandeEnvoi;
use App\Envoi\Gardes\EnvoiAutorise;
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
 * Un client ne reçoit jamais de prospection, un domaine réservé aux clients ne prospecte jamais. Vraies classes, sous le rôle applicatif
 * (RLS) ; seul le serveur d'envoi est simulé. Données fictives en `example.test`.
 */
uses(TestCase::class, RefreshDatabase::class)->group('envoi');

const CPR_A = 'zz-a.example.test';
const CPR_B = 'zz-b.example.test';

beforeEach(function () {
    $this->lundi = new DateTimeImmutable('2026-11-16 10:00:00', new DateTimeZone('Europe/Paris'));
    config(['envoi.cle_desinscription' => str_repeat('k', 40), 'envoi.desinscription_hote' => 'app', 'envoi.desinscription_hotes' => ['app' => 'https://app.example.test', 'api' => 'https://api.example.test'],
        'envoi.liens.domaines_clients' => []]);
    $this->ws = cprEspace($this->lundi);
    $this->faux = new FauxServeurEnvoi;
});

afterEach(fn () => WorkspaceContext::clear());

/** Espace prêt à expédier depuis deux domaines de prospection ; `CPR_A` est le premier. */
function cprEspace(DateTimeImmutable $lundi): string
{
    $ws = AuteurRegistre::espace('zz-cpr');
    FonctionsEspace::regler($ws, 'federations', true);
    (new DepotSocleDb)->eteindreTemoins($ws, 'test-cpr');
    WorkspaceContext::set($ws);
    app(DepotReglages::class)->enregistrerIdentite($ws, ['raison_sociale' => 'ZZ Expediteur', 'forme' => 'SAS', 'adresse_postale' => '1 rue de l\'Exemple, 00000 Ville-Test',
        'signature' => 'Equipe ZZ', 'lien_rendez_vous' => null, 'bloc_information' => 'Source publique (article 14 du RGPD).'], 'test');
    $jour = $lundi->format('c');
    foreach ([CPR_A, CPR_B] as $nom) {
        DB::table('envoi_domaines')->insert(['workspace_id' => $ws, 'nom' => $nom, 'achete_le' => '2026-01-01', 'dmarc_verifie_le' => $jour, 'spf_verifie_le' => $jour, 'dkim_verifie_le' => $jour, 'flux' => 'prospection']);
        DB::table('envoi_boites')->insert(['workspace_id' => $ws, 'adresse' => "contact@{$nom}", 'hote' => 'imap.example.test', 'port' => 587, 'identifiants_chiffres' => 'x']);
    }

    return $ws;
}

/** Tout ce que fait l'application passe ici : rôle `axion_app`, sous la RLS. */
function cprApp(string $ws, Closure $f): mixed
{
    WorkspaceContext::set($ws);
    DB::statement('SET ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
    try {
        return $f();
    } finally {
        DB::statement('RESET ROLE');
    }
}

/** @return array{int, int} entreprise, contact */
function cprFiche(object $t, ?string $email, array $entreprise = [], array $contact = [], ?string $ws = null): array
{
    $ws ??= $t->ws;
    $avant = $t->lundi->modify('-3 days')->format('c');
    $e = F::fiche($ws, 'ZZ Entreprise', $entreprise + ['country_code' => 'FR', 'first_info_at' => $avant]);
    F::lier($ws, $e, F::tag($ws, FichesProtegees::TAG_FEDERATIONS));

    return [$e, (int) DB::table('contacts')->insertGetId($contact + ['workspace_id' => $ws, 'company_id' => $e, 'last_name' => 'Fictif-' . Str::random(6), 'email' => $email,
        'email_status' => 'valid', 'created_at' => $avant, 'first_info_at' => $avant])];
}

function cprInscrire(object $t, int $contact, string $email): string
{
    $s = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $s, 'workspace_id' => $t->ws, 'nom' => 'Séquence ZZ', 'fenetre_debut' => 9, 'fenetre_fin' => 17]);
    DB::table('envoi_sequence_etapes')->insert(['workspace_id' => $t->ws, 'sequence_id' => $s, 'rang' => 1, 'delai_jours_ouvres' => 0, 'sujet' => 'Sujet', 'corps' => 'Corps ' . $s]);
    DB::table('envoi_verdicts_adresse')->insert(['workspace_id' => $t->ws, 'empreinte_adresse' => ListeSuppression::empreinte($email), 'verdict' => 'valide', 'verifie_le' => $t->lundi->modify('-2 days')->format('c'), 'source' => 'test']);

    return (new Inscriptions(new LecteurFicheDb))->inscrire($t->ws, $s, $contact, $t->lundi);
}

/** Avance d'une étape : à l'échéance, verdict et DNS du jour refaits. */
function cprEcheance(object $t, string $ins): DateTimeImmutable
{
    $quand = (new DateTimeImmutable((string) DB::table('envoi_inscriptions')->where('id', $ins)->value('prochaine_echeance')))->modify('+1 minute');
    DB::table('envoi_domaines')->where('workspace_id', $t->ws)->update(array_fill_keys(['dmarc_verifie_le', 'spf_verifie_le', 'dkim_verifie_le'], $quand->format('c')));

    return $quand;
}

function cprSequenceur(object $t, ?DateTimeImmutable $quand = null): Sequenceur
{
    $p = new PasserelleLocale($t->faux, new DepotSocleDb, true, 300, fn () => $quand ?? $t->lundi, $t->ws, 300, fn () => WorkspaceContext::current());

    return app(SourceExpeditionDb::class)->sequenceurPour($t->ws, $p, new LecteurFicheDb, 'prospection');
}

function cprCycle(object $t): array
{
    return cprApp($t->ws, fn () => cprSequenceur($t)->executer($t->ws, $t->lundi));
}

/** @return array{string, ?string, int} statut, motif d'arrêt, reports */
function cprEtat(string $ins): array
{
    $l = DB::table('envoi_inscriptions')->where('id', $ins)->sole();

    return [$l->statut, $l->motif_arret, (int) $l->reports];
}

function cprLot(string $ws, array $entreprises, array $contacts = []): LotDestinataires
{
    $liste = (int) DB::table('listes_manuelles')->insertGetId(['workspace_id' => $ws, 'nom' => 'Liste ' . Str::random(6)]);
    foreach ([...array_map(fn ($e) => ['company_id' => $e, 'contact_id' => null], $entreprises), ...array_map(fn ($c) => ['company_id' => null, 'contact_id' => $c], $contacts)] as $m) {
        DB::table('listes_manuelles_membres')->insert($m + ['workspace_id' => $ws, 'liste_id' => $liste, 'origine' => 'coche']);
    }
    $campagne = app(DepotCampagnes::class)->creer($ws, 'Campagne fictive', ['type' => 'liste', 'reference' => (string) $liste, 'libelle' => 'Cible fictive'], [], 1, [], 'test');
    $lot = cprApp($ws, fn () => (new SelectionDestinataires)->lot($ws, $campagne, 'entreprises'));
    $somme = array_sum(array_map(fn (string $m): int => $lot->compteurs[$m], SelectionDestinataires::MOTIFS));
    expect($lot->compteurs['membres'])->toBe($lot->compteurs['retenus'] + $somme);

    return $lot;
}

function cprRefus(object $t, string $domaine, string $flux = 'prospection', string $email = 'p@prospect.example.test'): ?string
{
    return cprApp($t->ws, function () use ($t, $domaine, $flux, $email): ?string {
        $contact = (int) DB::table('contacts')->where('workspace_id', $t->ws)->where('email', $email)->value('id');
        $f = (new LecteurFicheDb)->lire($t->ws, $contact);

        return EnvoiAutorise::verifier(new DemandeEnvoi($t->ws, $f->email, $f->occurrences, $f->pays, $f->siren, $domaine, 'ZZ SAS', $f->collecteeLe, $f->premiereInfoLe, $f->segment, flux: $flux), $t->lundi)->refus;
    });
}

function cprOpposer(string $adresse): void
{
    DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte($adresse), 'source' => 'test', 'created_at' => now()]);
}

// ── Domaine réservé aux clients ──────────────────────────────────────────────

test('domaine réservé en premier : le suivant expédie, quelles que soient la casse et les espaces du réglage', function (array $reglage) {
    [, $c] = cprFiche($this, 'p@prospect.example.test');
    cprInscrire($this, $c, 'p@prospect.example.test');
    config(['envoi.liens.domaines_clients' => $reglage]);

    expect(cprCycle($this))->toBe([Sequenceur::ENVOYE => 1])->and($this->faux->appels)->toBe(1)
        ->and(DB::table('envoi_messages')->where('workspace_id', $this->ws)->value('message_id'))->toEndWith('@' . CPR_B . '>')
        ->and(cprApp($this->ws, fn () => app(SourceExpeditionDb::class)->domainesPrets($this->ws, 'prospection')))->toBe([CPR_B]);
})->with([[[CPR_A]], [['  ZZ-A.Example.TEST ']], [['autre.example.test', "\u{00A0}zz-a.example.test"]]]);

test('réglage vide ou domaine étranger : le premier domaine expédie, comme avant', function (array $reglage) {
    [, $c] = cprFiche($this, 'p@prospect.example.test');
    cprInscrire($this, $c, 'p@prospect.example.test');
    config(['envoi.liens.domaines_clients' => $reglage]);

    expect(cprCycle($this))->toBe([Sequenceur::ENVOYE => 1])
        ->and(DB::table('envoi_messages')->where('workspace_id', $this->ws)->value('message_id'))->toEndWith('@' . CPR_A . '>')
        ->and(cprRefus($this, CPR_A))->toBeNull();
})->with([[[]], [['', ' ']], [['autre.example.test']]]);

test('tous les domaines réservés : aucun expéditeur, rien ne part, l\'inscription reste active et l\'écran dit pourquoi', function () {
    [, $c] = cprFiche($this, 'p@prospect.example.test');
    $ins = cprInscrire($this, $c, 'p@prospect.example.test');
    config(['envoi.liens.domaines_clients' => [CPR_A, CPR_B]]);

    expect(fn () => cprCycle($this))->toThrow(RuntimeException::class, 'aucun expéditeur');
    expect($this->faux->appels)->toBe(0)->and(cprEtat($ins))->toBe(['active', null, 0]);

    $campagne = (object) ['id' => (string) Str::uuid(), 'statut' => 'programmee', 'cible' => '{}', 'boites' => '{}', 'saisie' => '{}', 'sequence_id' => null];
    $vu = fn (): ?array => cprApp($this->ws, fn () => (new RaisonBlocage)->pour($this->ws, [$campagne]))[$campagne->id];
    expect($vu()['code'] ?? null)->toBe('domaine_reserve_clients')->and($vu()['message'])->toContain('réservés aux clients');
    config(['envoi.liens.domaines_clients' => [CPR_A]]);
    expect($vu())->toBeNull();
});

test('la porte refuse un domaine réservé en prospection, sans masquer une opposition ; le réseau n\'est pas concerné', function () {
    [, $c] = cprFiche($this, 'p@prospect.example.test');
    cprInscrire($this, $c, 'p@prospect.example.test');
    config(['envoi.liens.domaines_clients' => [' ZZ-A.example.test']]);

    expect(cprRefus($this, CPR_A))->toBe('domaine_reserve_clients')->and(cprRefus($this, 'Zz-A.example.test '))->toBe('domaine_reserve_clients')->and(cprRefus($this, CPR_B))->toBeNull()
        ->and(cprRefus($this, CPR_A, DemandeEnvoi::FLUX_RESEAU))->toBe(EnvoiAutorise::DOMAINE_AUTRE_FLUX);
    cprOpposer('p@prospect.example.test');
    expect(cprRefus($this, CPR_A))->toBe('opposition');
});

test('domaine réservé pendant le cycle : attente sans fin ni compteur, puis le message part dès que le réglage est levé', function () {
    [, $c] = cprFiche($this, 'p@prospect.example.test');
    $ins = cprInscrire($this, $c, 'p@prospect.example.test');
    $t = $this->lundi;
    for ($i = 0; $i <= Sequenceur::REPORTS_MAX; $i++) { // un de plus que le plafond des reports ordinaires
        DB::table('envoi_domaines')->where('workspace_id', $this->ws)->update(array_fill_keys(['dmarc_verifie_le', 'spf_verifie_le', 'dkim_verifie_le'], $t->format('c')));
        config(['envoi.liens.domaines_clients' => []]);
        $s = cprApp($this->ws, fn () => cprSequenceur($this, $t));
        config(['envoi.liens.domaines_clients' => [CPR_A]]);
        expect(cprApp($this->ws, fn () => $s->executer($this->ws, $t)))->toBe([Sequenceur::REPORTE => 1], "passage {$i}");
        $t = (new DateTimeImmutable((string) DB::table('envoi_inscriptions')->where('id', $ins)->value('prochaine_echeance')))->modify('+1 minute');
        DB::table('envoi_verdicts_adresse')->insert(['workspace_id' => $this->ws, 'empreinte_adresse' => ListeSuppression::empreinte('p@prospect.example.test'), 'verdict' => 'valide', 'verifie_le' => $t->modify('-1 hour')->format('c'), 'source' => 'test']);
    }
    expect(cprEtat($ins))->toBe(['active', null, 0])->and($this->faux->appels)->toBe(0)
        ->and(DB::table('envoi_messages')->where('inscription_id', $ins)->value('refus'))->toBe('domaine_reserve_clients');

    DB::table('envoi_domaines')->where('workspace_id', $this->ws)->update(array_fill_keys(['dmarc_verifie_le', 'spf_verifie_le', 'dkim_verifie_le'], $t->format('c')));
    config(['envoi.liens.domaines_clients' => []]);
    expect(cprApp($this->ws, fn () => cprSequenceur($this, $t)->executer($this->ws, $t)))->toBe([Sequenceur::ENVOYE => 1])->and($this->faux->appels)->toBe(1);
});

test('« Puis-je écrire à… ? » ne juge pas une personne sur un domaine réservé', function () {
    [, $c] = cprFiche($this, 'p@prospect.example.test');
    cprInscrire($this, $c, 'p@prospect.example.test');
    config(['envoi.liens.domaines_clients' => [CPR_A]]);

    expect(cprApp($this->ws, fn () => app(PuisJeEcrire::class)->repondre($this->ws, 'p@prospect.example.test', $this->lundi)))->toBe(['peut' => true, 'motif' => null]);
});

// ── Sélection ────────────────────────────────────────────────────────────────

test('sélection : la fiche cliente est écartée, motif « client », ciblée par l\'entreprise ou par la personne', function () {
    [$e, $c] = cprFiche($this, 'a@client.example.test', ['lifecycle_stage' => 'client']);
    [$sansContact] = cprFiche($this, null, ['lifecycle_stage' => 'client']);
    [$p] = cprFiche($this, 'p@prospect.example.test', ['lifecycle_stage' => 'opportunite']);

    expect(cprLot($this->ws, [$e, $sansContact, $p])->compteurs)->toMatchArray(['membres' => 3, 'client' => 2, 'retenus' => 1])
        ->and(cprLot($this->ws, [], [$c])->compteurs)->toMatchArray(['client' => 1, 'retenus' => 0]);
});

test('sélection : opposition, demande RGPD et presse passent avant « client »', function () {
    [$o] = cprFiche($this, 'o@client.example.test', ['lifecycle_stage' => 'client']);
    cprOpposer('o@client.example.test');
    [$r] = cprFiche($this, 'r@client.example.test', ['lifecycle_stage' => 'client']);
    DB::table('rgpd_requests')->insert(['workspace_id' => $this->ws, 'type' => 'access', 'status' => 'pending', 'subject_email' => 'r@client.example.test']);
    [$j] = cprFiche($this, 'j@client.example.test', ['lifecycle_stage' => 'client'], ['external_ref' => 'journaliste:42']);

    expect(cprLot($this->ws, [$o, $r, $j])->compteurs)->toMatchArray(['opposition' => 1, 'rgpd_en_cours' => 1, 'presse' => 1, 'client' => 0, 'retenus' => 0]);
});

/** Les façons, pour une fiche cliente, de porter `a@prospect.example.test`. */
dataset('cpr_porteuses', [
    'contact' => [[], ['email' => 'a@prospect.example.test']],
    'casse, espaces et alias' => [[], ['email' => ' A+facture@Prospect.example.test']],
    'contact à la corbeille' => [[], ['email' => 'a@prospect.example.test', 'deleted_at' => '2026-11-01']],
    'fiche à la corbeille' => [['deleted_at' => '2026-11-01'], ['email' => 'a@prospect.example.test']],
    'adresse générale' => [['email_generic' => 'A@prospect.example.test'], ['email' => null]],
]);

test('adresse portée aussi par une fiche cliente : écartée à la sélection et au départ, rien ne part', function (array $entreprise, array $contact) {
    [$e, $c] = cprFiche($this, 'a@prospect.example.test');
    [$temoin] = cprFiche($this, 't@prospect.example.test');
    $ins = cprInscrire($this, $c, 'a@prospect.example.test');
    DB::table('envoi_inscriptions')->where('id', $ins)->update(['statut' => 'terminee']); // hors « déjà en séquence » le temps de la sélection
    cprFiche($this, null, $entreprise + ['lifecycle_stage' => 'client'], $contact);

    expect(cprLot($this->ws, [$e, $temoin])->compteurs)->toMatchArray(['client' => 1, 'retenus' => 1]);
    $ins = cprInscrire($this, $c, 'a@prospect.example.test');
    expect(cprCycle($this))->toBe([Sequenceur::ARRETEE => 1])->and($this->faux->appels)->toBe(0)->and(cprEtat($ins))->toBe(['arretee', 'client', 0])
        ->and(DB::table('envoi_messages')->where('workspace_id', $this->ws)->count())->toBe(0);
})->with('cpr_porteuses');

test('sélection : une autre personne de l\'entreprise reste joignable ; l\'adresse d\'un client n\'est jamais un repli', function () {
    [$e] = cprFiche($this, 'a@prospect.example.test');
    $c2 = F::contact($this->ws, $e, 'Zoe', 'Fictif', ['email' => 'zoe.fictif@prospect.example.test']);
    [$g] = cprFiche($this, 'contact@general.example.test');
    cprFiche($this, 'a@prospect.example.test', ['lifecycle_stage' => 'client', 'email_generic' => 'contact@general.example.test']);
    DB::table('envoi_reglages')->updateOrInsert(['workspace_id' => $this->ws, 'cle' => 'envoi.repli_generique'], ['valeur' => 'true', 'auteur' => 'test']);

    $lot = cprLot($this->ws, [$e, $g]);
    expect(array_column($lot->destinataires, 'contactId'))->toBe([$c2])->and($lot->compteurs)->toMatchArray(['client' => 1, 'retenus' => 1]);
});

test('cloisonnement : un client d\'un autre espace ne retire personne, sous la RLS comme sous le propriétaire', function () {
    [$e, $c] = cprFiche($this, 'a@prospect.example.test');
    $ins = cprInscrire($this, $c, 'a@prospect.example.test');
    DB::table('envoi_inscriptions')->where('id', $ins)->update(['statut' => 'terminee']);
    $autre = F::espace('zz-cpr-autre');
    cprFiche($this, 'a@prospect.example.test', ['lifecycle_stage' => 'client', 'email_generic' => 'a@prospect.example.test'], [], $autre);

    expect(cprLot($this->ws, [$e])->compteurs)->toMatchArray(['client' => 0, 'retenus' => 1]);
    $ins = cprInscrire($this, $c, 'a@prospect.example.test');
    WorkspaceContext::set($this->ws);
    expect(cprSequenceur($this)->executer($this->ws, $this->lundi))->toBe([Sequenceur::ENVOYE => 1])->and($this->faux->appels)->toBe(1);
});

test('relance : l\'adresse devenue celle d\'un client après la première étape ne reçoit pas la deuxième', function (bool $devientCliente) {
    [, $c] = cprFiche($this, 'a@prospect.example.test');
    $s = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $s, 'workspace_id' => $this->ws, 'nom' => 'ZZ relance', 'fenetre_debut' => 9, 'fenetre_fin' => 17]);
    foreach ([1, 2] as $rang) {
        DB::table('envoi_sequence_etapes')->insert(['workspace_id' => $this->ws, 'sequence_id' => $s, 'rang' => $rang, 'delai_jours_ouvres' => $rang - 1, 'sujet' => 'Sujet', 'corps' => "Corps {$rang}"]);
    }
    DB::table('envoi_verdicts_adresse')->insert(['workspace_id' => $this->ws, 'empreinte_adresse' => ListeSuppression::empreinte('a@prospect.example.test'), 'verdict' => 'valide', 'verifie_le' => $this->lundi->modify('-2 days')->format('c'), 'source' => 'test']);
    $ins = (new Inscriptions(new LecteurFicheDb))->inscrire($this->ws, $s, $c, $this->lundi);
    expect(cprCycle($this))->toBe([Sequenceur::ENVOYE => 1]);
    if ($devientCliente) {
        cprFiche($this, 'a@prospect.example.test', ['lifecycle_stage' => 'client']);
    }

    $t = cprEcheance($this, $ins);
    expect(cprApp($this->ws, fn () => cprSequenceur($this, $t)->executer($this->ws, $t)))->toBe([$devientCliente ? Sequenceur::ARRETEE : Sequenceur::ENVOYE => 1])
        ->and($this->faux->appels)->toBe($devientCliente ? 1 : 2)->and(cprEtat($ins)[1])->toBe($devientCliente ? 'client' : null);
})->with(['cliente' => true, 'témoin' => false]);

test('repli sur l\'adresse générale : rien ne part si elle est aussi celle d\'un client', function (bool $cliente) {
    [$e, $c] = cprFiche($this, 'contact@general.example.test');
    DB::table('envoi_reglages')->updateOrInsert(['workspace_id' => $this->ws, 'cle' => 'envoi.repli_generique'], ['valeur' => 'true', 'auteur' => 'test']);
    $s = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $s, 'workspace_id' => $this->ws, 'nom' => 'ZZ repli', 'fenetre_debut' => 9, 'fenetre_fin' => 17]);
    DB::table('envoi_verdicts_adresse')->insert(['workspace_id' => $this->ws, 'empreinte_adresse' => ListeSuppression::empreinte('contact@general.example.test'), 'verdict' => 'risque', 'motif' => 'generique', 'verifie_le' => $this->lundi->modify('-2 days')->format('c'), 'source' => 'test']);
    DB::table('envoi_inscriptions')->insert(['id' => $ins = (string) Str::uuid(), 'workspace_id' => $this->ws, 'sequence_id' => $s, 'contact_id' => $c, 'entreprise_id' => $e, 'empreinte_adresse' => ListeSuppression::empreinte('contact@general.example.test'),
        'repli_generique' => true, 'prochaine_echeance' => $this->lundi->format('c'), 'version_figee' => json_encode(['fenetre' => ['debut' => 9, 'fin' => 17], 'etapes' => [['rang' => 1, 'delai_jours_ouvres' => 0, 'sujet' => 'Sujet', 'corps' => 'Corps']]])]);
    if ($cliente) {
        cprFiche($this, null, ['lifecycle_stage' => 'client', 'email_generic' => 'contact@general.example.test']);
    }

    expect(cprCycle($this))->toBe([$cliente ? Sequenceur::ARRETEE : Sequenceur::ENVOYE => 1])->and($this->faux->appels)->toBe($cliente ? 0 : 1)->and(cprEtat($ins)[1])->toBe($cliente ? 'client' : null);
})->with(['cliente' => true, 'témoin' => false]);

test('« Puis-je écrire à… ? » : non, motif « client », pour une fiche cliente ou une adresse partagée avec elle ; l\'opposition se dit d\'abord', function () {
    foreach (['f@client.example.test' => ['lifecycle_stage' => 'client'], 'a@prospect.example.test' => [], 't@prospect.example.test' => []] as $adresse => $fiche) {
        [, $c] = cprFiche($this, $adresse, $fiche);
        cprInscrire($this, $c, $adresse);
    }
    cprFiche($this, 'a@prospect.example.test', ['lifecycle_stage' => 'client', 'deleted_at' => '2026-11-01']);
    cprFiche($this, 't@prospect.example.test', ['lifecycle_stage' => 'client'], [], F::espace('zz-cpr-autre'));
    $puisJe = fn (string $a): array => cprApp($this->ws, fn () => app(PuisJeEcrire::class)->repondre($this->ws, $a, $this->lundi));

    expect($puisJe('f@client.example.test'))->toBe(['peut' => false, 'motif' => 'client'])->and($puisJe('A@prospect.example.test'))->toBe(['peut' => false, 'motif' => 'client'])
        ->and($puisJe('t@prospect.example.test'))->toBe(['peut' => true, 'motif' => null]);
    cprOpposer('f@client.example.test');
    cprOpposer('a@prospect.example.test');
    expect($puisJe('f@client.example.test')['motif'])->toBe('opposition')->and($puisJe('a@prospect.example.test')['motif'])->toBe('opposition');
});

// ── Oppositions ──────────────────────────────────────────────────────────────

test('sélection : une adresse partagée avec un client ET opposée est comptée en opposition', function () {
    [$e] = cprFiche($this, 'a@prospect.example.test');
    cprFiche($this, 'a@prospect.example.test', ['lifecycle_stage' => 'client']);
    cprOpposer('a@prospect.example.test');

    expect(cprLot($this->ws, [$e])->compteurs)->toMatchArray(['opposition' => 1, 'client' => 0, 'retenus' => 0]);
});

test('client ET opposé au départ : l\'opposition l\'emporte, sa trace arrête aussi les collègues, aucune opposition ne change', function () {
    [$e, $c] = cprFiche($this, 'a@prospect.example.test');
    $collegue = F::contact($this->ws, $e, 'Zoe', 'Fictif', ['email' => 'zoe@prospect.example.test', 'email_status' => 'valid', 'created_at' => $this->lundi->modify('-3 days'), 'first_info_at' => $this->lundi->modify('-3 days')]);
    cprFiche($this, 'a@prospect.example.test', ['lifecycle_stage' => 'client']);
    $ins = cprInscrire($this, $c, 'a@prospect.example.test');
    $ins2 = cprInscrire($this, $collegue, 'zoe@prospect.example.test');
    DB::table('envoi_inscriptions')->where('id', $ins2)->update(['prochaine_echeance' => $this->lundi->modify('-1 minute')->format('c')]);
    DB::table('envoi_inscriptions')->where('id', $ins)->update(['prochaine_echeance' => $this->lundi->modify('-2 minutes')->format('c')]);
    cprOpposer('a@prospect.example.test');
    DB::table('rgpd_requests')->insert(['workspace_id' => $this->ws, 'type' => 'opposition', 'status' => 'processing', 'subject_email' => 'autre@prospect.example.test']);
    $photo = fn (): array => array_map(fn (string $t) => DB::table($t)->orderBy('id')->get()->toArray(), ['opt_out', 'rgpd_requests', 'envoi_oppositions', 'envoi_oppositions_registre', 'entreprises_ne_pas_demarcher']);
    $avant = $photo();

    cprCycle($this);

    expect($this->faux->appels)->toBe(0)->and(cprEtat($ins)[1])->toBe('garde:opposition')->and(cprEtat($ins2))->toBe(['arretee', 'entreprise_arretee', 0])
        ->and($photo())->toEqual($avant)
        ->and(DB::table('envoi_inscriptions_evenements')->where('inscription_id', $ins)->where('evenement', 'opposition')->count())->toBe(1);
});
