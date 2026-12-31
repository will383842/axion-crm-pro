<?php

/**
 * V4-39 : un apporteur du réseau n'est jamais démarché (ADR V2-61). Données fictives (`*.example.test`), aucun envoi réel.
 */

use App\Crm\Campagnes\EligibiliteAdresse;
use App\Crm\Campagnes\GardeApporteurs;
use App\Crm\Campagnes\ReglageDestinataires;
use App\Crm\Campagnes\ResolveurDestinataires;
use App\Crm\Emails\VerificationEmail;
use App\Crm\Fiche\EnvoisContact;
use App\Crm\FichesProtegees;
use App\Crm\Joignabilite\Joignabilite;
use App\Crm\Opposition\ExportRefuse;
use App\Crm\ReseauApporteurs\Etape;
use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Campagnes\LotDestinataires;
use App\Envoi\Campagnes\SelectionDestinataires;
use App\Envoi\Campagnes\SelectionRefusee;
use App\Envoi\Conformite\MotifRegroupe;
use App\Envoi\Conformite\PuisJeEcrire;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\Gardes\DemandeEnvoi;
use App\Envoi\Gardes\EnvoiAutorise;
use App\Envoi\PasserelleLocale;
use App\Envoi\Sequence\ComposeurSequence;
use App\Envoi\Sequence\DemandeComposition;
use App\Envoi\Sequence\Inscriptions;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Envoi\Sequence\ParametresExpedition;
use App\Envoi\Sequence\RefusSequenceur;
use App\Envoi\Sequence\Sequenceur;
use App\Envoi\Simulateur\FauxServeurEnvoi;
use App\Envoi\Temoins\PorteTemoins;
use App\Services\Audit\AuditHashChain;
use App\Socle\Espace\FonctionsEspace;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AuteurRegistre;
use Tests\Support\DoublonsFixtures as F;
use Tests\Support\EntreprisesOrdinaires as O;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->group('envoi', 'rgpd');

const JPA_DOMAINE = 'zz-envoi.example.invalid';

beforeEach(function () {
    $this->ws = AuteurRegistre::espace('zz-jpa');
    config(['crm.ingest.business_workspace' => F::slug($this->ws)]);
    $this->reseau = (string) DB::table('workspaces')->where('slug', 'reseau-apporteurs')->value('id');
    $this->lundi = new DateTimeImmutable('2026-11-16 10:00:00', new DateTimeZone('Europe/Paris'));
    $this->maintenant = $this->lundi;
    FonctionsEspace::regler($this->ws, 'federations', true);
    (new DepotSocleDb)->eteindreTemoins($this->ws, 'test-jpa');
    WorkspaceContext::set($this->ws);
    DB::table('envoi_domaines')->insert(['workspace_id' => $this->ws, 'nom' => JPA_DOMAINE, 'achete_le' => '2026-01-01',
        'dmarc_verifie_le' => $this->lundi->format('c'), 'spf_verifie_le' => $this->lundi->format('c'), 'dkim_verifie_le' => $this->lundi->format('c')]);
    $this->faux = new FauxServeurEnvoi;
});

afterEach(function () {
    try {
        WorkspaceContext::clear();
    } catch (Throwable) {
    }
});

/**
 * @param  list<string>  $adresses
 * @param  array<string, mixed>  $plus
 */
function jpaApporteur(object $t, array $adresses = [], array $plus = []): string
{
    $id = (string) Str::uuid();
    DB::table('reseau_apporteurs')->insert($plus + ['id' => $id, 'workspace_id' => $t->reseau, 'reference_externe' => 'jpa-ref-' . substr($id, 0, 12),
        'type' => 'particulier', 'statut' => 'actif', 'empreintes' => '{' . implode(',', array_map(ListeSuppression::empreinte(...), $adresses)) . '}']);

    return $id;
}

/** Fiche « fédérations » prête à partir : [entreprise, contact]. */
function jpaFiche(object $t, string $email): array
{
    $e = F::fiche($t->ws, 'ZZ Entreprise', ['country_code' => 'FR', 'first_info_at' => $t->lundi->modify('-3 days')->format('c')]);
    F::lier($t->ws, $e, F::tag($t->ws, FichesProtegees::TAG_FEDERATIONS));
    $c = (int) DB::table('contacts')->insertGetId(['workspace_id' => $t->ws, 'company_id' => $e, 'last_name' => 'Nom-' . Str::random(6), 'email' => $email, 'email_status' => 'valid',
        'created_at' => $t->lundi->modify('-3 days')->format('c'), 'first_info_at' => $t->lundi->modify('-3 days')->format('c')]);
    jpaVerdict($t, $email);

    return [$e, $c];
}

