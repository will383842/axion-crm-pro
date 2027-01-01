<?php

/**
 * Message d'information seul (art. 14 RGPD) : une personne gardée 30 jours ou plus sans avoir été informée reçoit UN message sans offre ; la
 * prospection ne s'ouvre qu'après sa livraison et 15 jours pleins. Données FICTIVES, faux serveur, aucun réseau.
 */

use App\Crm\Campagnes\EligibiliteAdresse;
use App\Crm\FichesProtegees;
use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Envoi\Chauffe\ResolveurEnMemoire;
use App\Envoi\Chauffe\ResolveurFournisseur;
use App\Envoi\Conformite\InformationDonnee;
use App\Envoi\Conformite\PuisJeEcrire;
use App\Envoi\Conformite\RegistreOppositionLinkedin;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\EmpreinteTemoin;
use App\Envoi\Gardes\DemandeEnvoi;
use App\Envoi\Gardes\EnvoiAutorise;
use App\Envoi\Information\EligibiliteInformation;
use App\Envoi\Information\FileInformation;
use App\Envoi\Information\MessageInformation;
use App\Envoi\PasserelleLocale;
use App\Envoi\Reglages\DepotReglages;
use App\Envoi\Sequence\Inscriptions;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Envoi\Sequence\RefusSequenceur;
use App\Envoi\Sequence\Sequenceur;
use App\Envoi\Sequence\SourceExpeditionDb;
use App\Envoi\Simulateur\FauxServeurEnvoi;
use App\Socle\Espace\FonctionsEspace;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Support\AuteurRegistre;
use Tests\Support\BancCampagne;
use Tests\Support\DoublonsFixtures as F;
use Tests\Support\ServeurEspion;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->group('envoi', 'rgpd');

beforeEach(function () {
    config(['envoi.cle_desinscription' => str_repeat('k', 40), 'envoi.cle_empreinte' => str_repeat('c', 40), 'envoi.desinscription_hote' => 'app',
        'envoi.desinscription_hotes' => ['app' => 'https://app.example.test', 'api' => 'https://api.example.test'],
        'envoi.information_active' => true, 'envoi.liens.mode' => 'bloquer',
        'notice.responsable' => 'ZZ Responsable SAS', 'notice.adresse' => '1 rue de l\'Exemple, 00000 Ville-Test', 'notice.contact' => 'donnees@zz-responsable.example.test',
        'notice.duree' => '3 ans après le dernier contact', 'notice.valide' => true]);
    app()->instance(ResolveurFournisseur::class, new ResolveurEnMemoire);
    $this->lundi = new DateTimeImmutable('2026-11-16 10:00:00', new DateTimeZone('Europe/Paris'));
    $this->travelTo($this->lundi);
    $this->ws = miEspace();
});

afterEach(function () {
    try {
        WorkspaceContext::clear();
    } catch (Throwable) {
    }
});

function miEspace(): string
{
    $ws = AuteurRegistre::espace('zz-mi');
    DB::table('workspaces')->where('id', $ws)->update(['settings' => json_encode(['produits' => ['envoi' => 'actif']])]);
    FonctionsEspace::regler($ws, 'federations', true);
    (new DepotSocleDb)->eteindreTemoins($ws, 'test-mi');
    WorkspaceContext::run($ws, function () use ($ws): void {
        app(DepotReglages::class)->enregistrerIdentite($ws, ['raison_sociale' => 'ZZ Expéditeur', 'forme' => 'SAS', 'adresse_postale' => '2 rue du Test', 'signature' => 'x',
            'lien_rendez_vous' => null, 'bloc_information' => 'Découvrez notre OFFRE-DE-LESPACE.'], 'test');
        $domaine = 'zz-' . substr($ws, 0, 8) . '.example.test';
        DB::table('envoi_domaines')->insert(['workspace_id' => $ws, 'nom' => $domaine, 'achete_le' => '2026-01-01', 'flux' => 'prospection']);
        DB::table('envoi_boites')->insert(['workspace_id' => $ws, 'adresse' => 'contact@' . $domaine, 'hote' => 'imap.example.test', 'port' => 587, 'identifiants_chiffres' => 'x']);
    });

    return $ws;
}

/** Un contact nominatif, vérifié, collecté il y a `$jours` jours à l'annuaire public, jamais informé. */
function miContact(object $t, string $adresse, int $jours = 60, array $contact = [], array $fiche = [], ?string $ws = null, bool $verdict = true): int
{
    $ws ??= $t->ws;

    return WorkspaceContext::run($ws, function () use ($t, $adresse, $jours, $contact, $fiche, $ws, $verdict): int {
        $e = F::fiche($ws, 'ZZ ' . Str::random(6), ['country_code' => 'FR', ...$fiche]);
        F::lier($ws, $e, F::tag($ws, FichesProtegees::TAG_FEDERATIONS));
        if ($verdict) {
            DB::table('envoi_verdicts_adresse')->insert(['workspace_id' => $ws, 'empreinte_adresse' => ListeSuppression::empreinte($adresse), 'verdict' => 'valide', 'verifie_le' => $t->lundi->modify('-2 days')->format('c'), 'source' => 'test']);
        }

        return (int) DB::table('contacts')->insertGetId(['workspace_id' => $ws, 'company_id' => $e, 'last_name' => 'Nom-' . Str::random(6), 'email' => $adresse, 'email_status' => 'valid',
            'discovery_source' => 'annuaire-entreprises', 'sources' => '["annuaire-entreprises"]', 'created_at' => $t->lundi->modify("-{$jours} days")->format('c'), ...$contact]);
    });
}

function miDns(string $ws, DateTimeImmutable $quand): void
{
    $jour = $quand->format('c');
    DB::table('envoi_domaines')->where('workspace_id', $ws)->update(['dmarc_verifie_le' => $jour, 'spf_verifie_le' => $jour, 'dkim_verifie_le' => $jour]);
}

/** Met en file pour de bon. @return array<string, int> */
function miFile(object $t, ?string $ws = null, bool $appliquer = true): array
{
    $ws ??= $t->ws;

    return WorkspaceContext::run($ws, function () use ($t, $ws, $appliquer): array {
        miDns($ws, $t->lundi);

        return app(FileInformation::class)->passer($ws, $t->lundi, $appliquer);
    });
}

function miInscription(object $t, int $contact, ?string $ws = null): ?object
{
    return DB::table('envoi_inscriptions')->where('workspace_id', $ws ?? $t->ws)->where('contact_id', $contact)->orderByDesc('inscrite_le')->first();
}

/** Un tour du séquenceur de production. @return array{0: array<string, int>, 1: list<object>} bilan et messages reçus par le serveur */
function miCycle(object $t, ?DateTimeImmutable $quand = null, ?string $ws = null): array
{
    $ws ??= $t->ws;
    $quand ??= $t->lundi;
    $t->travelTo($quand);
    $recus = [];
    $passerelle = new PasserelleLocale(new FauxServeurEnvoi, new DepotSocleDb, true, 300, fn () => $quand, $ws, 300, fn () => WorkspaceContext::current());
    $serveur = new ServeurEspion(function ($m) use ($passerelle, &$recus) {
        $r = $passerelle->injecter($m);
        if ($r->accepte) {
            $recus[] = $m;
        }

        return $r;
    });
    $bilan = WorkspaceContext::run($ws, function () use ($ws, $quand, $serveur): array {
        miDns($ws, $quand);

        return app(SourceExpeditionDb::class)->sequenceurPour($ws, $serveur, new LecteurFicheDb)->executer($ws, $quand);
    });

    return [$bilan, $recus];
}

