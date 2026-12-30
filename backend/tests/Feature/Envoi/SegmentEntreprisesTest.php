<?php

use App\Crm\Campagnes\EntrepriseOrdinaire;
use App\Crm\Campagnes\Segments;
use App\Crm\FichesProtegees;
use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Campagnes\LotDestinataires;
use App\Envoi\Campagnes\SelectionDestinataires;
use App\Envoi\Depot\DepotSocleDb;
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
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AuteurRegistre;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

/*
 * Segment « entreprises » : fermé par défaut, réglé espace par espace ; fermé, on n'envoie pas et l'inscription attend.
 * Vraies classes ; seul le serveur d'envoi est simulé. Données fictives en `example.test`.
 */
uses(TestCase::class, RefreshDatabase::class)->group('envoi');

const SEG_DOMAINE = 'zz-seg.example.test';

beforeEach(function () {
    $this->lundi = new DateTimeImmutable('2026-11-16 10:00:00', new DateTimeZone('Europe/Paris'));
    config(['envoi.cle_desinscription' => str_repeat('k', 40), 'envoi.desinscription_hote' => 'app', 'envoi.desinscription_hotes' => ['app' => 'https://app.example.test', 'api' => 'https://api.example.test'],
        'envoi.liens.domaines_clients' => []]);
    $this->ws = segEspace($this->lundi);
    $this->faux = new FauxServeurEnvoi;
});

afterEach(fn () => WorkspaceContext::clear());

function segEspace(DateTimeImmutable $lundi): string
{
    $ws = AuteurRegistre::espace('zz-seg');
    (new DepotSocleDb)->eteindreTemoins($ws, 'test-seg');
    WorkspaceContext::set($ws);
    app(DepotReglages::class)->enregistrerIdentite($ws, ['raison_sociale' => 'ZZ Expediteur', 'forme' => 'SAS', 'adresse_postale' => '1 rue de l\'Exemple, 00000 Ville-Test',
        'signature' => 'Equipe ZZ', 'lien_rendez_vous' => null, 'bloc_information' => 'Source publique (article 14 du RGPD).'], 'test');
    $jour = $lundi->format('c');
    DB::table('envoi_domaines')->insert(['workspace_id' => $ws, 'nom' => SEG_DOMAINE, 'achete_le' => '2026-01-01', 'dmarc_verifie_le' => $jour, 'spf_verifie_le' => $jour, 'dkim_verifie_le' => $jour, 'flux' => 'prospection']);
    DB::table('envoi_boites')->insert(['workspace_id' => $ws, 'adresse' => 'contact@' . SEG_DOMAINE, 'hote' => 'imap.example.test', 'port' => 587, 'identifiants_chiffres' => 'x']);

    return $ws;
}

/** SIREN fictif à clé de contrôle valide (Luhn). */
function segSiren(): string
{
    static $n = 40000000;
    $b = (string) ++$n;
    for ($cle = 0; $cle <= 9; $cle++) {
        if (EnvoiAutorise::sirenValide($b . $cle)) {
            return $b . $cle;
        }
    }
    throw new LogicException('inatteignable');
}

/** Une entreprise ordinaire et une personne nommée, sauf ce que `$entreprise` ou `$contact` change. @return array{int, int} entreprise, contact */
function segFiche(object $t, string $email, array $entreprise = [], array $contact = [], ?string $tag = null): array
{
    $avant = $t->lundi->modify('-3 days')->format('c');
    $e = F::fiche($t->ws, 'ZZ Entreprise', $entreprise + ['siren' => segSiren(), 'country_code' => 'FR', 'first_info_at' => $avant,
        'relation_type' => 'prospect', 'entity_nature' => 'entreprise', 'lifecycle_stage' => 'nouveau', 'legal_form' => '5710']);
    if ($tag !== null) {
        F::lier($t->ws, $e, F::tag($t->ws, $tag));
    }

    return [$e, (int) DB::table('contacts')->insertGetId($contact + ['workspace_id' => $t->ws, 'company_id' => $e, 'last_name' => 'Fictif-' . Str::random(6), 'email' => $email,
        'email_status' => 'valid', 'created_at' => $avant, 'first_info_at' => $avant])];
}