function jpaVerdict(object $t, string $email): void
{
    DB::table('envoi_verdicts_adresse')->insert(['workspace_id' => $t->ws, 'empreinte_adresse' => ListeSuppression::empreinte($email),
        'verdict' => 'valide', 'verifie_le' => $t->lundi->modify('-2 days')->format('c'), 'source' => 'test']);
}

/** @return array{0: string, 1: string} inscription et séquence à deux étapes */
function jpaInscrire(object $t, int $contact): array
{
    $sequence = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $sequence, 'workspace_id' => $t->ws, 'nom' => 'Séquence fictive', 'fenetre_debut' => 9, 'fenetre_fin' => 17]);
    foreach ([1 => 0, 2 => 2] as $rang => $delai) {
        DB::table('envoi_sequence_etapes')->insert(['workspace_id' => $t->ws, 'sequence_id' => $sequence, 'rang' => $rang, 'delai_jours_ouvres' => $delai, 'sujet' => 'Sujet ' . $rang, 'corps' => 'Corps']);
    }

    return [(new Inscriptions(new LecteurFicheDb))->inscrire($t->ws, $sequence, $contact, $t->maintenant), $sequence];
}

function jpaSequenceur(object $t): Sequenceur
{
    DB::table('envoi_domaines')->where('workspace_id', $t->ws)->update(['dmarc_verifie_le' => $t->maintenant->format('c'),
        'spf_verifie_le' => $t->maintenant->format('c'), 'dkim_verifie_le' => $t->maintenant->format('c')]);
    $composeur = new class implements ComposeurSequence
    {
        public function composer(DemandeComposition $d): string
        {
            return "Message-ID: {$d->messageId}\r\nSubject: {$d->sujet}\r\n\r\n{$d->corps}";
        }
    };

    return new Sequenceur(
        new PasserelleLocale($t->faux, new DepotSocleDb, true, 300, fn () => $t->maintenant, $t->ws, 300, fn () => WorkspaceContext::current()),
        new LecteurFicheDb,
        $composeur,
        new ParametresExpedition(JPA_DOMAINE, 'from@' . JPA_DOMAINE, 'ZZ Expediteur SAS'),
    );
}

function jpaInscription(string $id): object
{
    return DB::table('envoi_inscriptions')->where('id', $id)->first();
}

function jpaPorte(object $t, string $email, bool $information = false, bool $repli = false): ?string
{
    return EnvoiAutorise::verifier(new DemandeEnvoi(
        $t->ws,
        $email,
        [['verification' => 'valide']],
        'FR',
        null,
        JPA_DOMAINE,
        'ZZ Expediteur SAS',
        $t->lundi->modify('-5 days'),
        null,
        'federations',
        repliGenerique: $repli,
        information: $information,
    ), $t->lundi)->refus;
}

/** @param  list<string>  $adresses  une fiche d'entreprise ordinaire par adresse, réunies dans une liste */
function jpaCampagne(object $t, array $adresses): string
{
    $contacts = [];
    foreach ($adresses as $a) {
        $e = F::fiche($t->ws, 'ZZ Entreprise', O::fiche($t->ws, []));
        $contacts[] = F::contact($t->ws, $e, 'Zed', 'ZZ' . Str::random(8), ['email' => $a, 'created_at' => now()->subDays(40), 'first_info_at' => now()->subDays(30)]);
    }

    return jpaListe($t, $contacts);
}

/** @param  list<int>  $contacts */
function jpaListe(object $t, array $contacts): string
{
    $liste = (int) DB::table('listes_manuelles')->insertGetId(['workspace_id' => $t->ws, 'nom' => 'Liste ' . Str::random(6)]);
    foreach ($contacts as $c) {
        DB::table('listes_manuelles_membres')->insert(['workspace_id' => $t->ws, 'liste_id' => $liste, 'contact_id' => $c, 'origine' => 'coche']);
    }

    return app(DepotCampagnes::class)->creer($t->ws, 'Campagne fictive', ['type' => 'liste', 'reference' => (string) $liste, 'libelle' => 'Cible'], [], 1, [], 'test');
}