function miLivre(object $t, int $contact, string $geste = 'livre'): void
{
    WorkspaceContext::run($t->ws, function () use ($t, $contact, $geste): void {
        $ins = miInscription($t, $contact);
        $id = (string) DB::table('envoi_injections_locales')->where('workspace_id', $t->ws)->where('cle_idempotence', Sequenceur::cleDepart((string) $ins->id, 1))->value('id_injection');
        DB::transaction(fn () => (new InformationDonnee)->{$geste}($t->ws, $id));
    });
}

/** La PORTE, pour un message de prospection (ou le message d'information). */
function miPorte(object $t, int $contact, ?DateTimeImmutable $quand = null, bool $information = false): ?string
{
    return WorkspaceContext::run($t->ws, function () use ($t, $contact, $quand, $information): ?string {
        $quand ??= $t->lundi;
        miDns($t->ws, $quand);
        $f = (new LecteurFicheDb)->lire($t->ws, $contact);

        return EnvoiAutorise::verifier(new DemandeEnvoi($t->ws, $f->email, $f->occurrences, $f->pays, $f->siren, 'zz-' . substr($t->ws, 0, 8) . '.example.test', 'ZZ SAS', $f->collecteeLe, $f->premiereInfoLe, $f->segment, information: $information), $quand)->refus;
    });
}

function miInformer(object $t, int $contact, string $quand): void
{
    DB::table('contacts')->where('id', $contact)->update(['first_info_at' => (new DateTimeImmutable($quand, new DateTimeZone('Europe/Paris')))->format('c')]);
}

/** Contact transmis par un tiers ; `$statut` : décision humaine sur la transmission. */
function miTransmis(object $t, int $contact, string $statut = 'validee', ?string $version = 'information-article-14/v5', int $recuIlYa = 3): void
{
    $ref = 'site:transmission:' . Str::uuid();
    $recu = $t->lundi->modify("-{$recuIlYa} days")->format('c');
    WorkspaceContext::run($t->ws, function () use ($t, $contact, $statut, $version, $ref, $recu): void {
        DB::table('contacts_provenances_tiers')->insert(['workspace_id' => $t->ws, 'contact_id' => $contact, 'origine' => 'apporteur', 'reference_externe' => $ref, 'information_tiers_version' => $version, 'recu_le' => $recu]);
        DB::table('reseau_enrichissements')->insert(['workspace_id' => $t->ws, 'event_id' => (string) Str::uuid(), 'subject_ref' => $ref, 'apporteur_ref' => 'site:apporteur:' . Str::uuid(), 'type' => 'entreprise_interlocuteur',
            'charge' => '{}', 'action_proposee' => 'creer', 'statut' => $statut, 'recu_le' => $recu, ...($statut === 'validee' ? ['decidee_par' => (string) Str::uuid(), 'decidee_le' => $recu] : [])]);
        DB::table('contacts')->where('id', $contact)->update(['discovery_source' => 'apporteur', 'sources' => '["apporteur"]']);
    });
}

/** Le texte lu par la personne : [version texte, version HTML sans balises]. */
function miLire(string $brut): array
{
    preg_match('/boundary="([^"]+)"/', $brut, $b);
    [, $texte, $html] = explode('--' . $b[1], $brut);
    $corps = fn (string $p): string => quoted_printable_decode(explode("\r\n\r\n", $p, 2)[1]);

    return [$corps($texte), html_entity_decode(strip_tags($corps($html)), ENT_QUOTES | ENT_HTML5, 'UTF-8'), $corps($html)];
}

// ── 1. Le message ───────────────────────────────────────────────────────────

test('le message dit tout ce que l\'article 14 exige, rien d\'autre : ni offre, ni lien, ni suivi', function () {
    $c = miContact($this, 'dest@client.example.test');
    expect(miFile($this))->toMatchArray(['mis_en_file' => 1]);
    [$bilan, $recus] = miCycle($this);
    expect($bilan)->toBe(['envoye' => 1])->and($recus)->toHaveCount(1);
    [$texte, $vu, $html] = miLire($recus[0]->corps);

    foreach ([$texte, $vu] as $lu) {
        expect($lu)->toContain('ZZ Responsable SAS')->toContain('1 rue de l\'Exemple, 00000 Ville-Test')->toContain('donnees@zz-responsable.example.test')
            ->toContain('Annuaire des Entreprises')->toContain('3 ans après le dernier contact')->toContain('CNIL')->toContain('opposition')
            ->toContain('information-article-14/v5')->toContain('Se désinscrire');
        expect($lu)->not->toContain('OFFRE-DE-LESPACE')->not->toContain('ZZ Expéditeur')
            ->and(preg_match('/v[ée]rif|ind[ée]pendant|freelance|apporteur|\[|\{\{/iu', $lu))->toBe(0);
    }
    // Un seul lien, celui de l'opposition en un clic ; aucune image ni mesure.
    preg_match_all('~https?://[^\s"<]+~', $texte . "\n" . $html, $liens);
    expect(array_unique($liens[0]))->toHaveCount(1)->and($liens[0][0])->toStartWith('https://app.example.test/')->and($html)->not->toContain('<img');
    expect($recus[0]->corps)->toContain('List-Unsubscribe-Post: List-Unsubscribe=One-Click')->and($recus[0]->sujet)->toBe(MessageInformation::OBJET);
    expect(MessageInformation::VERSION)->toBe('information-article-14/v5')->and(miInscription($this, $c)->statut)->toBe('terminee');
});

test('la source écrite est celle de la fiche ; une source inconnue ou à moitié connue = aucun message', function (?string $decouverte, string $sources, ?string $attendu) {
    $c = miContact($this, 'dest@client.example.test', 60, ['discovery_source' => $decouverte, 'sources' => $sources]);
    $bilan = miFile($this);
    if ($attendu === null) {
        expect($bilan)->toMatchArray(['mis_en_file' => 0, 'ferme:' . EligibiliteInformation::SOURCE_INCONNUE => 1])->and(miInscription($this, $c))->toBeNull();

        return;
    }
    [, $recus] = miCycle($this);
    expect(miLire($recus[0]->corps)[0])->toContain($attendu);
})->with([
    'mentions légales' => ['mentions-legales', '["mentions-legales"]', 'mentions légales'],
    'salon' => ['gofab-2026', '["gofab-2026"]', 'salon GOFAB'],
    'deux sources connues' => ['annuaire-entreprises', '["annuaire-entreprises","mentions-legales"]', 'mentions légales'],
    'aucune' => [null, '[]', null],
    'inconnue' => ['zz-source', '["zz-source"]', null],
    'une connue, une inconnue' => ['annuaire-entreprises', '["annuaire-entreprises","zz-source"]', null],
]);

test('le contenu vient du code : une étape réécrite en base ne fait partir aucune offre par ce chemin', function () {
    miContact($this, 'dest@client.example.test');
    miFile($this);
    DB::table('envoi_sequence_etapes')->where('workspace_id', $this->ws)->update(['sujet' => 'PROMO', 'corps' => 'Achetez PROMO']);
    // La version figée d'une autre inscription, écrite avec cette étape réécrite.
    $b = miContact($this, 'b@autre.example.test');
    WorkspaceContext::run($this->ws, fn () => (new Inscriptions(new LecteurFicheDb))->inscrire($this->ws, MessageInformation::sequence($this->ws), $b, $this->lundi));
    [, $recus] = miCycle($this);
    expect($recus)->toHaveCount(2);
    foreach ($recus as $m) {
        expect($m->corps . $m->sujet)->not->toContain('PROMO')->and(miLire($m->corps)[0])->toContain('information-article-14/v5');
    }
});

