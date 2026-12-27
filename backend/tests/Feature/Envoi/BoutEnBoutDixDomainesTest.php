<?php

/**
 * Lot V1 — bout en bout à 10 domaines : 10 campagnes sur 10 domaines partent sans se mélanger. Vraies classes (préparation, séquenceur
 * de service, passerelle, garde de chauffe), sous le rôle applicatif (RLS) ; seul le serveur d'envoi est le faux. Horloge simulée,
 * données fictives (`.example`), adresses d'IP de documentation, `envoi.reel_actif` n'est jamais modifiée.
 *
 * Domaines : 10 de prospection × 4 boîtes, 1 du réseau, 1 réservé aux clients, sur 3 IP (4 domaines par IP). Les deux domaines
 * interdits sont créés EN PREMIER : un choix « premier domaine venu » les prendrait. Sept campagnes cochent 1 ou 2 boîtes (la butée
 * par boîte joue avant celle du domaine), trois en cochent 4 ; une 11e campagne d'UNE fiche n'en coche aucune. Volumes réduits.
 */

use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Campagnes\MaterialisationCampagne;
use App\Envoi\Campagnes\MaterialisationRefusee;
use App\Envoi\Chauffe\BudgetChauffe;
use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Chauffe\DepotIps;
use App\Envoi\Chauffe\GardeChauffe;
use App\Envoi\Chauffe\ResolveurEnMemoire;
use App\Envoi\Chauffe\ResolveurFournisseur;
use App\Envoi\Contrat\MessageAEnvoyer;
use App\Envoi\Creation\ServiceMessagesTypes;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\Orchestration\PorteEnvoiReelle;
use App\Envoi\PasserelleLocale;
use App\Envoi\Reglages\DepotReglages;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Envoi\Sequence\Sequenceur;
use App\Envoi\Sequence\SourceExpeditionDb;
use App\Envoi\Simulateur\FauxServeurEnvoi;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccordFeuVert;
use Tests\Support\AuteurRegistre;
use Tests\Support\EntreprisesOrdinaires;
use Tests\Support\ResolveurDnsSimule;
use Tests\Support\ServeurEspion;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->group('envoi');

const DIX_RESERVE = 'clients.envoi.example';
const DIX_RESEAU = 'reseau.envoi.example';
/** Boîtes cochées par campagne (sur 4) : la boîte (10) bute sur d03 à d08 et d10, le domaine (30) sur d01, d02 et d09. */
const DIX_COCHEES = [1 => 4, 2 => 4, 3 => 1, 4 => 1, 5 => 1, 6 => 1, 7 => 1, 8 => 1, 9 => 4, 10 => 2];
const DIX_IPS = ['192.0.2.1', '192.0.2.2', '192.0.2.3'];
/** Volumes réduits (au lieu de 200 par campagne) pour tenir en moins d'une minute : juste au-dessus des quotas de chaque jour. */
const DIX_ENTREPRISES = [1 => 50, 2 => 50, 3 => 30, 4 => 30, 5 => 30, 6 => 30, 7 => 30, 8 => 30, 9 => 150, 10 => 50];

beforeEach(function () {
    config([
        'envoi.cle_desinscription' => str_repeat('k', 40), 'envoi.cle_empreinte' => str_repeat('e', 40),
        'envoi.desinscription_hote' => 'app', 'envoi.desinscription_hotes' => ['app' => 'https://app.envoi.example', 'api' => 'https://api.envoi.example'],
        'envoi.desinscription_par_domaine' => true, 'envoi.desinscription_prefixe' => 'lien',
        'envoi.liens.domaines_clients' => [DIX_RESERVE],
        // Plafonds de l'espace et global hauts : ce sont les quotas boîte, domaine et IP qui doivent jouer.
        'envoi.plafond_jour' => 5000, 'envoi.plafond_global_jour' => 5000, 'envoi.plafond_global_borne' => 5000,
        'envoi.chauffe_palier_max' => 3,
    ]);
    app()->instance(ResolveurFournisseur::class, new ResolveurEnMemoire(['prospect.example' => 'gmail']));
});