function jpaLot(object $t, string $campagne, string $mode = 'proprio'): LotDestinataires
{
    if ($mode === 'app') {
        WorkspaceContext::set($t->ws);
        DB::statement('SET LOCAL ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
    }
    try {
        return (new SelectionDestinataires)->lot($t->ws, $campagne, 'entreprises');
    } finally {
        if ($mode === 'app') {
            DB::statement('RESET ROLE');
        }
    }
}

test('sélection : toutes les étapes, effacé et « à vérifier » sont écartés, comme une entreprise ordinaire au même domaine ; une autre reste', function (string $mode) {
    $adresses = [];
    foreach (Etape::TOUTES as $etape) {
        $statut = in_array($etape, ['actif', 'suspendu', 'termine'], true) ? $etape : 'en_attente';
        jpaApporteur($this, [$adresses[] = "{$etape}@jpa.example.test"], ['etape' => $etape, 'statut' => $statut]);
    }
    jpaApporteur($this, [$adresses[] = 'efface@jpa.example.test'], ['statut' => 'en_attente', 'efface_le' => now()]);
    jpaApporteur($this, [$adresses[] = 'a-verifier@jpa.example.test'], ['a_verifier_le' => now()]);
    $campagne = jpaCampagne($this, [...$adresses, 'voisin@jpa.example.test', 'voisin@jpa-autre.example.test']);

    $lot = jpaLot($this, $campagne, $mode);

    $somme = array_sum(array_map(static fn (string $m): int => $lot->compteurs[$m], SelectionDestinataires::MOTIFS));
    expect($lot->compteurs[EligibiliteAdresse::HORS_PROSPECTION])->toBe(count($adresses) + 1)
        ->and($lot->compteurs['retenus'])->toBe(1)
        ->and($lot->compteurs['membres'])->toBe($lot->compteurs['retenus'] + $somme);
})->with(['app', 'proprio']);

test('formes : casse, accents, espace insécable, point final, alias, domaine xn--, seconde empreinte, inscription seule', function () {
    $xn = (string) idn_to_ascii('société.example.test', IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
    jpaApporteur($this, ['zed@jpa.example.test', 'élodie@jpa.example.test', 'a@société.example.test']);
    $seule = jpaApporteur($this);
    $sequence = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $sequence, 'workspace_id' => $this->reseau, 'nom' => 'Lettre fictive']);
    DB::table('envoi_inscriptions')->insert(['workspace_id' => $this->reseau, 'sequence_id' => $sequence, 'population' => 'reseau', 'reseau_apporteur_id' => $seule,
        'contact_id' => null, 'entreprise_id' => null, 'statut' => 'active', 'empreinte_adresse' => ListeSuppression::empreinte('inscrit@jpa.example.test'), 'prochaine_echeance' => now()->addDay(), 'version_figee' => '{}']);
    $formes = ['ZED@JPA.example.test', "zed@jpa.example.test\u{00A0}", 'zed@jpa.example.test.', 'zed+salon@jpa.example.test',
        'Élodie@jpa.example.test', "a@{$xn}", 'inscrit@jpa.example.test'];

    $lu = GardeApporteurs::lire([...$formes, 'voisin@jpa.example.test']);

    expect(array_keys($lu['connues']))->toEqualCanonicalizing($formes)->and($lu['incomplete'])->toBeFalse();
});

test('départ : apporteur ajouté après l’inscription, refus définitif sans aucune opposition ; le collègue part', function () {
    [, $c1] = jpaFiche($this, 'app@jpa.example.test');
    [, $c2] = jpaFiche($this, 'collegue@jpa.example.test');
    [$i1] = jpaInscrire($this, $c1);
    [$i2] = jpaInscrire($this, $c2);
    jpaApporteur($this, ['app@jpa.example.test']);

    expect(jpaSequenceur($this)->traiter($this->ws, $i1, $this->maintenant))->toBe(Sequenceur::REFUSE)
        ->and(jpaInscription($i1)->motif_arret)->toBe('garde:' . EligibiliteAdresse::HORS_PROSPECTION)
        ->and($this->faux->appels)->toBe(0)
        ->and(jpaInscription($i2)->statut)->toBe('active');
    foreach (['envoi_oppositions', 'envoi_oppositions_registre', 'opt_out'] as $table) {
        expect(DB::table($table)->count())->toBe(0);
    }
    expect(jpaSequenceur($this)->traiter($this->ws, $i2, $this->maintenant))->toBe(Sequenceur::ENVOYE);
});