test('une étape de plus dans la séquence d\'information : rien ne part, aucune relance possible', function () {
    $c = miContact($this, 'dest@client.example.test');
    miFile($this);
    DB::table('envoi_sequence_etapes')->insert(['workspace_id' => $this->ws, 'sequence_id' => MessageInformation::sequence($this->ws), 'rang' => 2, 'delai_jours_ouvres' => 1, 'sujet' => 's', 'corps' => 'c']);
    DB::table('envoi_inscriptions')->where('contact_id', $c)->update(['statut' => 'arretee', 'motif_arret' => 'test']);
    $b = miContact($this, 'b@autre.example.test');
    WorkspaceContext::run($this->ws, fn () => (new Inscriptions(new LecteurFicheDb))->inscrire($this->ws, MessageInformation::sequence($this->ws), $b, $this->lundi));
    [$bilan, $recus] = miCycle($this);
    expect($recus)->toBe([])->and($bilan)->toBe(['arretee' => 1]);
});

test('notice non validée ou incomplète : le message n\'est pas prêt, rien n\'est mis en file ni envoyé', function (string $cle, mixed $valeur) {
    $c = miContact($this, 'dest@client.example.test');
    miFile($this);
    config([$cle => $valeur]);
    expect(MessageInformation::pret())->toBeFalse();
    [$bilan, $recus] = miCycle($this);
    expect($recus)->toBe([])->and($bilan)->toBe(['reporte' => 1]);
    $ins = miInscription($this, $c);
    expect($ins->statut)->toBe('active')->and((int) $ins->reports)->toBe(0)->and(DB::table('envoi_messages')->where('inscription_id', $ins->id)->count())->toBe(0);
    expect(fn () => miFile($this))->toThrow(RuntimeException::class);
})->with([
    'non validée' => ['notice.valide', false],
    'responsable à renseigner' => ['notice.responsable', '[nom du responsable de traitement à renseigner]'],
    'adresse vide' => ['notice.adresse', ''],
    'contact à renseigner' => ['notice.contact', '[adresse de contact à renseigner]'],
    'contact sur le site principal' => ['notice.contact', 'donnees@axion-ia.com'],
    'durée vide' => ['notice.duree', ' '],
]);

// ── 2. Un seul, jamais relancé ──────────────────────────────────────────────

test('un seul message par personne : ni relance, ni second passage, même après un rebond ou une adresse corrigée', function () {
    $c = miContact($this, 'dest@client.example.test');
    miFile($this);
    miCycle($this);
    miLivre($this, $c);
    miLivre($this, $c, 'rebond');
    DB::table('contacts')->where('id', $c)->update(['email' => 'corrigee@client.example.test']);
    DB::table('envoi_verdicts_adresse')->insert(['workspace_id' => $this->ws, 'empreinte_adresse' => ListeSuppression::empreinte('corrigee@client.example.test'), 'verdict' => 'valide', 'verifie_le' => $this->lundi->format('c'), 'source' => 'test']);
    expect(DB::table('contacts')->where('id', $c)->value('first_info_at'))->toBeNull()
        ->and(miFile($this))->toMatchArray(['mis_en_file' => 0, 'ferme:' . EligibiliteInformation::DEJA_DESTINATAIRE => 1]);
    [, $recus] = miCycle($this, $this->lundi->modify('+30 days'));
    expect($recus)->toBe([])->and(miPorte($this, $c, $this->lundi->modify('+30 days')))->not->toBeNull();
});

test('un seul message par adresse, tous espaces confondus, même sous un alias et même si l\'autre espace est à la corbeille', function (string $seconde, bool $corbeille, string $mode) {
    miContact($this, 'dest@client.example.test');
    miFile($this);
    $autre = miEspace();
    $c = miContact($this, $seconde, ws: $autre);
    if ($corbeille) {
        DB::table('workspaces')->where('id', $this->ws)->update(['deleted_at' => now()]);
    }
    $bilan = BancCampagne::sous($mode, fn () => miFile($this, $autre));
    expect($bilan)->toMatchArray(['mis_en_file' => 0, 'ferme:' . EligibiliteInformation::DEJA_DESTINATAIRE => 1])->and(miInscription($this, $c, $autre))->toBeNull();
})->with([
    'même adresse' => ['DEST@client.example.test', false, 'proprio'],
    'sous RLS' => ['dest@client.example.test', false, 'app'],
    'alias' => ['dest+salon@client.example.test', false, 'proprio'],
    'corbeille' => ['dest@client.example.test', true, 'proprio'],
]);

test('deux fiches portant la même adresse : une seule mise en file, et le compte à blanc dit la même chose', function () {
    miContact($this, 'dest@client.example.test');
    miContact($this, 'dest@client.example.test', verdict: false);
    expect(miFile($this, appliquer: false))->toMatchArray(['seraient_informes' => 1, 'ferme:' . EligibiliteInformation::DEJA_DESTINATAIRE => 1])
        ->and(DB::table('envoi_inscriptions')->count())->toBe(0)
        ->and(miFile($this))->toMatchArray(['mis_en_file' => 1, 'ferme:' . EligibiliteInformation::DEJA_DESTINATAIRE => 1]);
});

test('au départ : une inscription d\'information en double dans un autre espace arrête celle-ci', function () {
    miContact($this, 'dest@client.example.test');
    $autre = miEspace();
    $c = miContact($this, 'dest@client.example.test', ws: $autre);
    miFile($this);
    WorkspaceContext::run($autre, function () use ($autre, $c): void {
        DB::table('envoi_sequences')->insert(['id' => MessageInformation::sequence($autre), 'workspace_id' => $autre, 'nom' => 'x']);
        DB::table('envoi_sequence_etapes')->insert(['workspace_id' => $autre, 'sequence_id' => MessageInformation::sequence($autre), 'rang' => 1, 'sujet' => 's', 'corps' => 'c']);
        (new Inscriptions(new LecteurFicheDb))->inscrire($autre, MessageInformation::sequence($autre), $c, $this->lundi);
    });
    [, $recus] = miCycle($this, ws: $autre);
    expect($recus)->toBe([])->and(miInscription($this, $c, $autre)->motif_arret)->toBe('garde:' . EligibiliteInformation::DEJA_DESTINATAIRE);
});

test('deux espaces qui inscrivent la même adresse au même instant passent l\'un après l\'autre : verrou commun, alias compris', function () {
    $libre = fn (): bool => (bool) DB::connection('pgsql_owner')->selectOne('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 0)) AS ok', ['envoi_information|' . ListeSuppression::empreinte('dest@client.example.test')])->ok;
    miContact($this, 'dest+salon@client.example.test');
    expect($libre())->toBeTrue();
    miFile($this); // la transaction du test tient le verrou jusqu'à sa fin
    expect($libre())->toBeFalse();
});

// ── 3. Quand la prospection s'ouvre ─────────────────────────────────────────

test('la prospection reste fermée avant, à l\'envoi, à la livraison et pendant 15 jours pleins, puis s\'ouvre', function () {
    $c = miContact($this, 'dest@client.example.test');
    expect(miPorte($this, $c))->toBe(EnvoiAutorise::ART14_DEPASSE);
    miFile($this);
    expect(miPorte($this, $c))->toBe(EnvoiAutorise::ART14_DEPASSE);
    miCycle($this);
    expect(miPorte($this, $c))->toBe(EnvoiAutorise::ART14_DEPASSE); // accepté, pas encore livré
    miLivre($this, $c);
    expect(miPorte($this, $c))->toBe(EnvoiAutorise::ART14_DELAI);
    $minuit = $this->lundi->setTime(0, 0);
    expect(miPorte($this, $c, $minuit->modify('+15 days')->setTime(23, 59)))->toBe(EnvoiAutorise::ART14_DELAI)
        ->and(miPorte($this, $c, $minuit->modify('+16 days')->setTime(0, 1)))->toBeNull();
});