function segInscrire(object $t, int $contact, string $email): string
{
    $s = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $s, 'workspace_id' => $t->ws, 'nom' => 'Séquence ZZ', 'fenetre_debut' => 9, 'fenetre_fin' => 17]);
    DB::table('envoi_sequence_etapes')->insert(['workspace_id' => $t->ws, 'sequence_id' => $s, 'rang' => 1, 'delai_jours_ouvres' => 0, 'sujet' => 'Sujet', 'corps' => 'Corps ' . $s]);
    DB::table('envoi_verdicts_adresse')->insert(['workspace_id' => $t->ws, 'empreinte_adresse' => ListeSuppression::empreinte($email), 'verdict' => 'valide', 'verifie_le' => $t->lundi->modify('-2 days')->format('c'), 'source' => 'test']);

    return (new Inscriptions(new LecteurFicheDb))->inscrire($t->ws, $s, $contact, $t->lundi);
}

function segCycle(object $t, ?DateTimeImmutable $quand = null): array
{
    $quand ??= $t->lundi;
    DB::table('envoi_domaines')->where('workspace_id', $t->ws)->update(array_fill_keys(['dmarc_verifie_le', 'spf_verifie_le', 'dkim_verifie_le'], $quand->format('c')));
    $p = new PasserelleLocale($t->faux, new DepotSocleDb, true, 300, fn () => $quand, $t->ws, 300, fn () => WorkspaceContext::current());

    return app(SourceExpeditionDb::class)->sequenceurPour($t->ws, $p, new LecteurFicheDb, 'prospection')->executer($t->ws, $quand);
}

/** @return array{string, ?string, int} statut, motif d'arrêt, reports */
function segEtat(string $ins): array
{
    $l = DB::table('envoi_inscriptions')->where('id', $ins)->sole();

    return [$l->statut, $l->motif_arret, (int) $l->reports];
}

/** Sélection d'une liste d'entreprises ; la somme des motifs est vérifiée à chaque fois. */
function segLot(object $t, array $entreprises): LotDestinataires
{
    $liste = (int) DB::table('listes_manuelles')->insertGetId(['workspace_id' => $t->ws, 'nom' => 'Liste ' . Str::random(6)]);
    foreach ($entreprises as $e) {
        DB::table('listes_manuelles_membres')->insert(['company_id' => $e, 'contact_id' => null, 'workspace_id' => $t->ws, 'liste_id' => $liste, 'origine' => 'coche']);
    }
    $campagne = app(DepotCampagnes::class)->creer($t->ws, 'Campagne fictive', ['type' => 'liste', 'reference' => (string) $liste, 'libelle' => 'Cible fictive'], [], 1, [], 'test');
    $lot = (new SelectionDestinataires)->lot($t->ws, $campagne, 'entreprises');
    $somme = array_sum(array_map(fn (string $m): int => $lot->compteurs[$m], SelectionDestinataires::MOTIFS));
    expect($lot->compteurs['membres'])->toBe($lot->compteurs['retenus'] + $somme);

    return $lot;
}

function segOuvrir(object $t, bool $ouvert = true): void
{
    FonctionsEspace::regler($t->ws, Segments::ENTREPRISES, $ouvert);
}