test('départ dans un espace tiers : le code gardé en base est neutre et l’historique d’envoi ne montre rien', function () {
    [, $c] = jpaFiche($this, 'tiers@jpa.example.test');
    [$i] = jpaInscrire($this, $c);
    jpaApporteur($this, ['tiers@jpa.example.test']);
    DB::table('contacts')->where('id', $c)->update(['person_key' => str_repeat('a', 64)]);
    config(['crm.ingest.business_workspace' => F::slug(F::espace('zz-jpa-principal'))]);

    expect(jpaSequenceur($this)->traiter($this->ws, $i, $this->maintenant))->toBe(Sequenceur::REFUSE)
        ->and($this->faux->appels)->toBe(0)
        ->and(jpaInscription($i)->motif_arret)->toBe('garde:' . RefusSequenceur::ECARTEE)
        ->and(DB::table('envoi_messages')->where('inscription_id', $i)->value('refus'))->toBe(RefusSequenceur::ECARTEE)
        ->and(DB::table('envoi_oppositions')->count())->toBe(0);

    $historique = app(EnvoisContact::class)->pour($this->ws, str_repeat('a', 64));
    $base = [DB::table('envoi_inscriptions')->where('workspace_id', $this->ws)->get(), DB::table('envoi_messages')->where('workspace_id', $this->ws)->get()];
    expect($historique['envois'])->not->toBeEmpty()
        ->and(json_encode($historique))->not->toContain('hors_prospection')->not->toContain('apporteur')
        ->and(json_encode($base))->not->toContain(EligibiliteAdresse::HORS_PROSPECTION);
});

test('relance : l’étape 1 est partie, il devient apporteur, l’étape 2 ne part jamais', function () {
    [, $c] = jpaFiche($this, 'relance@jpa.example.test');
    [$i] = jpaInscrire($this, $c);
    expect(jpaSequenceur($this)->traiter($this->ws, $i, $this->maintenant))->toBe(Sequenceur::ENVOYE);
    jpaApporteur($this, ['relance@jpa.example.test']);
    $this->maintenant = $this->lundi->modify('+2 days');

    expect(jpaSequenceur($this)->traiter($this->ws, $i, $this->maintenant))->toBe(Sequenceur::REFUSE)
        ->and($this->faux->appels)->toBe(1);
});

test('porte : message d’information et repli générique refusés aussi', function (bool $information, bool $repli) {
    jpaVerdict($this, 'info@jpa.example.test');
    expect(jpaPorte($this, 'info@jpa.example.test', $information, $repli))->toBeNull();
    jpaApporteur($this, ['info@jpa.example.test']);
    expect(jpaPorte($this, 'info@jpa.example.test', $information, $repli))->toBe(EligibiliteAdresse::HORS_PROSPECTION);
})->with(['information' => [true, false], 'repli générique' => [false, true]]);

test('opposé ET apporteur : le motif d’opposition prime (sélection et départ)', function () {
    jpaVerdict($this, 'deux@jpa.example.test');
    jpaApporteur($this, ['deux@jpa.example.test']);
    DB::table('opt_out')->insert(['scope' => 'business', 'email_hash' => ListeSuppression::empreinte('deux@jpa.example.test'), 'source' => 'test', 'created_at' => now()]);

    $lot = jpaLot($this, jpaCampagne($this, ['deux@jpa.example.test']));

    expect($lot->compteurs['opposition'])->toBe(1)->and($lot->compteurs[EligibiliteAdresse::HORS_PROSPECTION])->toBe(0)
        ->and(jpaPorte($this, 'deux@jpa.example.test'))->toBe(EligibiliteAdresse::OPPOSITION);
});