afterEach(function () {
    if ($this->valide ?? false) {
        // En premier : une transaction restée ouverte ferait échouer la suite, et la base passerait pour propre.
        RefreshDatabaseState::$migrated = false;
        DB::rollBack(0);
    }
    Carbon::setTestNow();
    WorkspaceContext::clear();
    MaterialisationCampagne::$niveauTolere = 0;
    if ($this->valide ?? false) {
        DB::statement('RESET ROLE');
        Artisan::call('migrate:fresh');
        RefreshDatabaseState::$migrated = false;
    }
});

function dixDomaine(int $rang): string
{
    return sprintf('d%02d.envoi.example', $rang);
}

/** Jour simulé n° 0 = lundi 16/11/2026. */
function dixLe(int $jour, string $heure = '11:00'): DateTimeImmutable
{
    return (new DateTimeImmutable("2026-11-16 {$heure}", new DateTimeZone('Europe/Paris')))->modify(($jour < 0 ? '' : '+') . $jour . ' days');
}

function dixApp(Closure $f): mixed
{
    WorkspaceContext::set(test()->ws);
    DB::statement('SET ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
    try {
        return $f();
    } finally {
        DB::statement('RESET ROLE');
    }
}

/** Espace, 12 domaines (les deux interdits en premier), leurs boîtes et leurs IP. */
function dixEspace(): void
{
    $t = test();
    $t->ws = $ws = AuteurRegistre::espace('zz-dix');
    DB::table('workspaces')->where('id', $ws)->update(['settings' => json_encode(['produits' => ['envoi' => 'actif']])]);
    config(['crm.ingest.business_workspace' => (string) DB::table('workspaces')->where('id', $ws)->value('slug')]);
    (new DepotSocleDb)->eteindreTemoins($ws, 'test-dix');
    WorkspaceContext::set($ws);
    app(DepotReglages::class)->enregistrerIdentite($ws, ['raison_sociale' => 'ZZ Expediteur', 'forme' => 'SAS', 'adresse_postale' => '1 rue de l\'Exemple, 00000 Ville-Test',
        'signature' => 'Equipe ZZ', 'lien_rendez_vous' => null, 'bloc_information' => 'Source publique (article 14 du RGPD).'], 'test');
    DB::table('envoi_reglages')->insert(['workspace_id' => $ws, 'cle' => 'plafond.dur_max', 'valeur' => '5000', 'auteur' => 'test']);
    DB::table('envoi_feu_vert_decisions')->insert(['workspace_id' => $ws, 'decision' => 'accorde', 'auteur' => 'test', 'motif' => 'test', 'empreinte_liste' => 'test', 'points' => '{}']);

    $ips = app(DepotIps::class);
    foreach (DIX_IPS as $i => $ip) {
        $ips->ajouter($ws, $ip, 'prospection', 'test');
    }
    $domaines = [DIX_RESERVE => ['prospection', 2], DIX_RESEAU => ['reseau', 2]];
    for ($d = 1; $d <= 10; $d++) {
        $domaines[dixDomaine($d)] = ['prospection', intdiv($d - 1, 4)];
    }
    $boites = [];
    foreach ($domaines as $nom => [$flux, $ip]) {
        DB::table('envoi_domaines')->insert(['workspace_id' => $ws, 'nom' => $nom, 'achete_le' => '2026-01-01', 'flux' => $flux]);
        if ($flux === 'prospection') { // une IP ne sert qu'un flux : le domaine du réseau n'en a pas ici
            $ips->lier($ws, $nom, DIX_IPS[$ip], 'test');
        }
        for ($b = 1; $b <= 4; $b++) {
            $boites[$nom][] = $id = (string) Str::uuid();
            DB::table('envoi_boites')->insert(['id' => $id, 'workspace_id' => $ws, 'adresse' => "boite{$b}@{$nom}", 'hote' => 'imap.envoi.example', 'port' => 587, 'identifiants_chiffres' => 'x']);
        }
    }
    $t->boites = $boites;
}

/**
 * Une campagne « programmee » sur une liste de $n entreprises fictives (un contact chacune), deux messages à un jour d'écart.
 * Les fiches de rang 0 et 1 sont opposée et cliente AVANT la préparation.
 *
 * @return array{id: string, fiches: list<array{entreprise: int, email: string}>}
 */
function dixCampagne(int $numero, int $n, array $boites): array
{
    $ws = test()->ws;
    $avant = dixLe(-3)->format('c');
    $liste = (int) DB::table('listes_manuelles')->insertGetId(['workspace_id' => $ws, 'nom' => 'Liste ' . $numero]);
    $fiche = EntreprisesOrdinaires::fiche($ws, ['workspace_id' => $ws, 'denomination' => 'Societe fictive', 'discovery_source' => 'insee', 'first_info_at' => $avant, 'created_at' => $avant, 'updated_at' => $avant]);
    $fiches = [];
    for ($i = 0; $i < $n; $i++) {
        $email = "p{$i}.c{$numero}@prospect.example";
        $e = (int) DB::table('companies')->insertGetId(['siren' => EntreprisesOrdinaires::siren()] + $fiche);
        DB::table('contacts')->insert(['workspace_id' => $ws, 'company_id' => $e, 'first_name' => 'Prenom', 'last_name' => "Fictif{$numero}-{$i}", 'email' => $email, 'first_info_at' => $avant, 'created_at' => $avant, 'updated_at' => $avant]);
        DB::table('listes_manuelles_membres')->insert(['workspace_id' => $ws, 'liste_id' => $liste, 'company_id' => $e, 'origine' => 'coche']);
        $fiches[] = ['entreprise' => $e, 'email' => $email];
    }
    if ($n > 1) {
        dixOpposer($fiches[0]['email']);
        dixClient($fiches[1]['entreprise']);
    }
    $messages = app(ServiceMessagesTypes::class);
    $sequence = [];
    foreach ([1, 2] as $rang) {
        $m = $messages->creer($ws, "Message {$numero}-{$rang} " . Str::random(6), "Objet {$numero}-{$rang} " . Str::random(8), "Texte {$numero}-{$rang} " . Str::random(30), 'test');
        $messages->valider($ws, $m['id'], 1);
        $sequence[] = ['etape' => $rang, 'message_id' => $m['id'], 'delai_jours' => $rang - 1];
    }
    $depot = app(DepotCampagnes::class);
    $id = $depot->creer($ws, "Campagne {$numero}", ['type' => 'liste', 'reference' => (string) $liste, 'libelle' => 'Liste'], $boites, 2, ['contenu' => ['sequence' => $sequence], 'etapes_faites' => []], 'test');
    $depot->transitionner($ws, $id, 'a_valider', 1, 'test', 'test', 'cle-dix-' . Str::random(12));
    DB::table('envoi_campagnes')->where('id', $id)->update(['statut' => 'programmee', 'version' => 3]);
    DB::table('envoi_campagnes_journal')->insert(['workspace_id' => $ws, 'campagne_id' => $id, 'transition' => 'a_valider>programmee', 'auteur' => 'test', 'motif' => 'test',
        'cle_idempotence' => 'cle-j-' . Str::random(12), 'cree_le' => DB::raw("now() - interval '10 minutes'")]);

    return ['id' => $id, 'fiches' => $fiches];
}

function dixOpposer(string $email): void
{
    DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte($email), 'source' => 'test', 'created_at' => now()]);
}