test('informé à temps (moins de 30 jours) : la règle d\'avant, sans délai ; à 30 jours ou date inconnue : délai', function () {
    $c = miContact($this, 'dest@client.example.test', 40);
    miInformer($this, $c, '2026-11-05 10:00'); // 29e jour, il y a 11 jours
    expect(miPorte($this, $c))->toBeNull();
    miInformer($this, $c, '2026-11-06 10:00'); // 30e jour
    expect(miPorte($this, $c))->toBe(EnvoiAutorise::ART14_DELAI);
    $d = new DemandeEnvoi($this->ws, 'dest@client.example.test', WorkspaceContext::run($this->ws, fn () => (new LecteurFicheDb)->lire($this->ws, $c)->occurrences), 'FR', null, 'zz-' . substr($this->ws, 0, 8) . '.example.test', 'ZZ SAS', null, $this->lundi->modify('-3 days'), 'federations');
    expect(EnvoiAutorise::verifier($d, $this->lundi)->refus)->toBe(EnvoiAutorise::ART14_DELAI);
});

test('pendant les 15 jours, une inscription de prospection attend sans s\'arrêter ni compter, sauf opposition', function (bool $oppose) {
    $c = miContact($this, 'dest@client.example.test');
    miInformer($this, $c, '2026-11-10 10:00');
    $ins = miProspection($this, $c);
    if ($oppose) {
        F::opposerDomaine($this->ws, 'client.example.test');
    }
    [$bilan, $recus] = miCycle($this);
    expect($recus)->toBe([]);
    $l = DB::table('envoi_inscriptions')->where('id', $ins)->first();
    if ($oppose) {
        expect($l->statut)->toBe('arretee')->and($l->motif_arret)->toBe('garde:' . EnvoiAutorise::OPPOSITION_REGISTRE);
    } else {
        expect($bilan)->toBe(['reporte' => 1])->and($l->statut)->toBe('active')->and((int) $l->reports)->toBe(0);
    }
})->with(['sans opposition' => false, 'opposé' => true]);

/** Une séquence de prospection ordinaire. */
function miProspection(object $t, int $contact): string
{
    return WorkspaceContext::run($t->ws, function () use ($t, $contact): string {
        $sid = (string) Str::uuid();
        DB::table('envoi_sequences')->insert(['id' => $sid, 'workspace_id' => $t->ws, 'nom' => 'Prospection', 'fenetre_debut' => 9, 'fenetre_fin' => 17]);
        DB::table('envoi_sequence_etapes')->insert(['workspace_id' => $t->ws, 'sequence_id' => $sid, 'rang' => 1, 'sujet' => 'Prospection', 'corps' => 'Bonjour']);

        return (new Inscriptions(new LecteurFicheDb))->inscrire($t->ws, $sid, $contact, $t->lundi);
    });
}

/** Une fiche B, collectée il y a 5 jours, à la même adresse : sans le message d'information, son message commercial partirait. */
function miFicheB(object $t, ?string $ws = null, string $adresse = 'dest@client.example.test'): int
{
    return miContact($t, $adresse, 5, ws: $ws, verdict: ($ws ?? $t->ws) !== $t->ws || $adresse !== 'dest@client.example.test');
}

test('BLOQUANT : après un message d\'information, aucun commercial vers la même ADRESSE, quelle que soit la fiche ou l\'espace', function (string $cas, string $mode) {
    $a = miContact($this, 'dest@client.example.test');
    miFile($this);
    miCycle($this);
    if ($cas !== 'non livrée') {
        miLivre($this, $a);
    }
    $ws = $cas === 'autre espace' ? miEspace() : $this->ws;
    if ($cas === 'fiche recréée') {
        DB::table('contacts')->where('id', $a)->update(['deleted_at' => now()]);
    }
    $t = (object) ['ws' => $ws, 'lundi' => $this->lundi];
    $ins = miProspection($t, $cas === 'témoin' ? $a : miFicheB($this, $ws));
    [$bilan, $recus] = BancCampagne::sous($mode, fn () => miCycle($this, $cas === 'non livrée' ? $this->lundi->modify('+2 hours') : $this->lundi->modify('+1 day'), $ws));
    expect($recus)->toBe([]);
    $l = DB::table('envoi_inscriptions')->where('id', $ins)->first();
    expect($bilan)->toBe(['reporte' => 1])->and($l->statut)->toBe('active')->and((int) $l->reports)->toBe(0)->and(DB::table('envoi_messages')->where('inscription_id', $ins)->value('refus'))->toBe(EnvoiAutorise::ART14_DELAI);
})->with(['même espace', 'autre espace', 'fiche recréée', 'non livrée', 'témoin'])->with(['proprio', 'app']);

test('même adresse, autre fiche : fermée jusqu\'au 15e jour à minuit (Paris), ouverte ensuite ; une adresse voisine n\'est jamais concernée', function () {
    $a = miContact($this, 'dest@client.example.test');
    $voisine = miFicheB($this, adresse: 'dest2@client.example.test');
    miFile($this);
    miCycle($this);
    miLivre($this, $a);
    $b = miFicheB($this);
    $jour = fn (int $j, int $h, int $m, string $fuseau = 'Europe/Paris'): DateTimeImmutable => $this->lundi->setTime(0, 0)->modify("+{$j} days")->setTime($h, $m)->setTimezone(new DateTimeZone($fuseau));
    foreach (['Europe/Paris', 'UTC'] as $fuseau) {
        expect(miPorte($this, $b, $jour(15, 23, 59, $fuseau)))->toBe(EnvoiAutorise::ART14_DELAI)->and(miPorte($this, $b, $jour(16, 0, 0, $fuseau)))->toBeNull();
    }
    expect(miPorte($this, $voisine, $this->lundi->modify('+1 day')))->toBeNull();
});

test('même adresse : partie sans preuve de livraison, ou revenue en rebond, elle reste fermée après les 15 jours ; sous un alias aussi', function (string $cas) {
    $a = miContact($this, 'dest@client.example.test');
    miFile($this);
    miCycle($this);
    if ($cas === 'rebond') {
        miLivre($this, $a);
        miLivre($this, $a, 'rebond');
    }
    $b = miFicheB($this, adresse: $cas === 'alias' ? 'dest+salon@client.example.test' : 'dest@client.example.test');
    expect(miPorte($this, $b, $this->lundi->modify('+20 days')))->toBe(EnvoiAutorise::ART14_DELAI);
})->with(['sans preuve', 'rebond', 'alias']);

test('issue inconnue (« reserve ») : l\'adresse reste fermée ; refusé avant tout départ : elle n\'est pas concernée', function () {
    miContact($this, 'dest@client.example.test');
    miFile($this);
    miCycle($this);
    $b = miFicheB($this);
    DB::table('envoi_messages')->update(['statut' => 'reserve']);
    expect(miPorte($this, $b, $this->lundi->modify('+1 day')))->toBe(EnvoiAutorise::ART14_DELAI);
    DB::table('envoi_messages')->update(['statut' => 'refuse']);
    expect(miPorte($this, $b, $this->lundi->modify('+1 day')))->toBeNull();
});

test('informée à temps et livrée (contact transmis) : aucun délai pour une autre fiche de la même adresse', function () {
    $a = miContact($this, 'dest@client.example.test', 3);
    miTransmis($this, $a);
    miFile($this);
    miCycle($this);
    miLivre($this, $a);
    expect(miPorte($this, miFicheB($this), $this->lundi->modify('+1 day')))->toBeNull();
});