test('base_neuve_segment_ferme_et_connus_inchange', function () {
    expect(Segments::CONNUS)->toBe([Segments::ORGANISATEURS_EVENEMENTS, Segments::FEDERATIONS, Segments::PRESSE])
        ->and(Segments::OUVERTS_PAR_DEFAUT)->not->toContain(Segments::ENTREPRISES)
        ->and(FonctionsEspace::segmentsOuverts($this->ws))->toBe([])
        ->and(DB::table('fonctions_espace')->where('espace_id', $this->ws)->where('fonction', 'segment.entreprises')->count())->toBe(0);
    config(['crm.segments_ouverts' => 'entreprises']); // le réglage global n'ouvre jamais ce segment
    expect(Segments::ouvert(Segments::ENTREPRISES))->toBeFalse();
    segOuvrir($this);
    config(['crm.segments_par_espace' => true]);
    // Les chemins qui désignent un segment par son étiquette ne le voient pas.
    expect(Segments::ouverts($this->ws))->toBe([])->and(FonctionsEspace::segmentsOuverts($this->ws))->toBe([Segments::ENTREPRISES]);
});

test('espace_axion_segment_ferme_apres_migrations', function () {
    $axion = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $axion, 'name' => 'Axion', 'slug' => 'axion-ia', 'created_at' => now(), 'updated_at' => now()]);
    (require database_path('migrations/2026_11_02_000010_fonctions_espace.php'))->poserEtatActuelPourAxion();

    expect(FonctionsEspace::segmentsOuverts($axion))->toBe(Segments::CONNUS)
        ->and(FonctionsEspace::ouverte($axion, 'segment.entreprises'))->toBeFalse();
});

test('ferme_aucune_inscription_et_somme_des_motifs_juste', function () {
    [$e1, $c1] = segFiche($this, 'p@prospect.example.test');
    [$e2] = segFiche($this, 'q@prospect.example.test', ['legal_form' => null]);
    [$e3, $c3] = segFiche($this, 'f@federation.example.test', tag: FichesProtegees::TAG_FEDERATIONS);

    $lot = segLot($this, [$e1, $e2, $e3]);
    expect(array_map(fn ($d) => $d->contactId, $lot->destinataires))->toBe([$c3]) // segment existant : sélection inchangée
        ->and($lot->compteurs['segment_ferme'])->toBe(1)->and($lot->compteurs['hors_segment'])->toBe(1);

    segOuvrir($this);
    $lot = segLot($this, [$e1, $e2, $e3]);
    expect(array_map(fn ($d) => $d->contactId, $lot->destinataires))->toBe([$c1, $c3])
        ->and($lot->compteurs['segment_ferme'])->toBe(0)->and($lot->compteurs['hors_segment'])->toBe(1);
});

test('une opposition est comptée en opposition, pas en segment fermé', function () {
    [$e] = segFiche($this, 'p@prospect.example.test');
    DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte('p@prospect.example.test'), 'source' => 'test', 'created_at' => now()]);

    $lot = segLot($this, [$e]);
    expect($lot->compteurs['opposition'])->toBe(1)->and($lot->compteurs['segment_ferme'])->toBe(0);
});

test('ferme_apres_inscription_15_passages_toujours_active', function () {
    [, $c] = segFiche($this, 'p@prospect.example.test');
    segOuvrir($this);
    $ins = segInscrire($this, $c, 'p@prospect.example.test');
    segOuvrir($this, false);

    $quand = $this->lundi;
    for ($i = 0; $i < 15; $i++) {
        expect(segCycle($this, $quand))->toBe([Sequenceur::REPORTE => 1]);
        $quand = (new DateTimeImmutable((string) DB::table('envoi_inscriptions')->where('id', $ins)->value('prochaine_echeance')))->modify('+1 minute');
    }
    expect(segEtat($ins))->toBe(['active', null, 0])->and($this->faux->appels)->toBe(0)
        ->and(DB::table('envoi_messages')->where('inscription_id', $ins)->value('refus'))->toBe(EnvoiAutorise::SEGMENT_FERME);
});

test('un segment existant fermé compte toujours ses reports', function () {
    [, $c] = segFiche($this, 'f@federation.example.test', tag: FichesProtegees::TAG_FEDERATIONS);
    $ins = segInscrire($this, $c, 'f@federation.example.test');

    segCycle($this);
    expect(segEtat($ins))->toBe(['active', null, 1]);
});