function dixClient(int $entreprise): void
{
    DB::table('companies')->where('id', $entreprise)->update(['lifecycle_stage' => 'client']);
}

function dixPreparer(string $campagne): void
{
    MaterialisationCampagne::$niveauTolere = DB::transactionLevel();
    dixApp(fn () => app(MaterialisationCampagne::class)->materialiser(test()->ws, $campagne, dixLe(0, '07:00')));
    MaterialisationCampagne::$niveauTolere = 0;
    DB::table('envoi_campagnes')->where('id', $campagne)->where('statut', 'programmee')->update(['statut' => 'en_cours', 'version' => DB::raw('version + 1')]);
    DB::table('envoi_sequences_gestes')->insert(['workspace_id' => test()->ws, 'sequence_id' => dixSequence($campagne), 'geste' => 'reprise', 'auteur' => 'test', 'cree_le' => now()->addSecond()]);
}

function dixSequence(string $campagne): string
{
    return (string) DB::table('envoi_campagnes')->where('id', $campagne)->value('sequence_id');
}

/** Dans chaque campagne, exactement $n premiers messages sont dus à $quand (les autres sont renvoyés loin) ; les relances gardent leur date. */
function dixRendreDues(array $parCampagne, DateTimeImmutable $quand): void
{
    foreach ($parCampagne as $campagne => $n) {
        $premiers = fn () => DB::table('envoi_inscriptions')->where('sequence_id', dixSequence($campagne))->where('statut', 'active')->where('etape_courante', 1);
        $premiers()->update(['prochaine_echeance' => '2027-06-01 10:00:00+02']);
        // Les jamais tentées d'abord : une inscription reportée garde la boîte choisie au premier essai.
        DB::table('envoi_inscriptions')->whereIn('id', $premiers()->orderByRaw('(boite_id IS NOT NULL), contact_id')->limit($n)->pluck('id'))->update(['prochaine_echeance' => $quand->format('c')]);
    }
}