test('le contrôle par adresse coûte UNE requête, quel que soit le nombre d\'espaces, et laisse l\'espace courant en place', function () {
    miEspace();
    miEspace();
    $b = miFicheB($this, adresse: 'seule@client.example.test');
    $compte = function (bool $information) use ($b): array {
        DB::enableQueryLog();
        DB::flushQueryLog();
        expect(miPorte($this, $b, information: $information))->toBeNull();
        $sql = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        return $sql;
    };
    [$commercial, $information] = [$compte(false), $compte(true)];
    expect(count($commercial) - count($information))->toBe(1)->and(array_values(array_filter($commercial, fn (string $q): bool => str_contains($q, 'envoi_information_ferme'))))->toHaveCount(1);
    WorkspaceContext::run($this->ws, function (): void {
        app(EligibiliteInformation::class)->informationRecente('dest@client.example.test', $this->lundi);
        expect(WorkspaceContext::current())->toBe($this->ws)->and(DB::selectOne("SELECT current_setting('app.current_workspace_id') AS v")->v)->toBe($this->ws);
    });
});

test('lecture impossible : rien ne part, l\'inscription commerciale reste active et repassera', function () {
    $ins = miProspection($this, miFicheB($this, adresse: 'seule@client.example.test'));
    DB::statement('ALTER FUNCTION public.envoi_information_ferme(text[], timestamptz) RENAME TO envoi_information_ferme_absente');
    [$bilan, $recus] = miCycle($this);
    expect($recus)->toBe([])->and($bilan)->toBe(['erreur' => 1])->and(DB::table('envoi_inscriptions')->where('id', $ins)->value('statut'))->toBe('active');
    DB::statement('ALTER FUNCTION public.envoi_information_ferme_absente(text[], timestamptz) RENAME TO envoi_information_ferme');
    expect(miCycle($this, $this->lundi->modify('+2 hours'))[1])->toHaveCount(1);
});

test('réponse vide de la lecture par adresse : tenue pour « fermé »', function () {
    $b = miFicheB($this, adresse: 'seule@client.example.test');
    expect(miPorte($this, $b))->toBeNull();
    DB::statement('CREATE OR REPLACE FUNCTION public.envoi_information_ferme(empreintes text[], maintenant timestamptz) RETURNS boolean LANGUAGE sql AS $f$ SELECT NULL::boolean $f$');
    expect(miPorte($this, $b))->toBe(EnvoiAutorise::ART14_DELAI);
});

// ── 4. Exclus ───────────────────────────────────────────────────────────────

test('exclus : ils restent fermés, comptés avec leur motif, et rien n\'est mis en file', function (string $motif, Closure $preparer) {
    $c = $preparer($this);
    $bilan = miFile($this);
    expect($bilan)->toMatchArray(['mis_en_file' => 0, 'ferme:' . $motif => 1])->and(DB::table('envoi_inscriptions')->count())->toBe(0);
    // Même mise en file de force, le séquenceur refuse : la garde est au départ, pas seulement à l'entrée.
    WorkspaceContext::run($this->ws, function () use ($c): void {
        $s = MessageInformation::sequence($this->ws);
        DB::table('envoi_sequences')->insertOrIgnore(['id' => $s, 'workspace_id' => $this->ws, 'nom' => 'x']);
        DB::table('envoi_sequence_etapes')->insertOrIgnore(['workspace_id' => $this->ws, 'sequence_id' => $s, 'rang' => 1, 'sujet' => 's', 'corps' => 'c']);
        (new Inscriptions(new LecteurFicheDb))->inscrire($this->ws, $s, $c, $this->lundi);
    });
    expect(miCycle($this)[1])->toBe([]);
})->with(function () {
    $base = fn (array $contact = [], array $fiche = [], string $adresse = 'dest@client.example.test', int $jours = 60) => fn (object $t) => miContact($t, $adresse, $jours, $contact, $fiche);
    $puis = fn (Closure $geste) => function (object $t) use ($geste): int {
        $c = miContact($t, 'dest@client.example.test');
        WorkspaceContext::run($t->ws, fn () => $geste($t, $c));

        return $c;
    };

    return [
        'plus de trois ans sans échange' => [EligibiliteInformation::TROP_ANCIENNE, $base(jours: 1200)],
        'plus de trois ans, échange lui aussi trop vieux' => [EligibiliteInformation::TROP_ANCIENNE, $base(['dernier_echange_initiative_at' => '2023-11-01'], jours: 1500)],
        'adresse générique' => [EligibiliteInformation::ADRESSE_GENERIQUE, $base(adresse: 'contact@client.example.test')],
        'adresse déduite' => [EligibiliteInformation::ADRESSE_DOUTEUSE, $base(['email_pattern' => 'dest@client.example.test'])],
        'particulier (messagerie grand public)' => [EnvoiAutorise::WEBMAIL_PREMIER_CONTACT, $base(adresse: 'jean.zztest@gmail.com')],
        'entreprise individuelle' => [EligibiliteAdresse::ENTREPRISE_INDIVIDUELLE, $base(fiche: ['legal_form' => '1000'])],
        'adresse invalide' => [EligibiliteAdresse::INVALIDE, $base(['email_status' => 'invalid'])],
        'presse' => [LecteurFicheDb::EXCLUSION_PRESSE, $base(['sources' => '["presse-2026"]', 'discovery_source' => 'presse-2026'])],
        'opposé : STOP d\'un autre espace' => [EligibiliteInformation::OPPOSE, $puis(function (object $t): void {
            F::opposerDomaine(miEspace(), 'client.example.test');
        })],
        'opposé : lettre d\'information' => [EligibiliteInformation::OPPOSE, $puis(fn () => DB::table('opt_out')->insert(['email' => 'dest@client.example.test', 'email_hash' => ListeSuppression::empreinte('dest@client.example.test'), 'scope' => 'lettre', 'source' => 'test', 'reason' => 'x']))],
        'opposé : candidature' => [EligibiliteInformation::OPPOSE, $puis(fn () => DB::table('opt_out')->insert(['email' => 'dest@client.example.test', 'email_hash' => ListeSuppression::empreinte('dest@client.example.test'), 'scope' => 'vivier', 'source' => 'test', 'reason' => 'x']))],
        'opposé : liste de suppression d\'une autre portée' => [EligibiliteInformation::OPPOSE, $puis(fn () => DB::table('email_suppressions')->insert(['email_hash' => ListeSuppression::empreinte('dest@client.example.test'), 'scope' => 'vivier', 'reason' => 'complaint', 'source' => 'test']))],
        'opposé : profil LinkedIn dans un autre espace' => [EligibiliteInformation::OPPOSE, $puis(function (object $t, int $c): void {
            DB::table('contacts')->where('id', $c)->update(['linkedin_url' => 'https://www.linkedin.com/in/zz-test-profil']);
            DB::table('envoi_oppositions_linkedin')->insert(['id' => (string) Str::uuid(), 'source' => 'manuel', 'workspace_id' => miEspace(), 'empreinte' => RegistreOppositionLinkedin::empreinte('zz-test-profil'), 'valeur_chiffree' => 'fictif', 'motif' => 'test', 'auteur' => 'test']);
        })],
        'opposé : numéro' => [EligibiliteInformation::OPPOSE, $puis(function (object $t, int $c): void {
            DB::table('contacts')->where('id', $c)->update(['phone' => '01 99 00 00 70']);
            F::opposerNumero($t->ws, '+33199000070');
        })],
        'opposé : marque sur la fiche' => [EligibiliteInformation::OPPOSE, $puis(fn (object $t, int $c) => DB::table('contacts')->where('id', $c)->update(['metadata' => '{"telephone_ecarte_le":"2026-10-01"}']))],
        'demande d\'effacement en cours' => [EligibiliteInformation::OPPOSE, $puis(fn (object $t) => DB::table('rgpd_requests')->insert(['workspace_id' => $t->ws, 'type' => 'erasure', 'status' => 'pending', 'subject_email' => 'dest@client.example.test']))],
        'entreprise à ne pas démarcher' => [EligibiliteInformation::NE_PAS_DEMARCHER, $puis(function (object $t, int $c): void {
            $siren = (string) DB::table('companies')->where('id', DB::table('contacts')->where('id', $c)->value('company_id'))->value('siren');
            NePasDemarcher::recevoir($t->ws, [['siren' => $siren, 'siret' => null, 'fin_le' => null]]);
        })],
    ];
});