test('normal : espace absent ou table vide, l’envoi est permis ; espace à la corbeille, l’apporteur reste refusé', function () {
    jpaVerdict($this, 'normal@jpa.example.test');
    expect(jpaPorte($this, 'normal@jpa.example.test'))->toBeNull();
    DB::table('workspaces')->where('id', $this->reseau)->update(['slug' => 'zz-jpa-renomme']);
    expect(jpaPorte($this, 'normal@jpa.example.test'))->toBeNull();
    DB::table('workspaces')->where('id', $this->reseau)->update(['slug' => 'reseau-apporteurs', 'deleted_at' => now()]);
    jpaApporteur($this, ['normal@jpa.example.test']);
    expect(jpaPorte($this, 'normal@jpa.example.test'))->toBe(EligibiliteAdresse::HORS_PROSPECTION);
});

test('panne : colonne absente, sélection refusée et départ repoussé, inscription active', function () {
    [, $c] = jpaFiche($this, 'panne@jpa.example.test');
    [$i] = jpaInscrire($this, $c);
    $campagne = jpaCampagne($this, ['autre@jpa.example.test']);
    DB::statement('ALTER TABLE reseau_apporteurs RENAME COLUMN empreintes TO zz_empreintes');

    expect(fn () => jpaLot($this, $campagne))->toThrow(SelectionRefusee::class);
    WorkspaceContext::set($this->ws);
    jpaSequenceur($this)->executer($this->ws, $this->maintenant);

    expect(jpaInscription($i)->statut)->toBe('active')->and($this->faux->appels)->toBe(0);
});

test('liste incomplète : sélection refusée, départ reporté sans compteur ; l’empreinte reçue, il repart', function () {
    [, $c] = jpaFiche($this, 'attente@jpa.example.test');
    [$i] = jpaInscrire($this, $c);
    $muet = jpaApporteur($this);
    $campagne = jpaCampagne($this, ['autre@jpa.example.test']);
    $reports = jpaInscription($i)->reports;

    expect(fn () => jpaLot($this, $campagne))->toThrow(SelectionRefusee::class, 'La liste des apporteurs est incomplète');
    WorkspaceContext::set($this->ws);
    expect(jpaSequenceur($this)->traiter($this->ws, $i, $this->maintenant))->toBe(Sequenceur::REPORTE)
        ->and(jpaInscription($i)->reports)->toBe($reports);

    DB::table('reseau_apporteurs')->where('id', $muet)->update(['empreintes' => '{' . ListeSuppression::empreinte('muet@jpa.example.test') . '}']);
    $this->maintenant = $this->lundi->modify('+1 day');
    expect(jpaSequenceur($this)->traiter($this->ws, $i, $this->maintenant))->toBe(Sequenceur::ENVOYE);
});

test('neutralité : un espace tiers ne voit qu’une opposition ; l’espace principal voit le vrai motif', function () {
    [, $contact] = jpaFiche($this, 'neutre@jpa.example.test');
    jpaApporteur($this, ['neutre@jpa.example.test']);
    $campagne = jpaListe($this, [$contact]);
    $reponse = fn (): array => app(PuisJeEcrire::class)->repondre($this->ws, 'neutre@jpa.example.test', $this->lundi);
    expect(jpaLot($this, $campagne)->compteurs[EligibiliteAdresse::HORS_PROSPECTION])->toBe(1)
        ->and($reponse()['motif'])->toBe(MotifRegroupe::CONTACT_ECARTE);

    config(['crm.ingest.business_workspace' => F::slug(F::espace('zz-jpa-principal'))]);
    $lot = jpaLot($this, $campagne);
    expect($lot->compteurs[EligibiliteAdresse::HORS_PROSPECTION])->toBe(0)->and($lot->compteurs['opposition'])->toBe(1)
        ->and($reponse())->toBe(['peut' => false, 'motif' => MotifRegroupe::OPPOSITION])
        ->and(DB::table('envoi_oppositions')->count())->toBe(0);

    jpaApporteur($this);
    try {
        jpaLot($this, $campagne);
        $message = null;
    } catch (SelectionRefusee $e) {
        $message = $e->getMessage();
    }
    expect($message)->not->toBeNull()->not->toContain('apporteur');
});

test('message d’essai : l’adresse d’un apporteur ne peut pas servir de témoin ; une adresse inconnue, si', function () {
    jpaApporteur($this, ['temoin@jpa.example.test']);

    expect(PorteTemoins::connueDuCrm($this->ws, 'temoin@jpa.example.test'))->toBeTrue()
        ->and(PorteTemoins::connueDuCrm($this->ws, 'libre@jpa.example.test'))->toBeFalse();
});