/** Le séquenceur de service, avec la garde de chauffe réelle. `$porte` : null = envoi simulé permis ; sinon le prédicat de la porte. */
function dixSequenceur(DateTimeImmutable $t, ?Closure $porte = null): Sequenceur
{
    $ws = test()->ws;
    $j = $t->format('c');
    DB::table('envoi_domaines')->where('workspace_id', $ws)->update(['dmarc_verifie_le' => $j, 'spf_verifie_le' => $j, 'dkim_verifie_le' => $j]);
    app()->forgetInstance(GardeChauffe::class);
    $garde = app(GardeChauffe::class);
    $garde->battre($t);
    $passerelle = new PasserelleLocale(
        test()->serveur,
        new DepotSocleDb,
        $porte ?? fn (): bool => true,
        fn (): int => (int) config('envoi.plafond_jour'),
        fn () => $t,
        $ws,
        5000,
        fn () => WorkspaceContext::current(),
        $garde,
        borneGlobale: 5000,
    );

    return app(SourceExpeditionDb::class)->sequenceurPour($ws, $passerelle, new LecteurFicheDb, 'prospection');
}

/** Sans statistiques, les tables tout juste remplies sont lues en boucles : la préparation dépasse son délai. */
function dixAnalyser(): void
{
    DB::statement('ANALYZE companies, contacts, envoi_inscriptions, envoi_messages, envoi_departs, envoi_registre_envois, envoi_journal_commandes');
}

/** Cycles d'une minute jusqu'à ce que plus rien ne parte ni ne reste à traiter. Rend les messages partis. @return list<MessageAEnvoyer> */
function dixJournee(int $jour, string $heure = '11:00'): array
{
    $avant = count(test()->serveur->recus);
    Carbon::setTestNow(dixLe($jour, $heure));
    AccordFeuVert::famillesMesurees(test()->ws, dixLe($jour, $heure)); // ce parcours porte sur les campagnes, pas sur la mesure des témoins
    for ($tour = 0; $tour < 30; $tour++) {
        $t = dixLe($jour, $heure)->modify("+{$tour} minutes");
        Carbon::setTestNow($t);
        dixAnalyser();
        $bilan = dixApp(fn () => dixSequenceur($t)->executer(test()->ws, $t));
        expect($bilan[Sequenceur::ERREUR] ?? 0)->toBe(0);
        if ($bilan === []) {
            break;
        }
    }
    expect($bilan)->toBe([]); // la file du jour est épuisée : ce qui n'est pas parti a été reporté

    return array_slice(test()->serveur->recus, $avant);
}

/** @return array<string, int> valeur => nombre de messages */
function dixCompter(array $messages, Closure $cle): array
{
    $par = array_count_values(array_map($cle, $messages));
    ksort($par);

    return $par;
}

function dixDomaineDe(MessageAEnvoyer $m): string
{
    return substr((string) strrchr($m->expediteur, '@'), 1);
}

/** Tout ce que porte le message nomme le domaine de SA campagne, et lui seul ; jamais un domaine interdit. */
function dixToutSurSonDomaine(array $messages): void
{
    $faux = [];
    foreach ($messages as $m) {
        $d = test()->attendu[$m->destinataire];
        $texte = quoted_printable_decode($m->corps);
        preg_match_all('/\b(?:d\d\d|clients|reseau)\.envoi\.example\b/', $m->expediteur . ' ' . $m->cheminRetour . ' ' . $texte, $cites);
        if (dixDomaineDe($m) !== $d || ! str_ends_with((string) $m->cheminRetour, '@bounce.' . $d) || ! str_contains($texte, "https://lien.{$d}/desinscription/")
            || preg_match('/^Message-ID: <[^@>]+@' . preg_quote($d, '/') . '>/mi', $m->corps) !== 1 || array_values(array_unique($cites[0])) !== [$d]) {
            $faux[] = $d . ' <= ' . $m->expediteur;
        }
    }
    expect($faux)->toBe([]);
}