test('plus de trois ans mais un échange récent : informé ; déjà informé ou collecté depuis moins de 30 jours : aucun message', function () {
    miContact($this, 'a@un.example.test', 1200, ['dernier_echange_initiative_at' => '2026-05-01']);
    miContact($this, 'b@deux.example.test', 60, ['first_info_at' => '2026-10-01']);
    miContact($this, 'c@trois.example.test', 29);
    miContact($this, 'd@quatre.example.test', 30);
    $bilan = miFile($this);
    expect($bilan)->toMatchArray(['mis_en_file' => 2, 'dans_les_temps' => 1])->and(array_sum(array_filter($bilan, fn ($k) => str_starts_with($k, 'ferme:'), ARRAY_FILTER_USE_KEY)))->toBe(0);
});

test('déjà informé par une autre fiche à la même adresse : aucun message', function () {
    miContact($this, 'dest@client.example.test', 60, ['first_info_at' => '2026-10-01']);
    miContact($this, 'dest@client.example.test', verdict: false);
    expect(miFile($this))->toMatchArray(['mis_en_file' => 0, 'ferme:' . EligibiliteInformation::DEJA_INFORME => 1]);
});

test('au départ aussi, une personne gardée depuis moins de 30 jours ne reçoit pas ce message', function () {
    $c = miContact($this, 'dest@client.example.test');
    miFile($this);
    DB::table('contacts')->where('id', $c)->update(['created_at' => $this->lundi->modify('-29 days')->format('c')]);
    expect(miCycle($this)[1])->toBe([])->and(miInscription($this, $c)->motif_arret)->toBe('garde:' . EligibiliteInformation::DANS_LES_TEMPS);
});

test('course : un autre espace inscrit la même adresse pendant l\'attente du verrou, la nôtre n\'est pas mise en file', function () {
    $c = miContact($this, 'dest@client.example.test');
    $autre = miEspace();
    $la = miContact($this, 'dest@client.example.test', ws: $autre);
    $fait = false;
    DB::listen(function ($q) use (&$fait, $autre, $la): void {
        if ($fait || ! str_starts_with((string) ($q->bindings[0] ?? ''), 'envoi_information|')) {
            return;
        }
        $fait = true;
        $s = MessageInformation::sequence($autre);
        DB::table('envoi_sequences')->insert(['id' => $s, 'workspace_id' => $autre, 'nom' => 'x']);
        DB::table('envoi_sequence_etapes')->insert(['workspace_id' => $autre, 'sequence_id' => $s, 'rang' => 1, 'sujet' => 's', 'corps' => 'c']);
        (new Inscriptions(new LecteurFicheDb))->inscrire($autre, $s, $la, $this->lundi);
    });
    expect(miFile($this))->toMatchArray(['mis_en_file' => 0, 'ferme:' . EligibiliteInformation::DEJA_DESTINATAIRE => 1])->and($fait)->toBeTrue()->and(miInscription($this, $c))->toBeNull();
});

test('commercial collecté sur un site d\'annonces : jamais compté ni mis en file, même avec un contact du même numéro ou de la même adresse', function (array $commun) {
    $c = miContact($this, 'dest@client.example.test', 60, ['phone' => '01 99 00 00 71']);
    WorkspaceContext::run($this->ws, function () use ($commun): void {
        $site = (string) Str::uuid();
        DB::table('collecte_sites')->insert(['id' => $site, 'workspace_id' => $this->ws, 'nom' => 'ZZ', 'domaine' => 'annonces.example.test']);
        DB::table('commerciaux_collectes')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $this->ws, 'site_id' => $site, 'url' => 'https://annonces.example.test/1', 'nom' => 'ZZ', 'moteur' => 'http', ...$commun]);
    });
    expect(miFile($this))->toMatchArray(['mis_en_file' => 0, 'ferme:' . EligibiliteInformation::COMMERCIAL_COLLECTE => 1])->and(miInscription($this, $c))->toBeNull();
})->with([
    'numéro' => [['telephone' => '+33199000071']],
    'adresse' => [['email_empreinte' => hash('sha256', 'dest@client.example.test')]],
]);

test('sous le rôle applicatif (cloisonnement réel) : mise en file, départ et livraison passent de bout en bout', function () {
    $c = miContact($this, 'dest@client.example.test');
    miEspace();
    BancCampagne::sous('app', function () use ($c): void {
        expect(miFile($this))->toMatchArray(['mis_en_file' => 1])->and(miCycle($this)[1])->toHaveCount(1);
        miLivre($this, $c);
    });
    expect(DB::table('contacts')->where('id', $c)->value('first_info_at'))->not->toBeNull();
});

function miApporteur(string $adresse): void
{
    $id = (string) Str::uuid();
    DB::table('reseau_apporteurs')->insert(['id' => $id, 'workspace_id' => DB::table('workspaces')->where('slug', 'reseau-apporteurs')->value('id'),
        'reference_externe' => 'mi-ref-' . substr($id, 0, 12), 'type' => 'particulier', 'statut' => 'actif', 'empreintes' => '{' . ListeSuppression::empreinte($adresse) . '}']);
}

/** @return int lectures de la garde des apporteurs faites par `$geste` */
function miLecturesApporteurs(Closure $geste): int
{
    $lectures = 0;
    $ecoute = true;
    DB::listen(function ($q) use (&$lectures, &$ecoute): void {
        $lectures += $ecoute && str_contains($q->sql, 'FROM reseau_apporteurs WHERE workspace_id') ? 1 : 0;
    });
    $geste();
    $ecoute = false;

    return $lectures;
}

test('la mise en file lit la liste des apporteurs une seule fois par lot, et écarte toujours l\'apporteur', function (bool $appliquer) {
    miContact($this, 'un@client.example.test');
    miContact($this, 'apporteur@client.example.test');
    miContact($this, 'trois@client.example.test');
    miApporteur('apporteur@client.example.test');

    $bilan = [];
    $lectures = miLecturesApporteurs(function () use (&$bilan, $appliquer): void {
        $bilan = miFile($this, appliquer: $appliquer);
    });

    expect($lectures)->toBe(1)
        ->and($bilan[$appliquer ? 'mis_en_file' : 'seraient_informes'])->toBe(2)
        ->and($bilan['ferme:' . EligibiliteAdresse::HORS_PROSPECTION])->toBe(1);
})->with(['à blanc' => false, 'pour de bon' => true]);

test('devenu apporteur après la mise en file : le contrôle au départ relit la liste, rien ne part', function () {
    miContact($this, 'dest@client.example.test');
    expect(miFile($this))->toMatchArray(['mis_en_file' => 1]);
    miApporteur('dest@client.example.test');

    expect(miCycle($this)[1])->toBe([])
        ->and(DB::table('envoi_inscriptions')->value('motif_arret'))->toBeIn(['garde:' . RefusSequenceur::ECARTEE, 'garde:' . EligibiliteAdresse::HORS_PROSPECTION]);
});