test('fichier refusé, liste incomplète : la cause est dite, sans nommer les apporteurs à un autre espace', function () {
    expect(ExportRefuse::listeIncomplete(true)->getMessage())->toContain('apporteurs est incomplète')->not->toContain('Réessayez')
        ->and(ExportRefuse::listeIncomplete(false)->getMessage())->toContain('incomplète')->not->toContain('apporteur')
        ->and((new ExportRefuse)->getMessage())->toContain('oppositions');
});

test('coût : 5 000 apporteurs, une seule lecture de la table quel que soit le nombre d’adresses', function () {
    DB::insert("INSERT INTO reseau_apporteurs (id, workspace_id, reference_externe, type, statut, empreintes)
        SELECT gen_random_uuid(), ?, 'jpa-cout-' || g, 'particulier', 'actif', ARRAY[encode(sha256(convert_to('cout' || g || '@jpa.example.test', 'UTF8')), 'hex')]
          FROM generate_series(1, 5000) AS g", [$this->reseau]);
    $compte = function (int $n): array {
        $adresses = array_map(static fn (int $i): string => "cout{$i}@jpa.example.test", range(1, $n));
        DB::enableQueryLog();
        DB::flushQueryLog();
        $debut = microtime(true);
        $lu = GardeApporteurs::lire($adresses);
        $duree = microtime(true) - $debut;
        $sql = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();
        expect($lu['connues'])->toHaveCount($n)->and($duree)->toBeLessThan(3.0);

        return [count($sql), count(array_filter($sql, static fn (string $q): bool => str_contains($q, 'reseau_apporteurs')))];
    };

    [$une, $cinqCents] = [$compte(1), $compte(500)];

    expect($cinqCents)->toBe($une)->and($une[1])->toBe(1);
});

test('fichiers : ni l’aperçu d’une audience ni la liste en fichier ne portent l’apporteur', function () {
    $this->mock(AuditHashChain::class)->shouldReceive('record')->andReturn(1);
    // Le segment et l'audience ne se recouvrent jamais (`FichesProtegees`) : le même jeu, d'abord dans l'une, puis dans l'autre.
    $tag = F::tag($this->ws, 'zz-cible');
    $e = F::fiche($this->ws, 'ZZ Club', ['joignabilite' => Joignabilite::EMAIL_VALIDE]);
    F::lier($this->ws, $e, $tag);
    foreach (['apporteur@jpa.example.test', 'membre@jpa.example.test'] as $a) {
        F::contact($this->ws, $e, 'Zed', 'ZZ' . Str::random(8), ['email' => $a, 'metadata' => json_encode(['email_verification' => [
            'statut' => VerificationEmail::VALIDE, 'verifie_par' => VerificationEmail::SOURCE, 'empreinte' => VerificationEmail::empreinte($a),
        ]])]);
    }
    jpaApporteur($this, ['apporteur@jpa.example.test']);

    $apercu = app(ResolveurDestinataires::class)->resoudre(
        $this->ws,
        ['all' => [['field' => 'tags', 'op' => 'contains_any', 'value' => ['zz-cible']]]],
        new ReglageDestinataires(ReglageDestinataires::LES_DEUX),
        null,
    );
    expect(array_column($apercu['lignes'], 'email'))->toBe(['membre@jpa.example.test'])
        ->and($apercu['exclues'][EligibiliteAdresse::HORS_PROSPECTION])->toBe(1);

    DB::table('tags')->where('id', $tag)->update(['slug' => FichesProtegees::TAG_ORGANISATEURS]);
    $sortie = (string) tempnam(sys_get_temp_dir(), 'jpa-');
    try {
        expect(Artisan::call('crm:campagne:destinataires', ['segment' => 'organisateurs-evenements', 'sortie' => $sortie]))->toBe(0)
            ->and(Artisan::output())->toMatch('/ecartees_apporteur\s*\|\s*1\b/')
            ->and((string) file_get_contents($sortie))->toContain('membre@jpa.example.test')->not->toContain('apporteur@jpa.example.test');
    } finally {
        @unlink($sortie);
    }
});