test('oppose_et_segment_ferme_arret_pour_opposition', function () {
    $siren = segSiren();
    [, $c] = segFiche($this, 'p@prospect.example.test', ['siren' => $siren]);
    $ins = segInscrire($this, $c, 'p@prospect.example.test');
    F::opposerOrganisation($this->ws, $siren);

    segCycle($this);
    expect(segEtat($ins)[0])->toBe('arretee')->and(segEtat($ins)[1])->toBe('garde:' . EnvoiAutorise::OPPOSITION_REGISTRE)->and($this->faux->appels)->toBe(0);
});

test('presse_federation_organisateur_console_client_jamais_entreprises', function (Closure $preparer) {
    segOuvrir($this);
    [, $c] = $preparer($this);

    expect(EntrepriseOrdinaire::parmi($this->ws, [$c]))->toBe([])
        ->and((new LecteurFicheDb)->lire($this->ws, $c)?->segment)->not->toBe(Segments::ENTREPRISES);
})->with([
    'presse (fiche)' => [fn (object $t) => segFiche($t, 'p@media.example.test', tag: FichesProtegees::TAG_PRESSE)],
    'presse (contact)' => [fn (object $t) => segFiche($t, 'p@media.example.test', contact: ['external_ref' => 'journaliste:zz'])],
    'federation' => [fn (object $t) => segFiche($t, 'p@fede.example.test', tag: FichesProtegees::TAG_FEDERATIONS)],
    'organisateur' => [fn (object $t) => segFiche($t, 'p@salon.example.test', tag: FichesProtegees::TAG_ORGANISATEURS)],
    'participant gofab' => [fn (object $t) => segFiche($t, 'p@gofab.example.test', tag: FichesProtegees::TAG_GOFAB)],
    'console (fiche)' => [fn (object $t) => segFiche($t, 'p@console.example.test', tag: FichesProtegees::TAG_CONSOLE_CLIENT)],
    'console (personne)' => [fn (object $t) => segFiche($t, 'p@console.example.test', contact: ['discovery_source' => 'console'])],
    'client (stade)' => [fn (object $t) => segFiche($t, 'p@client.example.test', ['lifecycle_stage' => 'client'])],
    'client (adresse)' => [function (object $t) {
        segFiche($t, 'p+alias@client.example.test', ['lifecycle_stage' => 'client']);

        return segFiche($t, 'p@client.example.test');
    }],
    'pas un prospect' => [fn (object $t) => segFiche($t, 'p@autre.example.test', ['relation_type' => 'partenaire'])],
    'pas une entreprise' => [fn (object $t) => segFiche($t, 'p@autre.example.test', ['entity_nature' => null])],
    'adresse grand public' => [fn (object $t) => segFiche($t, 'zz-essai-fictif@gmail.com')],
    'fiche supprimée' => [fn (object $t) => segFiche($t, 'p@autre.example.test', ['deleted_at' => now()])],
]);

test('forme_juridique_vide_ou_siren_invalide_ecartee', function (array $entreprise) {
    segOuvrir($this);
    [, $bon] = segFiche($this, 'ok@prospect.example.test');
    [, $c] = segFiche($this, 'p@prospect.example.test', $entreprise);

    expect(EntrepriseOrdinaire::parmi($this->ws, [$bon, $c]))->toBe([$bon => true])
        ->and((new LecteurFicheDb)->lire($this->ws, $c)->segment)->toBeNull()
        ->and((new LecteurFicheDb)->lire($this->ws, $bon)->segment)->toBe(Segments::ENTREPRISES);
})->with([
    'forme vide' => [['legal_form' => null]],
    'entreprise individuelle' => [['legal_form' => '1000']],
    'siren invalide' => [['siren' => '123456789']],
    'sans siren' => [['siren' => null]],
]);