test('sans le produit Envoi, rien n\'est mis en file', function () {
    miContact($this, 'dest@client.example.test');
    DB::table('workspaces')->where('id', $this->ws)->update(['settings' => '{}']);
    expect(fn () => miFile($this))->toThrow(RuntimeException::class)->and(DB::table('envoi_inscriptions')->count())->toBe(0);
});

// ── 5. Toutes les gardes, et aucun autre chemin ─────────────────────────────

test('la porte ne lève QUE le retard d\'information : tout autre refus reste, et une prospection n\'en profite jamais', function () {
    $c = miContact($this, 'dest@client.example.test');
    expect(miPorte($this, $c, information: true))->toBeNull()->and(miPorte($this, $c))->toBe(EnvoiAutorise::ART14_DEPASSE);

    $refus = function (Closure $casser, Closure $reparer) use ($c): ?string {
        $casser();
        $r = miPorte($this, $c, information: true);
        $reparer();

        return $r;
    };
    $domaine = fn (array $v) => fn () => DB::table('envoi_domaines')->where('workspace_id', $this->ws)->update($v);
    expect($refus($domaine(['liste_noire' => true]), $domaine(['liste_noire' => false])))->toBe(EnvoiAutorise::DOMAINE_LISTE_NOIRE)
        ->and($refus($domaine(['achete_le' => '2026-11-10']), $domaine(['achete_le' => '2026-01-01'])))->toBe(EnvoiAutorise::DOMAINE_TROP_JEUNE)
        ->and($refus(fn () => FonctionsEspace::regler($this->ws, 'federations', false), fn () => FonctionsEspace::regler($this->ws, 'federations', true)))->toBe(EnvoiAutorise::SEGMENT_FERME)
        ->and($refus(fn () => DB::table('contacts')->where('id', $c)->update(['created_at' => '2027-01-01']), fn () => DB::table('contacts')->where('id', $c)->update(['created_at' => '2026-09-01'])))->toBe(EnvoiAutorise::DATE_FUTURE)
        ->and($refus(fn () => miInformer($this, $c, '2026-11-01'), fn () => DB::table('contacts')->where('id', $c)->update(['first_info_at' => null])))->toBe(EnvoiAutorise::INFORMATION_DEJA_DONNEE);
    F::opposerDomaine($this->ws, 'client.example.test');
    expect(miPorte($this, $c, information: true))->toBe(EnvoiAutorise::OPPOSITION_REGISTRE);
});

test('après le message d\'information, un message d\'une autre séquence reste refusé : le chemin ne sert qu\'à lui', function () {
    $c = miContact($this, 'dest@client.example.test');
    miFile($this);
    miCycle($this);
    $ins = miProspection($this, $c);
    [$bilan, $recus] = miCycle($this);
    expect($recus)->toBe([])->and($bilan)->toBe(['reporte' => 1])->and(DB::table('envoi_messages')->where('inscription_id', $ins)->value('refus'))->toBe(EnvoiAutorise::ART14_DEPASSE)
        ->and(DB::table('envoi_inscriptions')->where('id', $ins)->value('statut'))->toBe('active'); // elle attend, elle n'est plus arrêtée
});

test('le message d\'information ne compte pas comme un premier contact : une messagerie grand public reste refusée ensuite', function () {
    $c = miContact($this, 'dest@client.example.test');
    miFile($this);
    miCycle($this);
    $demande = new ReflectionMethod(Sequenceur::class, 'demande');
    $vu = WorkspaceContext::run($this->ws, fn () => $demande->invoke(app(SourceExpeditionDb::class)->sequenceurPour($this->ws, new FauxServeurEnvoi, new LecteurFicheDb), $this->ws, (new LecteurFicheDb)->lire($this->ws, $c), 1, ListeSuppression::empreinte('dest@client.example.test')));
    expect($vu->premierContact)->toBeTrue()->and($vu->information)->toBeFalse();
    // Sous-domaine d'une messagerie grand public : seule la règle du PREMIER contact l'arrête.
    DB::table('contacts')->where('id', $c)->update(['email' => 'jean.zztest@mail.yahoo.com']);
    DB::table('envoi_inscriptions')->update(['empreinte_adresse' => ListeSuppression::empreinte('jean.zztest@mail.yahoo.com')]);
    // « Puis-je écrire à… ? » : même lecture (un premier contact par messagerie grand public est « écarté »).
    expect(WorkspaceContext::run($this->ws, fn () => (new PuisJeEcrire)->repondre($this->ws, 'jean.zztest@mail.yahoo.com', $this->lundi)))->toBe(['peut' => false, 'motif' => 'contact_ecarte']);
});

test('ARCHITECTURE : la levée du retard n\'est demandée que par le séquenceur et la mise en file', function () {
    $fichiers = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS)) as $f) {
        if ($f->getExtension() === 'php' && preg_match('/new DemandeEnvoi\([^;]*information:/s', (string) file_get_contents($f->getPathname())) === 1) {
            $fichiers[] = str_replace(app_path() . '/', '', $f->getPathname());
        }
    }
    sort($fichiers);
    expect($fichiers)->toBe(['Envoi/Information/FileInformation.php', 'Envoi/Sequence/Sequenceur.php'])
        ->and((string) file_get_contents(base_path('routes/console.php')))->not->toContain('envoi:information');
});

test('mode témoins, arrêt général, plafond : le message attend, rien ne part', function (Closure $fermer) {
    $c = miContact($this, 'dest@client.example.test');
    miFile($this);
    $fermer($this);
    [$bilan, $recus] = miCycle($this);
    expect($recus)->toBe([])->and($bilan)->toBe(['reporte' => 1])->and(miInscription($this, $c)->statut)->toBe('active');
})->with([
    'témoins' => fn (object $t) => DB::table('envoi_drapeaux')->where('workspace_id', $t->ws)->update(['mode_temoins' => true]),
    'arrêt général' => fn (object $t) => (new DepotSocleDb)->armerToutArreter($t->ws, 'test'),
]);

test('un message parti vers un témoin n\'informe personne', function () {
    $c = miContact($this, 'dest@client.example.test');
    DB::table('envoi_temoins')->insert(['workspace_id' => $this->ws, 'empreinte' => EmpreinteTemoin::pourDecision('dest@client.example.test'), 'libelle' => 't', 'fournisseur' => 'gmail']);
    miFile($this);
    miCycle($this);
    miLivre($this, $c);
    expect(DB::table('contacts')->where('id', $c)->value('first_info_at'))->toBeNull();
});

test('mise en file : jamais plus d\'une journée de plafond en attente, et pas sans verdict d\'adresse', function () {
    config(['envoi.plafond_jour' => 2]);
    foreach (['a@un', 'b@deux', 'c@trois'] as $a) {
        miContact($this, $a . '.example.test');
    }
    expect(miFile($this))->toMatchArray(['mis_en_file' => 2, 'au_prochain_passage' => 1])->and(miFile($this))->toMatchArray(['mis_en_file' => 0, 'au_prochain_passage' => 1]);
});

// ── 6. Contacts transmis par un tiers ───────────────────────────────────────

test('contact transmis et validé par un humain : même message, sans attendre 30 jours ; la source est dite', function () {
    $c = miContact($this, 'dest@client.example.test', 3);
    miTransmis($this, $c);
    expect(miPorte($this, $c))->toBe(EnvoiAutorise::ART14_TIERS_NON_INFORME)->and(miFile($this))->toMatchArray(['mis_en_file' => 1]);
    [, $recus] = miCycle($this);
    expect(miLire($recus[0]->corps)[0])->toContain('une personne qui nous a communiqué votre contact professionnel');
    expect(miPorte($this, $c))->toBe(EnvoiAutorise::ART14_TIERS_NON_INFORME); // envoi sans livraison : hors campagnes
    miLivre($this, $c);
    expect(miPorte($this, $c))->toBeNull(); // informé à temps
    miLivre($this, $c, 'rebond');
    expect(miPorte($this, $c))->not->toBeNull();
});