/** Histoire de chauffe fictive : $jours veilles pleines avant le jour simulé n° $jour. */
function dixHistoire(string $ressource, int $jours, int $jour, int $n, ?string $type = null): void
{
    $ws = test()->ws;
    WorkspaceContext::set($ws);
    for ($i = 1; $i <= $jours; $i++) {
        $type === null
            ? app(DepotChauffe::class)->incrementer($ws, $ressource, dixLe($jour - $i, '00:00'), 'autre', 'envoyes', $n)
            : app(DepotChauffe::class)->incrementer($ws, $ressource, dixLe($jour - $i, '00:00'), 'autre', 'envoyes', $n, $type);
    }
}

test('dix_campagnes_dix_domaines_sans_se_melanger', function () {
    // La suite est VALIDÉE, comme en service : tout tenir dans la transaction du test (des dizaines de milliers de points de reprise)
    // rendait chaque envoi quatre fois plus lent. `afterEach` remet la base à neuf.
    DB::commit();
    $this->valide = true;
    Carbon::setTestNow(dixLe(0, '06:00'));
    dixEspace();
    $this->serveur = new ServeurEspion((new FauxServeurEnvoi)->injecter(...));

    $campagnes = [];
    $this->attendu = []; // adresse => domaine de sa campagne
    for ($d = 1; $d <= 10; $d++) {
        $boites = $this->boites[dixDomaine($d)];
        $campagnes[$d] = dixCampagne($d, DIX_ENTREPRISES[$d], array_slice($boites, 0, DIX_COCHEES[$d]));
        foreach ($campagnes[$d]['fiches'] as $f) {
            $this->attendu[$f['email']] = dixDomaine($d);
        }
    }
    $libre = dixCampagne(11, 1, []); // sans boîte : part du premier domaine de prospection permis, d01
    $this->attendu[$libre['fiches'][0]['email']] = dixDomaine(1);

    // Des boîtes d'un domaine réservé ou du réseau : la préparation refuse, personne n'est inscrit.
    foreach ([DIX_RESERVE => 'boites_domaine_reserve', DIX_RESEAU => 'boites_domaine_non_prospection'] as $domaine => $motif) {
        $interdite = dixCampagne(crc32($domaine) % 1000 + 100, 1, $this->boites[$domaine]);
        $refus = null;
        try {
            dixPreparer($interdite['id']);
        } catch (MaterialisationRefusee $e) {
            $refus = $e->motif;
        }
        expect($refus)->toBe($motif);
    }

    // Sans statistiques, des tables tout juste remplies sont lues en boucles : la sélection dépasse son délai.
    DB::statement('ANALYZE companies, contacts, listes_manuelles_membres, company_tag, opt_out');
    ResolveurDnsSimule::toutVerifier();
    DB::statement('ANALYZE contacts, envoi_verdicts_adresse');
    foreach ([...$campagnes, $libre] as $c) {
        dixPreparer($c['id']);
    }
    // Préparation : opposé et client écartés, et au plus le quota du domaine (30) par jour.
    foreach ($campagnes as $d => $c) {
        $compteurs = json_decode((string) DB::table('envoi_campagnes_materialisations')->where('campagne_id', $c['id'])->value('compteurs'), true);
        $premierJour = DB::table('envoi_inscriptions')->where('sequence_id', dixSequence($c['id']))->whereRaw("(prochaine_echeance AT TIME ZONE 'Europe/Paris')::date = '2026-11-16'")->count();
        expect($compteurs['inscrits'])->toBe(DIX_ENTREPRISES[$d] - 2)->and($compteurs['opposition'])->toBe(1)->and($compteurs['client'])->toBe(1)
            ->and($premierJour)->toBeGreaterThan(0)->toBeLessThanOrEqual(30);
    }
    dixAnalyser();
    // APRÈS la préparation : un autre s'oppose, un autre devient client. Ils passeront en tête le premier jour.
    $tardifs = [];
    foreach ($campagnes as $c) {
        dixOpposer($c['fiches'][2]['email']);
        dixClient($c['fiches'][3]['entreprise']);
        array_push($tardifs, $c['fiches'][2]['entreprise'], $c['fiches'][3]['entreprise']);
    }
    $interdits = array_merge(...array_values(array_map(fn (array $c): array => array_column(array_slice($c['fiches'], 0, 4), 'email'), $campagnes)));
    $due = [...array_column($campagnes, 'id'), $libre['id']];
    // Jour 0 : deux de plus que le quota de chaque campagne.
    $quota0 = array_map(fn (int $b): int => min(30, 10 * $b), DIX_COCHEES);
    $due = array_combine($due, [...array_map(fn (int $q): int => $q + 2, array_values($quota0)), 1]);

    // ── Porte fermée : le cycle de service et le séquenceur, aucun départ ─────────────────────────────────────────────
    dixRendreDues(array_fill_keys(array_keys($due), 1), dixLe(0, '09:00'));
    Carbon::setTestNow(dixLe(0));
    Artisan::call('envoi:cycle');
    expect(config('envoi.reel_actif'))->toBeFalse()->and(Artisan::output())->toContain('porte fermée');
    dixApp(fn () => dixSequenceur(dixLe(0), fn (): bool => app(PorteEnvoiReelle::class)->ouverte())->executer($this->ws, dixLe(0)));
    expect($this->serveur->appels)->toBe(0)->and(DB::table('envoi_messages')->where('statut', 'envoye')->count())->toBe(0);

    // ── Jour 0, palier 3, domaines neufs : boîte 10, domaine 30 ───────────────────────────────────────────────────────
    dixRendreDues($due, dixLe(0, '10:00'));
    DB::table('envoi_inscriptions')->whereIn('entreprise_id', $tardifs)->update(['prochaine_echeance' => dixLe(0, '09:59')->format('c')]);
    $jour0 = dixJournee(0);
    $parDomaine = [];
    for ($d = 1; $d <= 10; $d++) {
        $parDomaine[dixDomaine($d)] = $quota0[$d];
    }
    expect(dixCompter($jour0, dixDomaineDe(...)))->toBe($parDomaine)->and($jour0)->toHaveCount(170);
    $parBoite = dixCompter($jour0, fn (MessageAEnvoyer $m): string => $m->expediteur);
    expect(max($parBoite))->toBe(10)->and($parBoite['boite1@' . dixDomaine(10)])->toBe(10)->and($parBoite['boite2@' . dixDomaine(10)])->toBe(10);
    dixToutSurSonDomaine($jour0);
    expect(array_intersect(array_column($jour0, 'destinataire'), $interdits))->toBe([])
        ->and(DB::table('envoi_inscriptions')->whereIn('entreprise_id', $tardifs)->where('statut', 'arretee')->count())->toBe(20);

    // Quota plein : on insiste bien au-delà des 10 reports tolérés, sans jamais arrêter ni compter.
    $enAttente = [];
    foreach ([$campagnes[1], $campagnes[10]] as $c) {
        array_push($enAttente, ...DB::table('envoi_inscriptions')->where('sequence_id', dixSequence($c['id']))->where('statut', 'active')->where('etape_courante', 1)
            ->where('prochaine_echeance', '<', dixLe(2)->format('c'))->orderBy('contact_id')->limit(1)->pluck('id')->all());
    }
    expect($enAttente)->toHaveCount(2);
    for ($i = 0; $i <= Sequenceur::REPORTS_MAX; $i++) {
        $t = dixLe(0, '14:00')->modify("+{$i} minutes");
        Carbon::setTestNow($t);
        DB::table('envoi_inscriptions')->whereIn('id', $enAttente)->update(['prochaine_echeance' => $t->format('c')]);
        expect(dixApp(fn () => dixSequenceur($t)->executer($this->ws, $t)))->toBe([Sequenceur::REPORTE => 2]);
    }
    expect((int) DB::table('envoi_inscriptions')->whereIn('id', $enAttente)->where('statut', 'active')->sum('reports'))->toBe(0)
        ->and(DB::table('envoi_inscriptions')->whereIn('id', $enAttente)->where('statut', 'active')->count())->toBe(2);

    // ── Jour 1 : des relances, du même domaine et de la même boîte que le premier message (trois par campagne suffisent) ─
    $boites0 = [];
    foreach ($jour0 as $m) {
        $boites0[$m->destinataire] = $m->expediteur;
    }
    foreach ($campagnes as $c) {
        $relancables = DB::table('envoi_inscriptions')->where('sequence_id', dixSequence($c['id']))->where('statut', 'active')->where('etape_courante', 2);
        DB::table('envoi_inscriptions')->whereIn('id', $relancables->orderBy('contact_id')->pluck('id')->slice(3)->values())->update(['prochaine_echeance' => '2027-06-01 10:00:00+02']);
    }
    dixRendreDues(array_fill_keys(array_column($campagnes, 'id'), 0), dixLe(1));
    $jour1 = dixJournee(1, '12:00');
    $relances = array_filter($jour1, fn (MessageAEnvoyer $m): bool => isset($boites0[$m->destinataire]));
    expect(count($relances))->toBeGreaterThanOrEqual(30)
        ->and(array_filter($relances, fn (MessageAEnvoyer $m): bool => $boites0[$m->destinataire] !== $m->expediteur))->toBe([])
        ->and(array_intersect(array_column($jour1, 'destinataire'), $interdits))->toBe([]);
    dixToutSurSonDomaine($jour1);

    // ── Jour 2, palier 12 journalisé, histoire de chauffe posée : IP, domaine et boîte butent chacun quelque part ────
    config(['envoi.chauffe_palier_max' => 12]);
    DB::table('envoi_journal_commandes')->insert(['workspace_id' => $this->ws, 'commande' => 'chauffe_palier_max', 'auteur' => 'test', 'jour' => '2026-01-01', 'details' => json_encode(['avant' => 3, 'apres' => 12])]);
    foreach ($this->boites[dixDomaine(9)] as $boite) {
        dixHistoire($boite, 15, 2, 150); // d09, jour 16 : domaine 100, part d'une boîte 25 ; les autres domaines restent à P1 (30)
    }
    dixHistoire(DIX_IPS[2], 25, 2, 500, BudgetChauffe::RESSOURCE_IP); // IP 3 : 200 ; IP 1 et 2, neuves : 20 (quatre domaines chacune)
    $due2 = array_map(fn (int $n): int => $n === 1 ? 0 : 7, $due);
    $due2[$campagnes[9]['id']] = 103;
    $due2[$campagnes[10]['id']] = 23;
    dixRendreDues($due2, dixLe(2, '10:00'));
    $jour2 = dixJournee(2);
    $ipDe = fn (MessageAEnvoyer $m): string => DIX_IPS[intdiv((int) substr(dixDomaineDe($m), 1, 2) - 1, 4)];
    $parDomaine2 = dixCompter($jour2, dixDomaineDe(...));
    $parBoite2 = dixCompter($jour2, fn (MessageAEnvoyer $m): string => $m->expediteur);
    expect(dixCompter($jour2, $ipDe))->toBe([DIX_IPS[0] => 20, DIX_IPS[1] => 20, DIX_IPS[2] => 120])
        ->and($parDomaine2[dixDomaine(9)])->toBe(100)->and($parDomaine2[dixDomaine(10)])->toBe(20)->and($jour2)->toHaveCount(160)
        ->and(max($parBoite2))->toBe(25)->and($parBoite2['boite1@' . dixDomaine(10)])->toBe(10)
        ->and(array_intersect(array_column($jour2, 'destinataire'), $interdits))->toBe([]);
    dixToutSurSonDomaine($jour2);

    // ── Jour 3 : le plafond de l'espace, plus bas que tous les quotas, gagne ──────────────────────────────────────────
    config(['envoi.plafond_jour' => 30]);
    // Les relances des jours précédents attendent : seuls des premiers messages sont dus.
    DB::table('envoi_inscriptions')->where('statut', 'active')->where('etape_courante', 2)->update(['prochaine_echeance' => '2027-06-01 10:00:00+02']);
    dixRendreDues(array_fill_keys(array_column($campagnes, 'id'), 4), dixLe(3, '10:00'));
    $jour3 = dixJournee(3);
    expect($jour3)->toHaveCount(30);
    dixToutSurSonDomaine($jour3);

    // ── Sur les quatre jours ─────────────────────────────────────────────────────────────────────────────────────────
    $tous = array_column($this->serveur->recus, 'destinataire');
    expect(array_intersect($tous, $interdits))->toBe([])
        ->and($tous)->toContain($libre['fiches'][0]['email'])
        ->and(DB::table('envoi_inscriptions')->where('motif_arret', Sequenceur::MOTIF_REPORTS_EPUISES)->count())->toBe(0);
});