test('autre_espace_sans_effet', function () {
    [, $c] = segFiche($this, 'p@prospect.example.test');
    $ins = segInscrire($this, $c, 'p@prospect.example.test');
    FonctionsEspace::regler(AuteurRegistre::espace('zz-seg2'), Segments::ENTREPRISES, true);

    segCycle($this);
    expect(segEtat($ins))->toBe(['active', null, 0])->and($this->faux->appels)->toBe(0);
});

test('rouvert_un_seul_depart', function () {
    [, $c] = segFiche($this, 'p@prospect.example.test');
    $ins = segInscrire($this, $c, 'p@prospect.example.test');
    segCycle($this);
    segOuvrir($this);

    $quand = (new DateTimeImmutable((string) DB::table('envoi_inscriptions')->where('id', $ins)->value('prochaine_echeance')))->modify('+1 minute');
    expect(segCycle($this, $quand))->toBe([Sequenceur::ENVOYE => 1])->and(segCycle($this, $quand))->toBe([])->and($this->faux->appels)->toBe(1);
});

test('commande_journalisee_et_refuse_un_espace_inconnu', function () {
    $options = ['--auteur' => 'Essai', '--motif' => 'Essai de la commande'];
    $journal = fn (): array => DB::table('envoi_journal_commandes')->where('workspace_id', $this->ws)->where('commande', 'like', 'segment_entreprises%')->pluck('commande')->all();
    segOuvrir($this);

    expect(Artisan::call('envoi:segment-entreprises', ['workspace' => (string) Str::uuid(), 'action' => 'fermer'] + $options))->toBe(1)
        ->and(Artisan::call('envoi:segment-entreprises', ['workspace' => $this->ws, 'action' => 'fermer']))->toBe(1) // ni auteur ni motif
        ->and($journal())->toBe([])
        ->and(Artisan::call('envoi:segment-entreprises', ['workspace' => $this->ws, 'action' => 'fermer'] + $options))->toBe(0)
        ->and(FonctionsEspace::segmentsOuverts($this->ws))->toBe([])
        ->and($journal())->toBe(['segment_entreprises_fermer']);
});

test('la commande refuse d\'ouvrir : les apporteurs ne sont pas encore reconnaissables', function () {
    $code = Artisan::call('envoi:segment-entreprises', ['workspace' => $this->ws, 'action' => 'ouvrir', '--auteur' => 'Essai', '--motif' => 'Essai de la commande']);

    expect($code)->toBe(1)->and(Artisan::output())->toContain('apporteurs')
        ->and(DB::table('fonctions_espace')->where('espace_id', $this->ws)->where('fonction', 'segment.entreprises')->count())->toBe(0);
});

test('fiche devenue de santé après l\'inscription : rien ne part', function (string $naf) {
    segOuvrir($this);
    [$e, $c] = segFiche($this, 'p@prospect.example.test', ['naf' => '70.22Z']);
    $ins = segInscrire($this, $c, 'p@prospect.example.test');
    DB::table('companies')->where('id', $e)->update(['naf' => $naf]);

    segCycle($this);
    expect($this->faux->appels)->toBe(0)->and(array_slice(segEtat($ins), 0, 2))->toBe(['arretee', 'garde:' . EnvoiAutorise::SEGMENT_INCONNU]);
})->with(['86.21Z', '87.10A']);

test('la sélection compte les sociétés de santé hors segment, comme le départ', function () {
    segOuvrir($this);
    [$bon, $c] = segFiche($this, 'p@prospect.example.test', ['naf' => '47.73Z']);
    [$soin] = segFiche($this, 'q@prospect.example.test', ['naf' => '86.21Z']);
    [$hebergement] = segFiche($this, 'r@prospect.example.test', ['naf' => '87.30A']);

    $lot = segLot($this, [$bon, $soin, $hebergement]);
    expect(array_map(fn ($d) => $d->contactId, $lot->destinataires))->toBe([$c])->and($lot->compteurs['hors_segment'])->toBe(2);
});