test('contact transmis : pas encore validé, ou version du texte inférieure à 5 : ni message ni campagne', function (string $statut, ?string $version, string $motif) {
    $c = miContact($this, 'dest@client.example.test', 40);
    miTransmis($this, $c, $statut, $version);
    expect(miFile($this))->toMatchArray(['mis_en_file' => 0, 'ferme:' . $motif => 1])->and(miPorte($this, $c))->not->toBeNull();
})->with([
    'à valider' => ['a_valider', 'information-article-14/v5', EligibiliteInformation::TRANSMISSION_NON_VALIDEE],
    'annulée' => ['annulee', 'information-article-14/v5', EligibiliteInformation::TRANSMISSION_NON_VALIDEE],
    'version 4' => ['validee', 'information-article-14/v4', EligibiliteAdresse::INFORMATION_TIERS_INSUFFISANTE],
    'sans version' => ['validee', null, EligibiliteAdresse::INFORMATION_TIERS_INSUFFISANTE],
]);

test('contact transmis sans e-mail : exclu, et une alerte sans nom à partir de J+25', function () {
    $frais = miContact($this, 'x@un.example.test', 24, ['email' => null]);
    miTransmis($this, $frais, recuIlYa: 24);
    $vieux = miContact($this, 'y@deux.example.test', 25, ['email' => null, 'last_name' => 'Secret-Test']);
    miTransmis($this, $vieux, recuIlYa: 25);
    Log::spy();
    miFile($this, appliquer: false);
    Log::shouldNotHaveReceived('critical');
    expect(miFile($this))->toMatchArray(['mis_en_file' => 0, 'sans_email' => 2, 'transmis_sans_email_j25' => 1]);
    Log::shouldHaveReceived('critical')->once()->withArgs(fn (string $m, array $c): bool => str_contains($m, 'sans e-mail') && ! str_contains(json_encode([$m, $c]), 'Secret-Test'));
});

// ── 7. Interrupteur et commande ─────────────────────────────────────────────

test('éteint par défaut : la configuration livrée est fausse, et éteint rien ne part ni ne s\'inscrit', function () {
    expect((require config_path('envoi.php'))['information_active'])->toBeFalse()->and((string) file_get_contents(base_path('../.env.example')))->toContain('ENVOI_INFORMATION_ACTIVE=false');
    $c = miContact($this, 'dest@client.example.test');
    miFile($this);
    config(['envoi.information_active' => false]);
    [$bilan, $recus] = miCycle($this);
    expect($recus)->toBe([])->and($bilan)->toBe(['reporte' => 1])->and((int) miInscription($this, $c)->reports)->toBe(0);
    expect(Artisan::call('envoi:information', ['workspace' => $this->ws, '--appliquer' => true]))->toBe(1)->and(DB::table('envoi_inscriptions')->count())->toBe(1);
});

test('la commande compte à blanc par défaut, éteinte comprise, sans nom ni adresse, et n\'écrit rien', function () {
    config(['envoi.information_active' => false, 'notice.valide' => false]);
    miContact($this, 'dest@client.example.test', 60, ['last_name' => 'Secret-Test']);
    miContact($this, 'contact@client2.example.test');
    miDns($this->ws, $this->lundi);
    $avant = array_map(fn (string $t): int => DB::table($t)->count(), $tables = ['envoi_sequences', 'envoi_inscriptions', 'envoi_messages', 'envoi_journal_commandes', 'envoi_verdicts_adresse', 'envoi_liens_desinscription']);
    expect(Artisan::call('envoi:information'))->toBe(0);
    $sortie = Artisan::output();
    expect($sortie)->toContain('seraient_informes')->toContain(EligibiliteInformation::ADRESSE_GENERIQUE)->toContain('À BLANC')
        ->not->toContain('Secret-Test')->not->toContain('@')->not->toContain('client.example')
        ->and(array_map(fn (string $t): int => DB::table($t)->count(), $tables))->toBe($avant);
});

test('message d\'information : rien ne part vers l\'adresse d\'un client, la voisine le reçoit', function () {
    $c = miContact($this, 'jean.zzclient@prospect.example.test');
    $temoin = miContact($this, 'jean.zztemoin@prospect.example.test');
    miFile($this);
    expect(miInscription($this, $c)?->statut)->toBe('active')->and(miInscription($this, $temoin)?->statut)->toBe('active');
    WorkspaceContext::run($this->ws, fn () => F::contact($this->ws, F::fiche($this->ws, 'ZZ Cliente', ['lifecycle_stage' => 'client']), 'Jean', 'ZZCLIENT', ['email' => 'jean.zzclient@prospect.example.test']));

    $quand = (new DateTimeImmutable((string) miInscription($this, $temoin)->prochaine_echeance))->modify('+1 minute');
    expect(array_map(fn ($m) => $m->destinataire, miCycle($this, $quand)[1]))->toBe(['jean.zztemoin@prospect.example.test'])
        ->and(miInscription($this, $c)->motif_arret)->toBe('client');
});

/** Une personne mise en file, puis retenue sur un doute d'identité levé depuis. */
function miRetenue(object $t): int
{
    $c = miContact($t, 'dest@client.example.test');
    expect(miFile($t))->toMatchArray(['mis_en_file' => 1]);
    $ins = (string) miInscription($t, $c)->id;
    DB::table('envoi_inscriptions')->where('id', $ins)->update(['statut' => 'arretee', 'motif_arret' => 'garde:ressemble_a_un_refus', 'arretee_le' => now()]);
    WorkspaceContext::run($t->ws, fn () => DB::table('envoi_messages')->insert(['workspace_id' => $t->ws, 'inscription_id' => $ins, 'etape' => 1, 'statut' => 'refuse', 'refus' => 'ressemble_a_un_refus', 'message_id' => '<zz@zz.example.test>']));

    return $c;
}

test('retenue sur un doute, puis adresse changée : jamais comptée « mise en file »', function () {
    $c = miRetenue($this);
    DB::table('contacts')->where('id', $c)->update(['email' => 'nouvelle@client.example.test']);
    DB::table('envoi_verdicts_adresse')->insert(['workspace_id' => $this->ws, 'empreinte_adresse' => ListeSuppression::empreinte('nouvelle@client.example.test'), 'verdict' => 'valide', 'verifie_le' => $this->lundi->modify('-2 days')->format('c'), 'source' => 'test']);

    expect(miFile($this))->toMatchArray(['mis_en_file' => 0, 'ferme:' . EligibiliteInformation::DEJA_DESTINATAIRE => 1])
        ->and(miInscription($this, $c)->statut)->toBe('arretee');
});

test('retenue sur un doute, adresse active dans une autre séquence : en attente, sans prendre de place du plafond', function () {
    $c = miRetenue($this);
    WorkspaceContext::run($this->ws, function () use ($c): void {
        $s = (string) Str::uuid();
        DB::table('envoi_sequences')->insert(['id' => $s, 'workspace_id' => $this->ws, 'nom' => 'Séquence ZZ']);
        DB::table('envoi_sequence_etapes')->insert(['workspace_id' => $this->ws, 'sequence_id' => $s, 'rang' => 1, 'sujet' => 'Sujet', 'corps' => 'Corps']);
        (new Inscriptions(new LecteurFicheDb))->inscrire($this->ws, $s, $c, $this->lundi);
    });
    miContact($this, 'autre@client.example.test');
    config(['envoi.plafond_jour' => 1]);

    expect(miFile($this))->toMatchArray(['mis_en_file' => 1, 'en_attente:autre_sequence_active' => 1]);
});
