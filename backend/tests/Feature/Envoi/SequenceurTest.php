<?php

/**
 * Envoi P0 L1 — le séquenceur, testé aux bornes. Fixtures FICTIVES (`.example.invalid`).
 * Transport : FauxServeurEnvoi seulement, derrière la PasserelleLocale. Aucun réseau.
 */

use App\Crm\Campagnes\EligibiliteAdresse;
use App\Crm\FichesProtegees;
use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Chauffe\DecisionFrein;
use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Chauffe\GardeChauffe;
use App\Envoi\Chauffe\ResolveurEnMemoire;
use App\Envoi\Contrat\MessageAEnvoyer;
use App\Envoi\Contrat\ResultatInjection;
use App\Envoi\Contrat\ServeurEnvoi;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\Dns\ResolveurDns as ResolveurAdresses;
use App\Envoi\Exceptions\EnvoiRefuse;
use App\Envoi\Exceptions\InjectionIncertaine;
use App\Envoi\Exceptions\RefusDefinitifServeur;
use App\Envoi\Gardes\EnvoiAutorise;
use App\Envoi\JourEnvoi;
use App\Envoi\Liens\DepotHotesLiens;
use App\Envoi\Liens\MotifLien;
use App\Envoi\ListesNoires\DepotControlesDb;
use App\Envoi\ListesNoires\ResolveurDns as ResolveurListes;
use App\Envoi\ListesNoires\Ressource;
use App\Envoi\ListesNoires\StatutListe;
use App\Envoi\Message\ControleurContenu;
use App\Envoi\Message\MessageRefuse;
use App\Envoi\PasserelleLocale;
use App\Envoi\Sequence\ChoixBoite;
use App\Envoi\Sequence\ComposeurSequence;
use App\Envoi\Sequence\DemandeComposition;
use App\Envoi\Sequence\Evenement;
use App\Envoi\Sequence\FenetreHoraire;
use App\Envoi\Sequence\Inscriptions;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Envoi\Sequence\ParametresExpedition;
use App\Envoi\Sequence\RefusSequenceur;
use App\Envoi\Sequence\Sequenceur;
use App\Envoi\Sequence\SourceExpeditionDb;
use App\Envoi\Serveur\ServeurEnvoiRefuse;
use App\Envoi\Simulateur\FauxServeurEnvoi;
use App\Envoi\Smtp\EnvoiSmtpRefuse;
use App\Socle\Espace\FonctionsEspace;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Support\AlertesE5;
use Tests\Support\AuteurRegistre;
use Tests\Support\DoublonsFixtures as F;
use Tests\Support\ServeurAvantInjection;
use Tests\Support\ServeurEspion;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const SEQ_DOMAINE = 'zz-envoi.example.invalid';

/** Un composeur de test : en-têtes de fil visibles, aucun suivi d'ouverture. */
function seqComposeur(): ComposeurSequence
{
    return new class implements ComposeurSequence
    {
        /** @var list<DemandeComposition> */
        public array $vues = [];

        public function composer(DemandeComposition $d): string
        {
            $this->vues[] = $d;

            return "Message-ID: {$d->messageId}\r\nIn-Reply-To: " . ($d->inReplyTo ?? '') . "\r\nReferences: " . implode(' ', $d->references) . "\r\nSubject: {$d->sujet}\r\n\r\n{$d->corps}";
        }
    };
}

beforeEach(function () {
    $this->ws = AuteurRegistre::espace('zz-envoi-l1');
    $this->lundi = new DateTimeImmutable('2026-11-16 10:00:00', new DateTimeZone('Europe/Paris'));
    FonctionsEspace::regler($this->ws, 'federations', true);
    // Le mode témoins ne s'éteint que par la commande locale (déclencheur envoi_drapeaux_garde) : on passe par elle.
    (new DepotSocleDb)->eteindreTemoins($this->ws, 'test-sequenceur'); // le mode témoins est testé ailleurs (PasserelleLocaleTest)
    // La passerelle refuse tout message dont l'espace n'est pas le contexte courant : l'appelant (worker) l'ouvre.
    WorkspaceContext::set($this->ws);
    DB::table('envoi_domaines')->insert([
        'workspace_id' => $this->ws, 'nom' => SEQ_DOMAINE, 'achete_le' => '2026-01-01',
        'dmarc_verifie_le' => $this->lundi->format('c'), 'spf_verifie_le' => $this->lundi->format('c'), 'dkim_verifie_le' => $this->lundi->format('c'),
    ]);
    $this->faux = new FauxServeurEnvoi;
    $this->composeur = seqComposeur();
    $this->maintenant = $this->lundi;
    $this->seq = function (): Sequenceur {
        // Le contrôle DNS doit dater du jour (Paris) de l'envoi : on le date de « maintenant ».
        DB::table('envoi_domaines')->where('workspace_id', $this->ws)->update([
            'dmarc_verifie_le' => $this->maintenant->format('c'), 'spf_verifie_le' => $this->maintenant->format('c'), 'dkim_verifie_le' => $this->maintenant->format('c'),
        ]);

        return new Sequenceur(
            new PasserelleLocale($this->faux, new DepotSocleDb, true, 300, fn () => $this->maintenant, $this->ws, 300, fn () => WorkspaceContext::current()),
            new LecteurFicheDb,
            $this->composeur,
            new ParametresExpedition(SEQ_DOMAINE, 'from@' . SEQ_DOMAINE, 'ZZ Expediteur SAS'),
        );
    };
});

afterEach(function () {
    // Un test qui attend une exception SQL laisse la transaction de RefreshDatabase avortée : le
    // `set_config` de `clear()` y échoue, mais l'état PHP est déjà remis à zéro et le rollback défait le reste.
    try {
        WorkspaceContext::clear();
    } catch (Throwable) {
        // transaction avortée : rien d'autre à nettoyer
    }
});

/** Une séquence de $etapes étapes (délais 0, 2, 3 jours ouvrés) ; retourne son id. */
function seqSequence(object $t, int $etapes = 3, int $debut = 9, int $fin = 17): string
{
    $id = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $id, 'workspace_id' => $t->ws, 'nom' => 'Séquence test', 'fenetre_debut' => $debut, 'fenetre_fin' => $fin]);
    foreach (array_slice([0, 2, 3], 0, $etapes) as $i => $delai) {
        DB::table('envoi_sequence_etapes')->insert([
            'workspace_id' => $t->ws, 'sequence_id' => $id, 'rang' => $i + 1, 'delai_jours_ouvres' => $delai,
            'sujet' => 'Sujet v1 étape ' . ($i + 1), 'corps' => 'Corps v1 étape ' . ($i + 1),
        ]);
    }

    return $id;
}

/** Une fiche contactable : [entreprise, contact]. */
function seqFiche(object $t, string $email, ?int $entreprise = null): array
{
    if ($entreprise === null) {
        $entreprise = F::fiche($t->ws, 'ZZ Entreprise', ['country_code' => 'FR', 'first_info_at' => $t->lundi->modify('-3 days')->format('c')]);
        $tag = F::tag($t->ws, FichesProtegees::TAG_FEDERATIONS);
        F::lier($t->ws, $entreprise, $tag);
    }
    $contact = (int) DB::table('contacts')->insertGetId([
        'workspace_id' => $t->ws, 'company_id' => $entreprise, 'last_name' => 'Dupont-' . substr(md5($email), 0, 6),
        'email' => $email, 'email_status' => 'valid',
        // Dates du CONTACT (article 14) fixées par rapport à « lundi » : jamais le now() réel de la base.
        'created_at' => $t->lundi->modify('-3 days')->format('c'), 'first_info_at' => $t->lundi->modify('-3 days')->format('c'),
    ]);
    DB::table('envoi_verdicts_adresse')->insert([
        'workspace_id' => $t->ws, 'empreinte_adresse' => ListeSuppression::empreinte($email),
        'verdict' => 'valide', 'verifie_le' => $t->lundi->modify('-2 days')->format('c'), 'source' => 'test',
    ]);

    return [$entreprise, $contact];
}

/** Fiche avec attributs d'entreprise et de contact imposés : [entreprise, contact]. */
function seqFicheAvec(object $t, string $email, array $entreprise = [], array $contact = [], bool $presse = false): array
{
    $e = F::fiche($t->ws, 'ZZ Entreprise', array_merge(['country_code' => 'FR', 'first_info_at' => $t->lundi->modify('-3 days')->format('c')], $entreprise));
    F::lier($t->ws, $e, F::tag($t->ws, FichesProtegees::TAG_FEDERATIONS));
    $c = (int) DB::table('contacts')->insertGetId(array_merge([
        'workspace_id' => $t->ws, 'company_id' => $e, 'last_name' => 'Martin-' . substr(md5($email . microtime()), 0, 6),
        'email' => $email, 'email_status' => 'valid',
        'created_at' => $t->lundi->modify('-3 days')->format('c'), 'first_info_at' => $t->lundi->modify('-3 days')->format('c'),
    ], $contact));
    DB::table('envoi_verdicts_adresse')->insert([
        'workspace_id' => $t->ws, 'empreinte_adresse' => ListeSuppression::empreinte($email),
        'verdict' => 'valide', 'verifie_le' => $t->lundi->modify('-2 days')->format('c'), 'source' => 'test',
    ]);

    return [$e, $c];
}

function seqInscrire(object $t, string $sequence, int $contact): string
{
    return (new Inscriptions(new LecteurFicheDb))->inscrire($t->ws, $sequence, $contact, $t->maintenant);
}

/** Depuis P2-B la base refuse deux inscriptions ACTIVES pour une même adresse : la seconde est créée TERMINÉE (copie de la première). */
function seqInscrireTerminee(string $modele, string $sequence): string
{
    $id = (string) Str::uuid();
    DB::table('envoi_inscriptions')->insert(['id' => $id, 'sequence_id' => $sequence, 'statut' => 'terminee'] + (array) DB::table('envoi_inscriptions')->where('id', $modele)->first());

    return $id;
}

function seqMessages(string $inscription): array
{
    return DB::table('envoi_messages')->where('inscription_id', $inscription)->orderBy('etape')->get()->all();
}

test('nominal : étape 1 envoyée, puis relances 2 et 3 dans le MÊME fil (In-Reply-To / References)', function () {
    $sid = seqSequence($this);
    [, $contact] = seqFiche($this, 'a@zz-client.example.invalid');
    $ins = seqInscrire($this, $sid, $contact);

    expect(($this->seq)()->executer($this->ws, $this->maintenant))->toBe([Sequenceur::ENVOYE => 1]);
    $m1 = seqMessages($ins)[0]->message_id;
    expect($this->composeur->vues[0]->inReplyTo)->toBeNull();

    $this->maintenant = $this->lundi->modify('+2 days'); // mercredi 10h : 2 jours ouvrés plus tard
    expect(($this->seq)()->executer($this->ws, $this->maintenant))->toBe([Sequenceur::ENVOYE => 1]);
    expect($this->composeur->vues[1]->inReplyTo)->toBe($m1)
        ->and($this->composeur->vues[1]->references)->toBe([$m1])
        ->and($this->composeur->vues[1]->sujet)->toBe('Re: Sujet v1 étape 2');

    $this->maintenant = $this->lundi->modify('+7 days'); // lundi suivant : 3 jours ouvrés après mercredi
    expect(($this->seq)()->executer($this->ws, $this->maintenant))->toBe([Sequenceur::ENVOYE => 1]);
    $m2 = seqMessages($ins)[1]->message_id;
    expect($this->composeur->vues[2]->inReplyTo)->toBe($m2) // la relance répond au message PRÉCÉDENT (étape 2)
        ->and($this->composeur->vues[2]->references)->toBe([$m1, $m2]) // References : tout le fil, dans l'ordre
        ->and(seqMessages($ins)[2]->in_reply_to)->toBe($m2)
        ->and(DB::table('envoi_inscriptions')->where('id', $ins)->value('statut'))->toBe('terminee')
        ->and(count(seqMessages($ins)))->toBe(3);
});

test('version FIGÉE : modifier la séquence après l\'inscription ne change pas le message', function () {
    $sid = seqSequence($this, 1);
    [, $contact] = seqFiche($this, 'b@zz-client.example.invalid');
    $ins = seqInscrire($this, $sid, $contact);
    DB::table('envoi_sequence_etapes')->where('sequence_id', $sid)->update(['sujet' => 'Sujet v2', 'corps' => 'Corps v2']);

    ($this->seq)()->executer($this->ws, $this->maintenant);
    expect($this->composeur->vues[0]->sujet)->toBe('Sujet v1 étape 1')
        ->and($this->composeur->vues[0]->corps)->toBe('Corps v1 étape 1');
    expect(fn () => DB::table('envoi_inscriptions')->where('id', $ins)->update(['version_figee' => '{}']))->toThrow(QueryException::class);
});

test('hors fenêtre / week-end / férié : rien n\'est envoyé, l\'échéance est reportée au prochain créneau', function () {
    $sid = seqSequence($this, 1);
    [, $contact] = seqFiche($this, 'c@zz-client.example.invalid');
    $ins = seqInscrire($this, $sid, $contact);
    DB::table('envoi_inscriptions')->where('id', $ins)->update(['prochaine_echeance' => '2026-11-01 00:00:00+01']);

    foreach (['2026-11-16 08:59', '2026-11-16 17:00', '2026-11-11 10:00' /* 11 novembre */, '2026-11-22 10:00' /* dimanche */] as $quand) {
        $this->maintenant = new DateTimeImmutable($quand, new DateTimeZone('Europe/Paris'));
        DB::table('envoi_inscriptions')->where('id', $ins)->update(['prochaine_echeance' => '2026-11-01 00:00:00+01']);
        expect(($this->seq)()->traiter($this->ws, $ins, $this->maintenant))->toBe(Sequenceur::HORS_FENETRE);
    }
    expect($this->faux->appels)->toBe(0)->and(seqMessages($ins))->toBe([]);

    $this->maintenant = new DateTimeImmutable('2026-11-17 09:00', new DateTimeZone('Europe/Paris'));
    DB::table('envoi_inscriptions')->where('id', $ins)->update(['prochaine_echeance' => $this->maintenant->format('c')]);
    expect(($this->seq)()->traiter($this->ws, $ins, $this->maintenant))->toBe(Sequenceur::ENVOYE);
});

test('arrêt automatique : réponse, STOP, opposition, rebond dur', function (string $evenement) {
    $sid = seqSequence($this);
    [, $contact] = seqFiche($this, "x-{$evenement}@zz-client.example.invalid");
    $ins = seqInscrire($this, $sid, $contact);
    ($this->seq)()->executer($this->ws, $this->maintenant);

    (new Inscriptions(new LecteurFicheDb))->evenement($this->ws, $ins, $evenement, $this->maintenant);
    $this->maintenant = $this->lundi->modify('+2 days');
    expect(($this->seq)()->executer($this->ws, $this->maintenant))->toBe([])
        ->and(DB::table('envoi_inscriptions')->where('id', $ins)->value('motif_arret'))->toBe($evenement)
        ->and(count(seqMessages($ins)))->toBe(1);
})->with(Evenement::TOUS);

test('arrêt par ENTREPRISE : une réponse arrête les autres personnes, même inscrites après', function () {
    $sid = seqSequence($this);
    [$ent, $c1] = seqFiche($this, 'p1@zz-client.example.invalid');
    [, $c2] = seqFiche($this, 'p2@zz-client.example.invalid', $ent);
    [, $c3] = seqFiche($this, 'p3@zz-client.example.invalid', $ent);
    [$autreEnt, $cAutre] = seqFiche($this, 'q1@zz-client.example.invalid');
    $i1 = seqInscrire($this, $sid, $c1);
    $i2 = seqInscrire($this, $sid, $c2);
    $iAutre = seqInscrire($this, $sid, $cAutre);

    (new Inscriptions(new LecteurFicheDb))->evenement($this->ws, $i1, Evenement::REPONSE, $this->maintenant);
    expect(DB::table('envoi_inscriptions')->where('id', $i2)->value('motif_arret'))->toBe(Evenement::MOTIF_ENTREPRISE);

    $i3 = seqInscrire($this, $sid, $c3); // inscrite APRÈS la réponse : arrêtée au moment d'envoyer
    $bilan = ($this->seq)()->executer($this->ws, $this->maintenant);
    ksort($bilan); // l'ordre de traitement n'est pas garanti : on compare le bilan, pas la séquence
    expect($bilan)->toBe([Sequenceur::ARRETEE => 1, Sequenceur::ENVOYE => 1])
        ->and(seqMessages($i2))->toBe([])->and(seqMessages($i3))->toBe([])
        ->and(count(seqMessages($iAutre)))->toBe(1); // l'autre entreprise n'est pas touchée
});

test('l\'opposition arrête aussi l\'entreprise ; un STOP ou un rebond dur ne touche que la personne', function () {
    $sid = seqSequence($this);
    [$ent, $c1] = seqFiche($this, 'o1@zz-client.example.invalid');
    [, $c2] = seqFiche($this, 'o2@zz-client.example.invalid', $ent);
    [, $c3] = seqFiche($this, 'o3@zz-client.example.invalid', $ent);
    $i1 = seqInscrire($this, $sid, $c1);
    $i2 = seqInscrire($this, $sid, $c2);
    $i3 = seqInscrire($this, $sid, $c3);
    $api = new Inscriptions(new LecteurFicheDb);

    $api->evenement($this->ws, $i1, Evenement::STOP, $this->maintenant);
    $api->evenement($this->ws, $i2, Evenement::REBOND_DUR, $this->maintenant);
    expect(DB::table('envoi_inscriptions')->where('id', $i3)->value('statut'))->toBe('active');

    $api->evenement($this->ws, $i3, Evenement::OPPOSITION, $this->maintenant);
    expect(DB::table('envoi_inscriptions')->whereIn('id', [$i1, $i2, $i3])->pluck('statut')->unique()->all())->toBe(['arretee']);
});

test('la porte EnvoiAutorise s\'applique : verdict d\'adresse INVALIDE => refus et arrêt, rien envoyé', function () {
    $sid = seqSequence($this, 1);
    [, $contact] = seqFiche($this, 'g@zz-client.example.invalid');
    DB::table('envoi_verdicts_adresse')->where('workspace_id', $this->ws)->update(['verdict' => 'invalide']);
    $ins = seqInscrire($this, $sid, $contact);

    expect(($this->seq)()->executer($this->ws, $this->maintenant))->toBe([Sequenceur::REFUSE => 1])
        ->and($this->faux->appels)->toBe(0)
        ->and(seqMessages($ins)[0]->statut)->toBe('refuse')
        ->and(seqMessages($ins)[0]->refus)->toBe('verdict_adresse_absent_ou_perime');
});

test('la fiche est lue EN BASE : pays étranger en base => refus, même si rien d\'autre ne le dit', function () {
    $sid = seqSequence($this, 1);
    [$ent, $contact] = seqFiche($this, 'h@zz-client.example.invalid');
    DB::table('companies')->where('id', $ent)->update(['country_code' => 'DE']);
    $ins = seqInscrire($this, $sid, $contact);

    ($this->seq)()->executer($this->ws, $this->maintenant);
    expect(seqMessages($ins)[0]->refus)->toBe('pays_hors_france')->and($this->faux->appels)->toBe(0);
});

test('envoi réel éteint ou plafond atteint : message « reporté », rien n\'est perdu, reprise le lendemain ouvré', function () {
    $sid = seqSequence($this, 1);
    [, $contact] = seqFiche($this, 'r@zz-client.example.invalid');
    $ins = seqInscrire($this, $sid, $contact);
    $eteint = new Sequenceur(
        new PasserelleLocale($this->faux, new DepotSocleDb, false, 300, fn () => $this->maintenant, $this->ws, 300, fn () => WorkspaceContext::current()),
        new LecteurFicheDb,
        $this->composeur,
        new ParametresExpedition(SEQ_DOMAINE, 'from@' . SEQ_DOMAINE, 'ZZ Expediteur SAS'),
    );

    expect($eteint->traiter($this->ws, $ins, $this->maintenant))->toBe(Sequenceur::REPORTE)
        ->and($this->faux->appels)->toBe(0)
        ->and(seqMessages($ins)[0]->statut)->toBe('reporte');

    $this->maintenant = $this->lundi->modify('+1 day');
    expect(($this->seq)()->executer($this->ws, $this->maintenant))->toBe([Sequenceur::ENVOYE => 1])
        ->and(count(seqMessages($ins)))->toBe(1); // la même ligne est reprise : jamais deux lignes
});

test('unicité (inscription, étape) en base : un doublon direct est refusé par Postgres', function () {
    $sid = seqSequence($this, 1);
    [, $contact] = seqFiche($this, 'u@zz-client.example.invalid');
    $ins = seqInscrire($this, $sid, $contact);
    $ligne = ['workspace_id' => $this->ws, 'inscription_id' => $ins, 'etape' => 1, 'statut' => 'reserve', 'message_id' => '<a@x>'];
    DB::table('envoi_messages')->insert($ligne);
    expect(fn () => DB::table('envoi_messages')->insert($ligne))->toThrow(QueryException::class);
});

test('une séquence compte de 1 à 3 étapes (la quatrième est refusée en base)', function () {
    $sid = seqSequence($this, 3);
    expect(fn () => DB::table('envoi_sequence_etapes')->insert([
        'workspace_id' => $this->ws, 'sequence_id' => $sid, 'rang' => 4, 'delai_jours_ouvres' => 1, 'sujet' => 's', 'corps' => 'c',
    ]))->toThrow(QueryException::class);
});

test('aucune adresse en clair dans les tables du séquenceur, aucune mesure d\'ouverture', function () {
    foreach (['envoi_sequences', 'envoi_sequence_etapes', 'envoi_inscriptions', 'envoi_messages'] as $table) {
        $colonnes = DB::table('information_schema.columns')->where('table_name', $table)->pluck('column_name')->all();
        expect(array_intersect($colonnes, ['email', 'adresse', 'destinataire', 'ouvert', 'ouvert_le', 'ouvertures', 'pixel']))->toBe([]);
    }
});

/* ───────── Audit 07/11 : la fiche transmise à la porte est COMPLÈTE ───────── */

test('fiche complète : non diffusible, fermée, entrepreneur individuel, OSM, personnelle => refus avec le bon motif', function (array $entreprise, array $contact, string $motif) {
    $sid = seqSequence($this, 1);
    [, $c] = seqFicheAvec($this, 'k-' . $motif . '@zz-client.example.invalid', $entreprise, $contact);
    $ins = seqInscrire($this, $sid, $c);

    expect(($this->seq)()->executer($this->ws, $this->maintenant))->toBe([Sequenceur::REFUSE => 1])
        ->and(seqMessages($ins)[0]->refus)->toBe($motif)
        ->and($this->faux->appels)->toBe(0);
})->with([
    'non diffusible' => [['insee_non_diffusible_le' => '2026-10-01 00:00:00+02'], [], 'non_diffusible'],
    'entreprise fermée' => [['insee_ferme_le' => '2026-10-01 00:00:00+02'], [], 'entreprise_fermee'],
    'entrepreneur individuel' => [['legal_form' => '1000'], [], 'entreprise_individuelle'],
    'source OSM' => [['metadata' => json_encode(['email_source' => 'osm'])], [], 'source_osm'],
    'personnelle' => [[], ['metadata' => json_encode(['email_nature' => 'perso'])], 'personnelle'],
]);

test('fiche complète : site deviné non vérifié (adresse du domaine du site) => site_non_verifie', function () {
    $sid = seqSequence($this, 1);
    [, $c] = seqFicheAvec($this, 'k@zz-site.example.invalid', [
        'website' => 'https://zz-site.example.invalid', 'website_method' => 'guess:test',
    ], ['discovery_source' => 'site']);
    $ins = seqInscrire($this, $sid, $c);

    ($this->seq)()->executer($this->ws, $this->maintenant);
    expect(seqMessages($ins)[0]->refus)->toBe('site_non_verifie')->and($this->faux->appels)->toBe(0);
});

test('« une occurrence suffit » : la même adresse sur une AUTRE fiche non diffusible refuse l\'envoi', function () {
    $sid = seqSequence($this, 1);
    [, $c] = seqFicheAvec($this, 'meme@zz-client.example.invalid');
    seqFicheAvec($this, 'meme@zz-client.example.invalid', ['insee_non_diffusible_le' => '2026-10-01 00:00:00+02']);
    $ins = seqInscrire($this, $sid, $c);

    ($this->seq)()->executer($this->ws, $this->maintenant);
    expect(seqMessages($ins)[0]->refus)->toBe('non_diffusible')->and($this->faux->appels)->toBe(0);
});

test('GardePresse : une personne de la presse, ou une fiche de presse, ne reçoit jamais de séquence', function () {
    $sid = seqSequence($this, 1);
    [, $c] = seqFicheAvec($this, 'journaliste@zz-client.example.invalid', [], ['external_ref' => 'journaliste:42']);
    $ins = seqInscrire($this, $sid, $c);
    ($this->seq)()->executer($this->ws, $this->maintenant);
    expect(seqMessages($ins)[0]->refus)->toBe('contact_presse');

    [$ent, $c2] = seqFicheAvec($this, 'redaction@zz-client.example.invalid');
    F::lier($this->ws, $ent, F::tag($this->ws, FichesProtegees::TAG_PRESSE));
    $ins2 = seqInscrire($this, $sid, $c2);
    ($this->seq)()->executer($this->ws, $this->maintenant);
    expect(seqMessages($ins2)[0]->refus)->toBe('contact_presse')->and($this->faux->appels)->toBe(0);
});

test('GardeConsoleClient : une adresse portée par un client de la console ne reçoit jamais de séquence', function () {
    $sid = seqSequence($this, 1);
    [, $c] = seqFicheAvec($this, 'client@zz-client.example.invalid');
    seqFicheAvec($this, 'client@zz-client.example.invalid', [], ['discovery_source' => 'console']);
    $ins = seqInscrire($this, $sid, $c);

    ($this->seq)()->executer($this->ws, $this->maintenant);
    expect(seqMessages($ins)[0]->refus)->toBe('fiche_console')->and($this->faux->appels)->toBe(0);
});

/* ───────── Audit 07/11 : article 14 RGPD, au niveau du CONTACT ───────── */

test('article 14 : un contact ajouté SANS information alors que l\'entreprise a été informée attend après 30 jours', function () {
    $sid = seqSequence($this, 1);
    // L'entreprise a été informée il y a 3 jours ; le contact a été collecté il y a 40 jours et n'a jamais reçu l'information.
    [, $c] = seqFicheAvec($this, 'art14@zz-client.example.invalid', [], [
        'created_at' => $this->lundi->modify('-40 days')->format('c'), 'first_info_at' => null,
    ]);
    $ins = seqInscrire($this, $sid, $c);

    expect(($this->seq)()->executer($this->ws, $this->maintenant))->toBe([Sequenceur::REPORTE => 1])
        ->and(seqMessages($ins)[0]->refus)->toBe('art14_information_non_donnee_j30')->and($this->faux->appels)->toBe(0)
        ->and(DB::table('envoi_inscriptions')->where('id', $ins)->first(['statut', 'reports']))->toEqual((object) ['statut' => 'active', 'reports' => 0]);
});

test('article 14 : la date de collecte est celle du CONTACT (et non de l\'entreprise) ; contact informé = accepté', function () {
    $sid = seqSequence($this, 1);
    // Entreprise ancienne (non informée, créée il y a 90 jours) mais contact récent (hier) : dans le délai.
    [, $recent] = seqFicheAvec(
        $this,
        'recent@zz-client.example.invalid',
        ['first_info_at' => null, 'created_at' => $this->lundi->modify('-90 days')->format('c')],
        ['created_at' => $this->lundi->modify('-1 day')->format('c'), 'first_info_at' => null],
    );
    // Contact collecté il y a 40 jours MAIS informé il y a 35 jours : accepté.
    [, $informe] = seqFicheAvec(
        $this,
        'informe@zz-client.example.invalid',
        ['first_info_at' => null],
        ['created_at' => $this->lundi->modify('-40 days')->format('c'), 'first_info_at' => $this->lundi->modify('-35 days')->format('c')],
    );
    $i1 = seqInscrire($this, $sid, $recent);
    $i2 = seqInscrire($this, $sid, $informe);

    expect(($this->seq)()->executer($this->ws, $this->maintenant))->toBe([Sequenceur::ENVOYE => 2])
        ->and(seqMessages($i1)[0]->statut)->toBe('envoye')->and(seqMessages($i2)[0]->statut)->toBe('envoye');
});

/* ───────── Audit 07/11 : STOP / opposition / rebond dur valent pour l'ADRESSE ───────── */

test('un contact inscrit aux séquences A et B qui répond STOP sur A ne reçoit plus rien de B', function (string $evenement) {
    $a = seqSequence($this, 3);
    $b = seqSequence($this, 3);
    [, $c] = seqFiche($this, "ab-{$evenement}@zz-client.example.invalid");
    $insA = seqInscrire($this, $a, $c);
    $insB = seqInscrireTerminee($insA, $b); // P2-B : une seule active par adresse

    (new Inscriptions(new LecteurFicheDb))->evenement($this->ws, $insA, $evenement, $this->maintenant);
    expect(($this->seq)()->executer($this->ws, $this->maintenant))->toBe([])
        ->and(seqMessages($insA))->toBe([])->and(seqMessages($insB))->toBe([])
        ->and($this->faux->appels)->toBe(0)
        ->and(DB::table('envoi_inscriptions')->where('id', $insA)->value('statut'))->toBe('arretee')
        ->and(DB::table('envoi_inscriptions')->where('id', $insB)->value('statut'))->toBe('terminee');
})->with([Evenement::STOP, Evenement::OPPOSITION, Evenement::REBOND_DUR]);

test('P2-B : STOP, opposition ou rebond dur sur A => une inscription B de la MÊME adresse créée ensuite ne reçoit rien', function (string $evenement) {
    $a = seqSequence($this, 3);
    $b = seqSequence($this, 3);
    [, $c] = seqFiche($this, "ab2-{$evenement}@zz-client.example.invalid");
    $insA = seqInscrire($this, $a, $c);
    (new Inscriptions(new LecteurFicheDb))->evenement($this->ws, $insA, $evenement, $this->maintenant);
    $insB = seqInscrire($this, $b, $c); // permise par l'index : A n'est plus active

    expect($insB)->not->toBe('')
        ->and(($this->seq)()->executer($this->ws, $this->maintenant))->not->toHaveKey(Sequenceur::ENVOYE)
        ->and(seqMessages($insB))->toBe([])->and($this->faux->appels)->toBe(0)
        ->and(DB::table('envoi_inscriptions')->where('id', $insB)->value('statut'))->toBe('arretee');
})->with([Evenement::STOP, Evenement::OPPOSITION, Evenement::REBOND_DUR]);

test('STOP : refusé aussi pour une inscription créée APRÈS le STOP (sans passer par evenement()) — filet dans traiter()', function () {
    $a = seqSequence($this, 1);
    $b = seqSequence($this, 1);
    [, $c] = seqFiche($this, 'apres@zz-client.example.invalid');
    $insA = seqInscrire($this, $a, $c);
    (new Inscriptions(new LecteurFicheDb))->evenement($this->ws, $insA, Evenement::STOP, $this->maintenant);
    $insB = seqInscrire($this, $b, $c); // inscrite après le STOP

    expect(($this->seq)()->traiter($this->ws, $insB, $this->maintenant))->toBe(Sequenceur::ARRETEE)
        ->and($this->faux->appels)->toBe(0)->and(seqMessages($insB))->toBe([]);
});

test('une réponse arrête, par l\'entreprise, les autres séquences d\'une autre personne de la même entreprise', function () {
    $a = seqSequence($this, 1);
    $b = seqSequence($this, 1);
    [$e, $c] = seqFiche($this, 'rep@zz-client.example.invalid');
    [, $c2] = seqFiche($this, 'rep2@zz-client.example.invalid', $e); // autre personne, même entreprise (une seule active par adresse, P2-B)
    $insA = seqInscrire($this, $a, $c);
    $insB = seqInscrire($this, $b, $c2);
    (new Inscriptions(new LecteurFicheDb))->evenement($this->ws, $insA, Evenement::REPONSE, $this->maintenant);

    expect(DB::table('envoi_inscriptions')->where('id', $insB)->value('motif_arret'))->toBe(Evenement::MOTIF_ENTREPRISE);
});

/* ───────── Audit 07/11 : refus passagers = report, jamais arrêt ───────── */

test('DNS non vérifié ce jour : le message est REPORTÉ (inscription active), pas arrêté ; repris quand le DNS est vérifié', function () {
    $sid = seqSequence($this, 1);
    [, $c] = seqFiche($this, 'dns@zz-client.example.invalid');
    $ins = seqInscrire($this, $sid, $c);
    $seq = ($this->seq)();
    DB::table('envoi_domaines')->where('workspace_id', $this->ws)->update(['dmarc_verifie_le' => $this->maintenant->modify('-1 day')->format('c')]);

    expect($seq->traiter($this->ws, $ins, $this->maintenant))->toBe(Sequenceur::REPORTE)
        ->and(DB::table('envoi_inscriptions')->where('id', $ins)->value('statut'))->toBe('active')
        ->and(seqMessages($ins)[0]->statut)->toBe('reporte')
        ->and(seqMessages($ins)[0]->refus)->toBe('domaine_envoi_dns_non_verifie_ce_jour')
        ->and($this->faux->appels)->toBe(0);

    $this->maintenant = $this->lundi->modify('+1 day');
    expect(($this->seq)()->executer($this->ws, $this->maintenant))->toBe([Sequenceur::ENVOYE => 1])
        ->and(count(seqMessages($ins)))->toBe(1);
});

test('verdict d\'adresse PÉRIMÉ : reporté (le verdict peut être renouvelé) ; verdict INVALIDE : arrêté pour de bon', function () {
    $sid = seqSequence($this, 1);
    [, $c1] = seqFiche($this, 'perime@zz-client.example.invalid');
    [, $c2] = seqFiche($this, 'invalide@zz-client.example.invalid');
    DB::table('envoi_verdicts_adresse')->where('empreinte_adresse', ListeSuppression::empreinte('perime@zz-client.example.invalid'))
        ->update(['verifie_le' => $this->lundi->modify('-45 days')->format('c')]);
    DB::table('envoi_verdicts_adresse')->where('empreinte_adresse', ListeSuppression::empreinte('invalide@zz-client.example.invalid'))
        ->update(['verdict' => 'invalide']);
    $i1 = seqInscrire($this, $sid, $c1);
    $i2 = seqInscrire($this, $sid, $c2);
    $seq = ($this->seq)();

    expect($seq->traiter($this->ws, $i1, $this->maintenant))->toBe(Sequenceur::REPORTE)
        ->and(DB::table('envoi_inscriptions')->where('id', $i1)->value('statut'))->toBe('active')
        ->and($seq->traiter($this->ws, $i2, $this->maintenant))->toBe(Sequenceur::REFUSE)
        ->and(DB::table('envoi_inscriptions')->where('id', $i2)->value('statut'))->toBe('arretee');
});

/* ───────── Audit 07/11 : intégrité référentielle composite ───────── */

test('clé étrangère composite (workspace_id, inscription_id) : un message ne peut pas pointer l\'inscription d\'un autre espace', function () {
    $fk = DB::select("SELECT pg_get_constraintdef(oid) AS def FROM pg_constraint WHERE conrelid = 'envoi_messages'::regclass AND contype = 'f'");
    $defs = array_map(fn ($r): string => (string) $r->def, $fk);
    expect(implode(' | ', $defs))->toContain('FOREIGN KEY (workspace_id, inscription_id) REFERENCES envoi_inscriptions(workspace_id, id)');

    $autre = F::espace('zz-envoi-l1-autre');
    $sid = seqSequence($this, 1);
    [, $c] = seqFiche($this, 'fk@zz-client.example.invalid');
    $ins = seqInscrire($this, $sid, $c);
    expect(fn () => DB::table('envoi_messages')->insert([
        'workspace_id' => $autre, 'inscription_id' => $ins, 'etape' => 1, 'statut' => 'reserve', 'message_id' => '<fk@x>',
    ]))->toThrow(QueryException::class);
});

/* ───────── Relecture d'exactitude (B1, B2, I2–I5) ───────── */

/** Un séquenceur sur mesure : composeur, entité expéditrice et chauffe au choix (DNS daté de « maintenant »). */
function seqSurMesure(object $t, ?ComposeurSequence $composeur = null, string $entite = 'ZZ Expediteur SAS', ?GardeChauffe $chauffe = null): Sequenceur
{
    DB::table('envoi_domaines')->where('workspace_id', $t->ws)->update([
        'dmarc_verifie_le' => $t->maintenant->format('c'), 'spf_verifie_le' => $t->maintenant->format('c'), 'dkim_verifie_le' => $t->maintenant->format('c'),
    ]);

    return new Sequenceur(
        new PasserelleLocale($t->faux, new DepotSocleDb, true, 300, fn () => $t->maintenant, $t->ws, 300, fn () => WorkspaceContext::current(), $chauffe),
        new LecteurFicheDb,
        $composeur ?? $t->composeur,
        new ParametresExpedition(SEQ_DOMAINE, 'from@' . SEQ_DOMAINE, $entite),
    );
}

function seqEtat(string $ins): object
{
    return DB::table('envoi_inscriptions')->where('id', $ins)->first();
}

test('B1 : CHAQUE code de refus de la porte est classé « reporter » ou « arrêter » (un code ajouté sans classement fait échouer ce test)', function () {
    $codes = [];
    foreach ([EnvoiAutorise::class, EligibiliteAdresse::class] as $classe) {
        foreach ((new ReflectionClass($classe))->getConstants() as $nom => $valeur) {
            if (is_string($valeur) && ! in_array($nom, ['FUSEAU'], true) && ! str_starts_with($nom, 'AGE_') && ! str_starts_with($nom, 'ART14_ALERTE') && ! str_ends_with($nom, '_JOURS')) {
                $codes[$nom] = $valeur;
            }
        }
    }
    expect($codes)->not->toBeEmpty();
    $classes = array_merge(RefusSequenceur::TEMPORAIRES, RefusSequenceur::DEFINITIFS);
    foreach ($codes as $nom => $valeur) {
        expect(in_array($valeur, $classes, true))->toBeTrue("Le refus {$nom} ({$valeur}) n'est classé ni temporaire ni définitif.");
    }
    expect(array_intersect(RefusSequenceur::TEMPORAIRES, RefusSequenceur::DEFINITIFS))->toBe([]);
});

test('B1 : refus TEMPORAIRE ou réglage d\'espace => REPORTÉ (inscription active, échéance repoussée, journalisé), repris dès que la cause disparaît', function (string $code) {
    $sid = seqSequence($this, 1);
    [, $c] = seqFiche($this, "tmp-{$code}@zz-client.example.invalid");
    $ins = seqInscrire($this, $sid, $c);
    $entite = 'ZZ Expediteur SAS';
    $leve = function () {};
    switch ($code) {
        case 'domaine_envoi_sur_liste_noire':
            DB::table('envoi_domaines')->where('workspace_id', $this->ws)->update(['liste_noire' => true]);
            $leve = fn () => DB::table('envoi_domaines')->where('workspace_id', $this->ws)->update(['liste_noire' => false]);
            break;
        case 'ip_envoi_sur_liste_noire':
            config(['envoi.listes_noires.ips' => ['203.0.113.5@' . $this->ws]]);
            $r = new Ressource($this->ws, Ressource::IP, '203.0.113.5');
            (new DepotControlesDb)->enregistrer($r, StatutListe::Liste, 'zen.spamhaus.org', '127.0.0.4', true, new DateTimeImmutable);
            $leve = fn () => config(['envoi.listes_noires.ips' => []]);
            break;
        case 'domaine_envoi_trop_jeune':
            DB::table('envoi_domaines')->where('workspace_id', $this->ws)->update(['achete_le' => $this->lundi->modify('-5 days')->format('Y-m-d')]);
            $leve = fn () => DB::table('envoi_domaines')->where('workspace_id', $this->ws)->update(['achete_le' => '2026-01-01']);
            break;
        case 'domaine_envoi_inconnu':
            DB::table('envoi_domaines')->where('workspace_id', $this->ws)->update(['nom' => 'zz-autre.example.invalid']);
            $leve = fn () => DB::table('envoi_domaines')->where('workspace_id', $this->ws)->update(['nom' => SEQ_DOMAINE]);
            break;
        case 'entite_legale_expeditrice_absente':
            $entite = '';
            break;
        case 'segment_ferme':
            FonctionsEspace::regler($this->ws, 'federations', false);
            $leve = fn () => FonctionsEspace::regler($this->ws, 'federations', true);
            break;
    }

    expect(seqSurMesure($this, null, $entite)->traiter($this->ws, $ins, $this->maintenant))->toBe(Sequenceur::REPORTE)
        ->and(seqEtat($ins)->statut)->toBe('active')
        ->and(seqEtat($ins)->motif_arret)->toBeNull()
        ->and((new DateTimeImmutable(seqEtat($ins)->prochaine_echeance))->getTimestamp())->toBeGreaterThan($this->maintenant->getTimestamp())
        ->and(seqMessages($ins)[0]->statut)->toBe('reporte')
        ->and(seqMessages($ins)[0]->refus)->toBe($code)
        ->and($this->faux->appels)->toBe(0);

    $leve();
    $this->maintenant = $this->lundi->modify('+1 day');
    expect(seqSurMesure($this)->executer($this->ws, $this->maintenant))->toBe([Sequenceur::ENVOYE => 1])
        ->and(count(seqMessages($ins)))->toBe(1);
})->with([
    'domaine sur liste noire' => 'domaine_envoi_sur_liste_noire',
    'IP sur liste noire (K13)' => 'ip_envoi_sur_liste_noire',
    'domaine trop jeune' => 'domaine_envoi_trop_jeune',
    'domaine inconnu' => 'domaine_envoi_inconnu',
    'entité expéditrice absente' => 'entite_legale_expeditrice_absente',
    'segment fermé' => 'segment_ferme',
]);

test('B1 : refus DÉFINITIF lié à la personne (opposition / liste de suppression) => inscription ARRÊTÉE pour de bon', function () {
    $sid = seqSequence($this, 1);
    [, $c] = seqFiche($this, 'def@zz-client.example.invalid');
    ListeSuppression::inscrire('def@zz-client.example.invalid', 'complaint', 'zz-test');
    $ins = seqInscrire($this, $sid, $c);

    expect(($this->seq)()->traiter($this->ws, $ins, $this->maintenant))->toBe(Sequenceur::REFUSE)
        ->and(seqEtat($ins)->statut)->toBe('arretee')
        ->and(seqEtat($ins)->motif_arret)->toBe('garde:opposition')
        ->and($this->faux->appels)->toBe(0);
});

test('B2 : une réponse reçue APRÈS la dernière étape (inscription « terminée ») arrête quand même le collègue inscrit à une autre séquence', function () {
    $a = seqSequence($this, 1);
    $b = seqSequence($this, 1);
    [$ent, $c1] = seqFiche($this, 'fin1@zz-client.example.invalid');
    [, $c2] = seqFiche($this, 'fin2@zz-client.example.invalid', $ent);
    $insA = seqInscrire($this, $a, $c1);
    expect(($this->seq)()->executer($this->ws, $this->maintenant))->toBe([Sequenceur::ENVOYE => 1])
        ->and(seqEtat($insA)->statut)->toBe('terminee');

    (new Inscriptions(new LecteurFicheDb))->evenement($this->ws, $insA, Evenement::REPONSE, $this->maintenant);
    expect(seqEtat($insA)->statut)->toBe('terminee'); // le statut ne change pas : la trace est ailleurs

    $insB = seqInscrire($this, $b, $c2);
    expect(($this->seq)()->traiter($this->ws, $insB, $this->maintenant))->toBe(Sequenceur::ARRETEE)
        ->and(seqMessages($insB))->toBe([])
        ->and($this->faux->appels)->toBe(1); // seul le premier message est parti
});

test('B2 : un STOP reçu après la dernière étape vaut pour l\'adresse : une autre séquence de la même personne ne part pas', function () {
    $a = seqSequence($this, 1);
    $b = seqSequence($this, 1);
    [, $c] = seqFiche($this, 'stopfin@zz-client.example.invalid');
    $insA = seqInscrire($this, $a, $c);
    ($this->seq)()->executer($this->ws, $this->maintenant);
    (new Inscriptions(new LecteurFicheDb))->evenement($this->ws, $insA, Evenement::STOP, $this->maintenant);

    $insB = seqInscrire($this, $b, $c);
    expect(($this->seq)()->traiter($this->ws, $insB, $this->maintenant))->toBe(Sequenceur::ARRETEE)
        ->and($this->faux->appels)->toBe(1);
});

test('B2 : la trace d\'un événement est en AJOUT SEUL (aucune modification, aucun effacement)', function () {
    $a = seqSequence($this, 1);
    [, $c] = seqFiche($this, 'trace@zz-client.example.invalid');
    $insA = seqInscrire($this, $a, $c);
    (new Inscriptions(new LecteurFicheDb))->evenement($this->ws, $insA, Evenement::REPONSE, $this->maintenant);
    (new Inscriptions(new LecteurFicheDb))->evenement($this->ws, $insA, Evenement::REPONSE, $this->maintenant); // rejeu : pas de doublon

    expect(DB::table('envoi_inscriptions_evenements')->where('inscription_id', $insA)->count())->toBe(1);
    expect(fn () => DB::table('envoi_inscriptions_evenements')->where('inscription_id', $insA)->update(['evenement' => 'stop']))->toThrow(QueryException::class);
});

test('I2 : opposition par le canal RÉEL (liste de suppression) => le collègue de la même entreprise est ARRÊTÉ, rien ne part', function () {
    $sid = seqSequence($this, 1);
    [$ent, $c1] = seqFiche($this, 'opp1@zz-client.example.invalid');
    [, $c2] = seqFiche($this, 'opp2@zz-client.example.invalid', $ent);
    ListeSuppression::inscrire('opp1@zz-client.example.invalid', 'complaint', 'zz-test');
    $i1 = seqInscrire($this, $sid, $c1);
    $i2 = seqInscrire($this, $sid, $c2);
    $seq = ($this->seq)();

    expect($seq->traiter($this->ws, $i1, $this->maintenant))->toBe(Sequenceur::REFUSE)
        ->and($seq->traiter($this->ws, $i2, $this->maintenant))->toBe(Sequenceur::ARRETEE)
        ->and(seqEtat($i2)->motif_arret)->toBe(Evenement::MOTIF_ENTREPRISE)
        ->and($this->faux->appels)->toBe(0);
});

test('I3 : une fenêtre qui commence avant 8 h (7 h–17 h) est rognée à 8 h–19 h : à 7 h 30 rien ne part, l\'échéance est 8 h, et ça part à 8 h', function () {
    $sid = seqSequence($this, 1, 7, 17);
    [, $c] = seqFiche($this, 'tot@zz-client.example.invalid');
    $this->maintenant = new DateTimeImmutable('2026-11-16 07:30:00', new DateTimeZone('Europe/Paris'));
    $ins = seqInscrire($this, $sid, $c);
    DB::table('envoi_inscriptions')->where('id', $ins)->update(['prochaine_echeance' => '2026-11-16 07:00:00+01']);

    expect(($this->seq)()->traiter($this->ws, $ins, $this->maintenant))->toBe(Sequenceur::HORS_FENETRE)
        ->and((new DateTimeImmutable(seqEtat($ins)->prochaine_echeance))->setTimezone(new DateTimeZone('Europe/Paris'))->format('Y-m-d H:i'))->toBe('2026-11-16 08:00');

    $this->maintenant = new DateTimeImmutable('2026-11-16 08:00:00', new DateTimeZone('Europe/Paris'));
    expect(($this->seq)()->traiter($this->ws, $ins, $this->maintenant))->toBe(Sequenceur::ENVOYE);
});

test('I3 : une fenêtre qui finit après 19 h est rognée à 19 h ; une fenêtre entièrement hors 8–19 h est refusée', function () {
    $f = new FenetreHoraire(7, 22);
    expect($f->debut)->toBe(8)->and($f->fin)->toBe(19);
    expect(fn () => new FenetreHoraire(20, 23))->toThrow(InvalidArgumentException::class);
    expect(fn () => new FenetreHoraire(0, 7))->toThrow(InvalidArgumentException::class);
});

test('I4 : une inscription qui lève une exception (composeur refusé, SQL en échec) n\'interrompt pas les autres, est marquée en erreur avec compteur, puis alerte après 5 échecs', function (Closure $panne) {
    Log::spy();
    $sid = seqSequence($this, 1);
    [, $cMauvais] = seqFiche($this, 'mauvais@zz-client.example.invalid');
    [, $cBon] = seqFiche($this, 'bon@zz-client.example.invalid');
    $mauvais = seqInscrire($this, $sid, $cMauvais);
    $bon = seqInscrire($this, $sid, $cBon);
    DB::table('envoi_inscriptions')->where('id', $mauvais)->update(['prochaine_echeance' => $this->lundi->modify('-1 hour')->format('c')]); // première de file
    $composeur = new class($panne) implements ComposeurSequence
    {
        public function __construct(private Closure $panne) {}

        public function composer(DemandeComposition $d): string
        {
            if (str_starts_with($d->destinataire, 'mauvais@')) {
                ($this->panne)();
            }

            return "Message-ID: {$d->messageId}\r\n\r\n{$d->corps}";
        }
    };

    $bilan = seqSurMesure($this, $composeur)->executer($this->ws, $this->maintenant);
    expect($bilan)->toBe([Sequenceur::ERREUR => 1, Sequenceur::ENVOYE => 1])
        ->and(seqEtat($bon)->statut)->toBe('terminee')
        ->and(seqEtat($mauvais)->statut)->toBe('active')
        ->and((int) seqEtat($mauvais)->echecs)->toBe(1)
        ->and(seqEtat($mauvais)->derniere_erreur)->not->toBeNull()
        ->and((new DateTimeImmutable(seqEtat($mauvais)->prochaine_echeance))->getTimestamp())->toBeGreaterThan($this->maintenant->getTimestamp())
        ->and(seqMessages($mauvais))->toBe([]); // la réservation a été défaite avec la transaction : l'étape reste reprenable
    Log::shouldNotHaveReceived('critical');

    for ($i = 2; $i <= 5; $i++) {
        $this->maintenant = $this->maintenant->modify('+1 hour'); // reste dans la fenêtre du lundi
        DB::table('envoi_inscriptions')->where('id', $mauvais)->update(['prochaine_echeance' => $this->maintenant->modify('-1 hour')->format('c')]);
        seqSurMesure($this, $composeur)->executer($this->ws, $this->maintenant);
    }
    expect((int) seqEtat($mauvais)->echecs)->toBe(5);
    Log::shouldHaveReceived('critical')->once();
})->with([
    'message refusé (L2)' => [fn () => throw new MessageRefuse(['Adresse postale absente'])],
    'erreur SQL (transaction avortée)' => [fn () => DB::select('SELECT * FROM table_qui_nexiste_pas_zz')],
]);

test('I5 : boîte en pause ou quota de chauffe atteint (GardeChauffe réelle branchée) => inscription active et reportée, rien d\'envoyé', function (string $cas) {
    config(['envoi.cle_empreinte' => 'cle-de-test-seulement']);
    $garde = new GardeChauffe(app(DepotChauffe::class), app(DepotSocle::class), new ResolveurEnMemoire, null);
    $boite = (string) Str::uuid();
    DB::table('envoi_boites')->insert([
        'id' => $boite, 'workspace_id' => $this->ws, 'adresse' => 'from@' . SEQ_DOMAINE, 'hote' => 'smtp.example.test', 'port' => 587,
        'identifiants_chiffres' => 'chiffre-de-test',
    ]);
    if ($cas === 'pause') {
        app(DepotChauffe::class)->ouvrirPause($this->ws, DecisionFrein::REBONDS, null, $this->maintenant);
    } else {
        app(DepotChauffe::class)->incrementer($this->ws, $boite, $this->maintenant, 'autre', 'envoyes', 1000);
    }
    $sid = seqSequence($this, 1);
    [, $c] = seqFiche($this, "chauffe-{$cas}@zz-client.example.invalid");
    $ins = seqInscrire($this, $sid, $c);
    $passerelle = new PasserelleLocale($this->faux, new DepotSocleDb, true, 300, fn () => $this->maintenant, $this->ws, 300, fn () => WorkspaceContext::current(), $garde);
    $passerelle->sante(); // homme mort : un battement à l'heure courante
    $seq = seqSurMesure($this, null, 'ZZ Expediteur SAS', $garde);

    expect($seq->traiter($this->ws, $ins, $this->maintenant))->toBe(Sequenceur::REPORTE)
        ->and(seqEtat($ins)->statut)->toBe('active')
        ->and(seqMessages($ins)[0]->statut)->toBe('reporte')
        ->and($this->faux->appels)->toBe(0);
})->with(['pause', 'quota']);

test('mineur : le verrou de ligne est RÉELLEMENT demandé (SELECT … FOR UPDATE sur envoi_inscriptions) à chaque traitement', function () {
    $sid = seqSequence($this, 1);
    [, $c] = seqFiche($this, 'verrou@zz-client.example.invalid');
    $ins = seqInscrire($this, $sid, $c);
    $requetes = [];
    DB::listen(function ($q) use (&$requetes) {
        $requetes[] = strtolower($q->sql);
    });
    ($this->seq)()->traiter($this->ws, $ins, $this->maintenant);

    $verrous = array_filter($requetes, fn (string $sql): bool => str_contains($sql, 'from "envoi_inscriptions"') && str_contains($sql, 'for update'));
    expect($verrous)->not->toBeEmpty();
});

test('mineur : un délai de 0 jour ouvré n\'est autorisé qu\'à l\'étape 1 ; les relances (étapes 2 et 3) attendent au moins 1 jour ouvré', function () {
    $sid = seqSequence($this, 2);
    expect(fn () => DB::transaction(fn () => DB::table('envoi_sequence_etapes')->where('sequence_id', $sid)->where('rang', 2)->update(['delai_jours_ouvres' => 0])))->toThrow(QueryException::class);
    DB::table('envoi_sequence_etapes')->where('sequence_id', $sid)->where('rang', 1)->update(['delai_jours_ouvres' => 0]); // l'étape 1 : tout de suite
    expect(DB::table('envoi_sequence_etapes')->where('sequence_id', $sid)->where('rang', 1)->value('delai_jours_ouvres'))->toBe(0);
});

test('mineur : l\'échéance d\'une relance utilise l\'instant passé en paramètre, pas l\'horloge de la machine', function () {
    $source = file_get_contents(base_path('app/Envoi/Sequence/Sequenceur.php'));
    expect($source)->not->toContain('now()');
});

test('M2 : les reports pour refus PASSAGER ont un plafond ; au plafond l\'inscription est arrêtée, le message refusé, et une alerte critique est émise', function () {
    Log::spy();
    $sid = seqSequence($this, 1);
    [, $c] = seqFiche($this, 'plafond@zz-client.example.invalid');
    $ins = seqInscrire($this, $sid, $c);
    DB::table('envoi_domaines')->where('workspace_id', $this->ws)->update(['liste_noire' => true]); // refus passager permanent

    $plafond = Sequenceur::REPORTS_MAX;
    for ($i = 1; $i < $plafond; $i++) {
        $this->maintenant = $this->lundi->modify('+' . (7 * ($i - 1)) . ' days'); // un lundi à chaque tour
        expect(seqSurMesure($this)->traiter($this->ws, $ins, $this->maintenant))->toBe(Sequenceur::REPORTE);
        expect(seqEtat($ins)->statut)->toBe('active');
    }
    Log::shouldNotHaveReceived('critical');

    $this->maintenant = $this->lundi->modify('+' . (7 * ($plafond - 1)) . ' days');
    expect(seqSurMesure($this)->traiter($this->ws, $ins, $this->maintenant))->toBe(Sequenceur::REFUSE)
        ->and(seqEtat($ins)->statut)->toBe('arretee')
        ->and(seqEtat($ins)->motif_arret)->toBe(Sequenceur::MOTIF_REPORTS_EPUISES)
        ->and(seqMessages($ins)[0]->statut)->toBe('refuse')
        ->and($this->faux->appels)->toBe(0);
    Log::shouldHaveReceived('critical')->once();
});

test('M2 : un envoi réussi remet le compteur de reports à zéro', function () {
    $sid = seqSequence($this, 2);
    [, $c] = seqFiche($this, 'raz@zz-client.example.invalid');
    $ins = seqInscrire($this, $sid, $c);
    DB::table('envoi_domaines')->where('workspace_id', $this->ws)->update(['liste_noire' => true]);
    expect(seqSurMesure($this)->traiter($this->ws, $ins, $this->maintenant))->toBe(Sequenceur::REPORTE);
    expect((int) seqEtat($ins)->reports)->toBe(1);

    DB::table('envoi_domaines')->where('workspace_id', $this->ws)->update(['liste_noire' => false]);
    $this->maintenant = $this->lundi->modify('+1 day');
    expect(seqSurMesure($this)->traiter($this->ws, $ins, $this->maintenant))->toBe(Sequenceur::ENVOYE);
    expect((int) seqEtat($ins)->reports)->toBe(0);
});

test('M3 : la réservation d\'un message porte l\'instant PASSÉ en paramètre, pas le now() de la base', function () {
    $sid = seqSequence($this, 1);
    [, $c] = seqFiche($this, 'horloge@zz-client.example.invalid');
    $ins = seqInscrire($this, $sid, $c);
    DB::table('envoi_domaines')->where('workspace_id', $this->ws)->update(['liste_noire' => true]); // le message reste « reporte », cree_le intact

    seqSurMesure($this)->traiter($this->ws, $ins, $this->maintenant);

    $m = seqMessages($ins)[0];
    expect((new DateTimeImmutable($m->cree_le))->getTimestamp())->toBe($this->maintenant->getTimestamp());
    expect((new DateTimeImmutable($m->maj_le))->getTimestamp())->toBe($this->maintenant->getTimestamp());
});

test('M1 : evenement() verrouille les inscriptions de l\'adresse puis de l\'entreprise dans l\'ordre des identifiants (ORDER BY id)', function () {
    $sid = seqSequence($this, 1);
    [$e, $c1] = seqFiche($this, 'ordre1@zz-client.example.invalid');
    [, $c2] = seqFiche($this, 'ordre2@zz-client.example.invalid', $e);
    $i1 = seqInscrire($this, $sid, $c1);
    seqInscrire($this, $sid, $c2);
    $requetes = [];
    DB::listen(function ($q) use (&$requetes) {
        $requetes[] = strtolower($q->sql);
    });

    (new Inscriptions(new LecteurFicheDb))->evenement($this->ws, $i1, Evenement::OPPOSITION, $this->maintenant);

    $verrous = array_values(array_filter($requetes, fn (string $sql): bool => str_contains($sql, 'from "envoi_inscriptions"') && str_contains($sql, 'for update') && str_contains($sql, '"id" <>')));
    expect(count($verrous))->toBe(2);
    foreach ($verrous as $sql) {
        expect($sql)->toContain('order by "id"');
    }
});

// ---------------------------------------------------------------------------------------------------------------------
// L8-F14a (B1) — « réserver, injecter, conclure » côté séquenceur : l'appel au serveur est HORS transaction.
// ---------------------------------------------------------------------------------------------------------------------

/** Séquenceur derrière un serveur fourni par le test (DNS du jour posé par `$this->seq`). */
function seqAvecServeur(object $t, ServeurEnvoi $serveur): Sequenceur
{
    ($t->seq)(); // pose les contrôles DNS du jour
    $s = new Sequenceur($serveur, new LecteurFicheDb, $t->composeur, new ParametresExpedition(SEQ_DOMAINE, 'from@' . SEQ_DOMAINE, 'ZZ Expediteur SAS'));

    return $s;
}

test('B1 : l\'injection a lieu HORS de toute transaction du séquenceur ; la réservation est déjà validée ; l\'étape n\'avance qu\'UNE fois', function () {
    $base = DB::transactionLevel(); // RefreshDatabase tient déjà un niveau : on compare à CE niveau, pas à 0
    $sid = seqSequence($this);
    [, $contact] = seqFiche($this, 'b1@zz-client.example.invalid');
    $ins = seqInscrire($this, $sid, $contact);
    $vu = [];
    $seq = null;
    $espion = new ServeurEspion(function ($m, $s) use (&$vu, &$seq, $ins) {
        // Pendant l'appel : la réservation est LÀ (état « reserve »), et un second passage n'envoie rien (DEJA).
        $vu['message'] = DB::table('envoi_messages')->where('inscription_id', $ins)->where('etape', 1)->value('statut');
        $vu['second'] = $seq->traiter($this->ws, $ins, $this->maintenant);

        return ResultatInjection::accepte('id-b1');
    });
    $seq = seqAvecServeur($this, $espion);

    expect($seq->traiter($this->ws, $ins, $this->maintenant))->toBe(Sequenceur::ENVOYE);
    expect($espion->niveaux)->toBe([$base])  // ROUGE si l'injection est remise dans une DB::transaction (niveau $base + 1)
        ->and($espion->appels)->toBe(1)
        ->and($vu)->toBe(['message' => 'reserve', 'second' => Sequenceur::DEJA]);
    $etat = seqEtat($ins);
    expect((int) $etat->etape_courante)->toBe(2)                 // une seule avance
        ->and(count(seqMessages($ins)))->toBe(1)
        ->and(seqMessages($ins)[0]->statut)->toBe('envoye')
        ->and(seqMessages($ins)[0]->id_injection_serveur)->toBe('id-b1')->and(seqMessages($ins)[0]->id_injection)->toMatch('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/');
});

test('B1 : refus net, report ou issue incertaine du serveur => l\'étape n\'avance pas ; incertain = message gardé « reserve », inscription arrêtée, alerte APRÈS le COMMIT', function () {
    $base = DB::transactionLevel();
    $niveauAlerte = null;
    $sid = seqSequence($this);

    // 1. Refus net (EnvoiRefuse) : message « reporte », reprenable, étape inchangée.
    [, $c1] = seqFiche($this, 'b1a@zz-client.example.invalid');
    $i1 = seqInscrire($this, $sid, $c1);
    $refus = seqAvecServeur($this, new ServeurEspion(fn () => throw EnvoiRefuse::toutArreter()));
    expect($refus->traiter($this->ws, $i1, $this->maintenant))->toBe(Sequenceur::REPORTE);
    expect(seqMessages($i1)[0]->statut)->toBe('reporte')->and((int) seqEtat($i1)->etape_courante)->toBe(1);

    // 2. Report INCERTAIN rapporté sans exception : JAMAIS de report, inscription arrêtée (la passerelle garde la place).
    [, $c2] = seqFiche($this, 'b1b@zz-client.example.invalid');
    $i2 = seqInscrire($this, $sid, $c2);
    $inc = seqAvecServeur($this, new ServeurEspion(fn () => ResultatInjection::incertain(new DateTimeImmutable('2026-11-17'))));
    Log::shouldReceive('critical')->twice()->andReturnUsing(function () use (&$niveauAlerte) {
        $niveauAlerte = DB::transactionLevel();
    });
    expect($inc->traiter($this->ws, $i2, $this->maintenant))->toBe(Sequenceur::ARRETEE);
    expect((int) seqEtat($i2)->etape_courante)->toBe(1)->and(seqEtat($i2)->motif_arret)->toBe(Sequenceur::MOTIF_ISSUE_INCERTAINE);

    // 3. Exception inconnue (coupure) : le message ne repart JAMAIS ; alerte émise HORS transaction (niveau de base).
    [, $c3] = seqFiche($this, 'b1c@zz-client.example.invalid');
    $i3 = seqInscrire($this, $sid, $c3);
    $coupe = seqAvecServeur($this, new ServeurEspion(fn () => throw new InjectionIncertaine(new RuntimeException('coupure après envoi possible'))));
    expect($coupe->traiter($this->ws, $i3, $this->maintenant))->toBe(Sequenceur::ARRETEE);
    expect(seqMessages($i3)[0]->statut)->toBe('reserve')
        ->and(seqEtat($i3)->statut)->toBe('arretee')->and(seqEtat($i3)->motif_arret)->toBe(Sequenceur::MOTIF_ISSUE_INCERTAINE)
        ->and((int) seqEtat($i3)->etape_courante)->toBe(1)
        ->and($niveauAlerte)->toBe($base);
});

test('B1 : refus DÉFINITIF du serveur (5xx) => refus ET arrêt, pas de report quotidien, sans doublon', function () {
    $sid = seqSequence($this);
    [, $c] = seqFiche($this, 'b1d@zz-client.example.invalid');
    $i = seqInscrire($this, $sid, $c);
    $seq = seqAvecServeur($this, new ServeurEspion(fn () => throw new RefusDefinitifServeur('5xx')));
    expect($seq->executer($this->ws, $this->maintenant))->toBe([Sequenceur::REFUSE => 1]);
    expect(seqMessages($i)[0]->statut)->toBe('refuse')->and(seqEtat($i)->statut)->toBe('arretee')->and((int) seqEtat($i)->etape_courante)->toBe(1);
});

test('B1 : un STOP reçu PENDANT l\'injection n\'est pas écrasé : le message est noté envoyé, mais l\'inscription arrêtée n\'avance pas', function () {
    $sid = seqSequence($this);
    [, $c] = seqFiche($this, 'b1e@zz-client.example.invalid');
    $i = seqInscrire($this, $sid, $c);
    $espion = new ServeurEspion(function () use ($i) {
        DB::table('envoi_inscriptions')->where('id', $i)->update(['statut' => 'arretee', 'motif_arret' => 'stop', 'arretee_le' => $this->maintenant->format('c')]);

        return ResultatInjection::accepte('id-e');
    });
    expect(seqAvecServeur($this, $espion)->traiter($this->ws, $i, $this->maintenant))->toBe(Sequenceur::ENVOYE);
    expect(seqMessages($i)[0]->statut)->toBe('envoye')->and(seqEtat($i)->statut)->toBe('arretee')->and((int) seqEtat($i)->etape_courante)->toBe(1);
});

test('B3 de bout en bout : la chaîne séquenceur -> passerelle -> simulateur injecte au niveau de base ; envelopper injecter() dans DB::transaction ROUGIT', function () {
    $sid = seqSequence($this, 1);
    [, $c] = seqFiche($this, 'b3@zz-client.example.invalid');
    $ins = seqInscrire($this, $sid, $c);
    $niveaux = [];
    $espion = new ServeurEspion(function ($m) use (&$niveaux) {
        $niveaux[] = DB::transactionLevel();

        return $this->faux->injecter($m); // le simulateur garde sa propre garde
    });
    $passerelle = new PasserelleLocale($espion, new DepotSocleDb, true, 300, fn () => $this->maintenant, $this->ws, 300, fn () => WorkspaceContext::current());
    ($this->seq)();
    $seq = new Sequenceur($passerelle, new LecteurFicheDb, $this->composeur, new ParametresExpedition(SEQ_DOMAINE, 'from@' . SEQ_DOMAINE, 'ZZ Expediteur SAS'));
    expect($seq->traiter($this->ws, $ins, $this->maintenant))->toBe(Sequenceur::ENVOYE);
    expect($niveaux)->toBe([DB::transactionLevel()])->and($espion->niveaux)->toBe([DB::transactionLevel()]);

    // Contre-épreuve : le même simulateur appelé DANS une transaction est refusé.
    $msg = new MessageAEnvoyer($this->ws, 'x@zz-client.example.invalid', 'from@' . SEQ_DOMAINE, 'S', 'C', 'seq-faux');
    expect(fn () => DB::transaction(fn () => $this->faux->injecter($msg)))->toThrow(ServeurEnvoiRefuse::class, 'transaction englobante');
});

// Audit L8-F14a, bloquant 1 : issue incertaine = arrêt SANS report ; refus certain = pas d'alerte « incertaine » ; reports plafonnés.
function seqViaPasserelle(object $t, ServeurEnvoi $serveur): Sequenceur
{
    ($t->seq)();

    return new Sequenceur(
        new PasserelleLocale($serveur, new DepotSocleDb, true, 300, fn () => $t->maintenant, $t->ws, 300, fn () => WorkspaceContext::current()),
        new LecteurFicheDb,
        $t->composeur,
        new ParametresExpedition(SEQ_DOMAINE, 'from@' . SEQ_DOMAINE, 'ZZ Expediteur SAS'),
    );
}

test('issue incertaine en SMTP direct : inscription ARRÊTÉE d\'emblée (aucun report), UNE alerte ; rejouée le lendemain : aucun nouvel envoi, aucun report, aucune nouvelle alerte', function () {
    Log::spy();
    $sid = seqSequence($this);
    [, $c] = seqFiche($this, 'inc@zz-client.example.invalid');
    $i = seqInscrire($this, $sid, $c);
    $espion = new ServeurEspion(fn () => ResultatInjection::incertain(new DateTimeImmutable('tomorrow')));
    $seq = seqViaPasserelle($this, $espion);
    expect($seq->traiter($this->ws, $i, $this->maintenant))->toBe(Sequenceur::ARRETEE)
        ->and(seqEtat($i)->motif_arret)->toBe(Sequenceur::MOTIF_ISSUE_INCERTAINE)
        ->and((int) seqEtat($i)->reports)->toBe(0);

    $this->maintenant = $this->lundi->modify('+1 day');
    $seq = seqViaPasserelle($this, $espion);
    expect($seq->traiter($this->ws, $i, $this->maintenant))->toBe(Sequenceur::IGNORE)
        ->and($espion->appels)->toBe(1)
        ->and((int) seqEtat($i)->reports)->toBe(0)
        ->and(seqMessages($i)[0]->statut)->not->toBe('reporte');
    Log::shouldHaveReceived('critical')->withArgs(fn ($m) => str_contains($m, 'sequenceur_issue_incertaine'))->once();
});

test('coupure après la réservation de la passerelle (SMTP direct) : InjectionIncertaine => arrêt + alerte ; une AUTRE exception (avant réservation) n\'arrête rien', function () {
    Log::spy();
    $sid = seqSequence($this);
    [, $c1] = seqFiche($this, 'cp1@zz-client.example.invalid');
    $i1 = seqInscrire($this, $sid, $c1);
    $coupe = seqViaPasserelle($this, new ServeurEspion(fn () => throw new RuntimeException('coupure après DATA')));
    expect($coupe->traiter($this->ws, $i1, $this->maintenant))->toBe(Sequenceur::ARRETEE)
        ->and((new DepotSocleDb)->etatInjection($this->ws, 'seq-' . $i1 . '-1'))->toBe('a_verifier');

    [, $c2] = seqFiche($this, 'cp2@zz-client.example.invalid');
    $i2 = seqInscrire($this, $sid, $c2);
    $avant = seqAvecServeur($this, new ServeurEspion(fn () => throw new RuntimeException('erreur SQL passagère avant réservation')));
    expect($avant->executer($this->ws, $this->maintenant))->toBe([Sequenceur::ERREUR => 1]);
    expect(seqEtat($i2)->statut)->toBe('active')->and(seqEtat($i2)->motif_arret)->toBeNull();
});

test('refus CERTAIN avant tout envoi (EnvoiSmtpRefuse) : ni arrêt, ni alerte « incertaine » ; la place est rendue', function () {
    Log::spy();
    $sid = seqSequence($this);
    [, $c] = seqFiche($this, 'cer@zz-client.example.invalid');
    $i = seqInscrire($this, $sid, $c);
    $seq = seqViaPasserelle($this, new ServeurEspion(fn () => throw EnvoiSmtpRefuse::motif('enveloppe invalide')));
    expect($seq->traiter($this->ws, $i, $this->maintenant))->toBe(Sequenceur::REPORTE)
        ->and(seqEtat($i)->statut)->toBe('active')
        ->and((int) seqEtat($i)->reports)->toBe(1)
        ->and((new DepotSocleDb)->etatInjection($this->ws, 'seq-' . $i . '-1'))->toBeNull();
    Log::shouldNotHaveReceived('critical');
});

test('report d\'ÉCHEC issu de l\'injection (refus temporaire du serveur) : passe par le plafond, au plafond refus + arrêt + alerte', function () {
    Log::spy();
    $sid = seqSequence($this);
    [, $c] = seqFiche($this, 'plaf@zz-client.example.invalid');
    $i = seqInscrire($this, $sid, $c);
    DB::table('envoi_inscriptions')->where('id', $i)->update(['reports' => Sequenceur::REPORTS_MAX - 1]);
    $seq = seqViaPasserelle($this, new ServeurEspion(fn () => ResultatInjection::reporteEchec(new DateTimeImmutable('tomorrow'))));
    expect($seq->traiter($this->ws, $i, $this->maintenant))->toBe(Sequenceur::REFUSE)
        ->and(seqEtat($i)->motif_arret)->toBe(Sequenceur::MOTIF_REPORTS_EPUISES);
    Log::shouldHaveReceived('critical')->once();
});

test('report d\'ATTENTE issu de l\'injection : même au dernier cran du compteur, ni incrément, ni arrêt, ni alerte', function () {
    Log::spy();
    $sid = seqSequence($this);
    [, $c] = seqFiche($this, 'att@zz-client.example.invalid');
    $i = seqInscrire($this, $sid, $c);
    DB::table('envoi_inscriptions')->where('id', $i)->update(['reports' => Sequenceur::REPORTS_MAX - 1]);
    $seq = seqViaPasserelle($this, new ServeurEspion(fn () => ResultatInjection::reporte(new DateTimeImmutable('tomorrow'))));
    expect($seq->traiter($this->ws, $i, $this->maintenant))->toBe(Sequenceur::REPORTE)
        ->and(seqEtat($i)->statut)->toBe('active')
        ->and((int) seqEtat($i)->reports)->toBe(Sequenceur::REPORTS_MAX - 1);
    Log::shouldNotHaveReceived('critical');
});

/** Fait passer $jours jours ouvrés d'attente : à chaque passage, l'inscription est traitée à son échéance. */
function seqAttendre(object $t, string $ins, int $jours, ServeurEnvoi $serveur): int
{
    $reportes = 0;
    for ($d = 0; $d < $jours; $d++) {
        $echeance = new DateTimeImmutable((string) seqEtat($ins)->prochaine_echeance);
        $t->maintenant = $echeance > $t->maintenant ? $echeance : $t->maintenant;
        if (seqViaPasserelle($t, $serveur)->traiter($t->ws, $ins, $t->maintenant) === Sequenceur::REPORTE) {
            $reportes++;
        }
    }

    return $reportes;
}

test('15 jours de QUOTA DE CHAUFFE plein : l\'inscription reste active, compteur d\'échecs à zéro, aucune alerte', function () {
    Log::spy();
    $sid = seqSequence($this);
    [, $c] = seqFiche($this, 'qch@zz-client.example.invalid');
    $i = seqInscrire($this, $sid, $c);
    // Ce que la passerelle rend quand le quota de chauffe est plein : un report NET d'attente.
    $reportes = seqAttendre($this, $i, 15, new ServeurEspion(fn () => ResultatInjection::reporte(new DateTimeImmutable('tomorrow'))));
    expect($reportes)->toBe(15)
        ->and(seqEtat($i)->statut)->toBe('active')->and(seqEtat($i)->motif_arret)->toBeNull()
        ->and((int) seqEtat($i)->reports)->toBe(0);
    Log::shouldNotHaveReceived('critical');
});

test('15 jours de MODE TÉMOINS (destinataire hors liste) : inscription active, compteur à zéro, aucune alerte', function () {
    Log::spy();
    $sid = seqSequence($this);
    [, $c] = seqFiche($this, 'tem@zz-client.example.invalid');
    $i = seqInscrire($this, $sid, $c);
    $reportes = seqAttendre($this, $i, 15, new ServeurEspion(fn () => throw EnvoiRefuse::horsTemoins()));
    expect($reportes)->toBe(15)
        ->and(seqEtat($i)->statut)->toBe('active')
        ->and((int) seqEtat($i)->reports)->toBe(0);
    Log::shouldNotHaveReceived('critical');
});

test('15 jours d\'ARRÊT GÉNÉRAL : inscription active, compteur à zéro, aucune alerte', function () {
    Log::spy();
    $sid = seqSequence($this);
    [, $c] = seqFiche($this, 'arr@zz-client.example.invalid');
    $i = seqInscrire($this, $sid, $c);
    $reportes = seqAttendre($this, $i, 15, new ServeurEspion(fn () => throw EnvoiRefuse::toutArreter()));
    expect($reportes)->toBe(15)
        ->and(seqEtat($i)->statut)->toBe('active')
        ->and((int) seqEtat($i)->reports)->toBe(0);
    Log::shouldNotHaveReceived('critical');
});

test('15 jours d\'ENVOI RÉEL ÉTEINT (vraie passerelle) : inscription active, compteur à zéro, aucune alerte', function () {
    Log::spy();
    $sid = seqSequence($this);
    [, $c] = seqFiche($this, 'eteint@zz-client.example.invalid');
    $i = seqInscrire($this, $sid, $c);
    $reportes = 0;
    for ($d = 0; $d < 15; $d++) {
        $echeance = new DateTimeImmutable((string) seqEtat($i)->prochaine_echeance);
        $this->maintenant = $echeance > $this->maintenant ? $echeance : $this->maintenant;
        ($this->seq)();
        $seq = new Sequenceur(
            new PasserelleLocale($this->faux, new DepotSocleDb, false, 300, fn () => $this->maintenant, $this->ws, 300, fn () => WorkspaceContext::current()),
            new LecteurFicheDb,
            $this->composeur,
            new ParametresExpedition(SEQ_DOMAINE, 'from@' . SEQ_DOMAINE, 'ZZ Expediteur SAS'),
        );
        $reportes += $seq->traiter($this->ws, $i, $this->maintenant) === Sequenceur::REPORTE ? 1 : 0;
    }
    expect($reportes)->toBe(15)
        ->and(seqEtat($i)->statut)->toBe('active')
        ->and((int) seqEtat($i)->reports)->toBe(0);
    Log::shouldNotHaveReceived('critical');
});

test('10 refus TEMPORAIRES du serveur (report d\'échec) : arrêt avec alerte (comportement gardé)', function () {
    Log::spy();
    $sid = seqSequence($this);
    [, $c] = seqFiche($this, 'dix@zz-client.example.invalid');
    $i = seqInscrire($this, $sid, $c);
    $serveur = new ServeurEspion(fn () => ResultatInjection::reporteEchec(new DateTimeImmutable('tomorrow')));
    $dernier = null;
    for ($d = 0; $d < Sequenceur::REPORTS_MAX; $d++) {
        $echeance = new DateTimeImmutable((string) seqEtat($i)->prochaine_echeance);
        $this->maintenant = $echeance > $this->maintenant ? $echeance : $this->maintenant;
        $dernier = seqViaPasserelle($this, $serveur)->traiter($this->ws, $i, $this->maintenant);
    }
    expect($dernier)->toBe(Sequenceur::REFUSE)
        ->and(seqEtat($i)->statut)->toBe('arretee')->and(seqEtat($i)->motif_arret)->toBe(Sequenceur::MOTIF_REPORTS_EPUISES);
    Log::shouldHaveReceived('critical')->once();
});

test('ligne « reserve » ancienne reprise par le rejeu : message ACCEPTÉ mais conclusion perdue => conclue SANS renvoyer, étape avancée', function () {
    $sid = seqSequence($this);
    [, $c] = seqFiche($this, 'rep1@zz-client.example.invalid');
    $i = seqInscrire($this, $sid, $c);
    $espion = new ServeurEspion(fn () => ResultatInjection::accepte('id-perdu'));
    expect(seqViaPasserelle($this, $espion)->traiter($this->ws, $i, $this->maintenant))->toBe(Sequenceur::ENVOYE);
    // Simule le plantage entre l'appel et la conclusion : la ligne redevient « reserve », l'étape n'a pas avancé.
    $vieux = $this->maintenant->modify('-3 hours')->format('c');
    DB::table('envoi_messages')->where('inscription_id', $i)->update(['statut' => 'reserve', 'id_injection' => null, 'maj_le' => $vieux]);
    DB::table('envoi_inscriptions')->where('id', $i)->update(['statut' => 'active', 'etape_courante' => 1, 'prochaine_echeance' => $this->maintenant->format('c')]);

    expect(seqViaPasserelle($this, $espion)->traiter($this->ws, $i, $this->maintenant))->toBe(Sequenceur::ENVOYE)
        ->and($espion->appels)->toBe(1) // jamais renvoyé
        ->and(seqMessages($i)[0]->statut)->toBe('envoye')->and(seqMessages($i)[0]->id_injection_serveur)->toBe('id-perdu')->and(seqMessages($i)[0]->id_injection)->toMatch('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/');
});

test('audit 4 : reprise après plantage, message DÉJÀ accepté puis garde fermée entre-temps => conclu « envoyé » (jamais « refuse »), puis inscription arrêtée', function () {
    $sid = seqSequence($this);
    [, $c] = seqFiche($this, 'tard@zz-client.example.invalid');
    $i = seqInscrire($this, $sid, $c);
    $espion = new ServeurEspion(fn () => ResultatInjection::accepte('id-parti'));
    expect(seqViaPasserelle($this, $espion)->traiter($this->ws, $i, $this->maintenant))->toBe(Sequenceur::ENVOYE);
    $vieux = $this->maintenant->modify('-3 hours')->format('c');
    DB::table('envoi_messages')->where('inscription_id', $i)->update(['statut' => 'reserve', 'id_injection' => null, 'maj_le' => $vieux]);
    DB::table('envoi_inscriptions')->where('id', $i)->update(['statut' => 'active', 'etape_courante' => 1, 'prochaine_echeance' => $this->maintenant->format('c')]);
    // Entre-temps, l'adresse s'est opposée : la garde se ferme.
    ListeSuppression::inscrire('tard@zz-client.example.invalid', 'complaint', 'zz-test');

    expect(seqViaPasserelle($this, $espion)->traiter($this->ws, $i, $this->maintenant))->toBe(Sequenceur::ARRETEE)
        ->and($espion->appels)->toBe(1)
        ->and(seqMessages($i)[0]->statut)->toBe('envoye')->and(seqMessages($i)[0]->id_injection_serveur)->toBe('id-parti')->and(seqMessages($i)[0]->id_injection)->toMatch('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/')
        ->and(seqEtat($i)->statut)->toBe('arretee');
});

test('ligne « reserve » ancienne SANS réservation côté passerelle (plantage entre A et B) : reprise, injectée UNE fois ; jamais de DEJA silencieux', function () {
    $sid = seqSequence($this);
    [, $c] = seqFiche($this, 'rep2@zz-client.example.invalid');
    $i = seqInscrire($this, $sid, $c);
    $recent = $this->maintenant->modify('-5 minutes')->format('c');
    $vieux = $this->maintenant->modify('-3 hours')->format('c');
    DB::table('envoi_messages')->insert(['workspace_id' => $this->ws, 'inscription_id' => $i, 'etape' => 1, 'statut' => 'reserve', 'message_id' => '<m1@' . SEQ_DOMAINE . '>', 'cree_le' => $recent, 'maj_le' => $recent]);
    $espion = new ServeurEspion(fn () => ResultatInjection::accepte('id-rep'));
    expect(seqViaPasserelle($this, $espion)->traiter($this->ws, $i, $this->maintenant))->toBe(Sequenceur::DEJA) // récente : en cours ailleurs
        ->and($espion->appels)->toBe(0);

    // Mineur 4 : la ligne récente n'occupe plus une place d'`executer` à chaque passage, l'échéance est repoussée.
    expect(new DateTimeImmutable((string) seqEtat($i)->prochaine_echeance))->toBeGreaterThan($this->maintenant);
    $this->maintenant = $this->maintenant->modify('+2 hours');
    DB::table('envoi_messages')->where('inscription_id', $i)->update(['maj_le' => $vieux]);
    expect(seqViaPasserelle($this, $espion)->traiter($this->ws, $i, $this->maintenant))->toBe(Sequenceur::ENVOYE)
        ->and($espion->appels)->toBe(1)
        ->and(seqMessages($i)[0]->message_id)->toBe('<m1@' . SEQ_DOMAINE . '>'); // MÊME Message-ID
});

// Audit L8-F14a, bloquant 1 : le STOP gagne même s'il arrive ENTRE la réservation (temps A) et l'injection (passerelle).
function seqOppositionEntreReservationEtInjection(object $t, string $email, Closure $opposer): array
{
    $sid = seqSequence($t);
    [, $c] = seqFiche($t, $email);
    $i = seqInscrire($t, $sid, $c);
    $espion = new ServeurEspion(fn () => ResultatInjection::accepte('id-ne-doit-pas-partir'));
    ($t->seq)();
    $passerelle = new PasserelleLocale($espion, new DepotSocleDb, true, 300, fn () => $t->maintenant, $t->ws, 300, fn () => WorkspaceContext::current());
    $decorateur = new ServeurAvantInjection($passerelle, fn () => $opposer($i, $c));
    $seq = new Sequenceur($decorateur, new LecteurFicheDb, $t->composeur, new ParametresExpedition(SEQ_DOMAINE, 'from@' . SEQ_DOMAINE, 'ZZ Expediteur SAS'));

    return [$seq->traiter($t->ws, $i, $t->maintenant), $espion, $i];
}

test('bloquant 1 : opposition inscrite entre la réservation et l\'injection => zéro appel, message refusé (opposition), inscription arrêtée, aucune place comptée', function () {
    $email = 'stop1@zz-client.example.invalid';
    [$res, $espion, $i] = seqOppositionEntreReservationEtInjection($this, $email, fn () => ListeSuppression::inscrire($email, ListeSuppression::MANUEL, 'test'));
    expect($res)->toBe(Sequenceur::REFUSE)->and($espion->appels)->toBe(0)
        ->and(seqMessages($i)[0]->statut)->toBe('refuse')->and(seqMessages($i)[0]->refus)->toBe(EligibiliteAdresse::OPPOSITION)
        ->and(seqEtat($i)->statut)->toBe('arretee')->and(seqEtat($i)->motif_arret)->toBe('garde:' . EligibiliteAdresse::OPPOSITION)
        ->and((new DepotSocleDb)->injectesLe($this->ws, JourEnvoi::de($this->maintenant)))->toBe(0);
});

test('bloquant 1 (variante) : STOP reçu sur UNE AUTRE inscription de la même adresse entre la réservation et l\'injection => zéro appel, refus opposition', function () {
    $email = 'stop2@zz-client.example.invalid';
    [$res, $espion, $i] = seqOppositionEntreReservationEtInjection($this, $email, function (string $i, int $c) {
        // Même adresse, autre inscription : depuis P2-B la base refuse deux actives par adresse ; la seconde est donc TERMINÉE (cas réel).
        $sid2 = seqSequence($this);
        $j = (string) Str::uuid();
        DB::table('envoi_inscriptions')->insert(['id' => $j, 'sequence_id' => $sid2, 'statut' => 'terminee'] + (array) DB::table('envoi_inscriptions')->where('id', $i)->first());
        Inscriptions::tracer($this->ws, seqEtat($j), Evenement::STOP, $this->maintenant);
    });
    expect($res)->toBe(Sequenceur::REFUSE)->and($espion->appels)->toBe(0)
        ->and(seqMessages($i)[0]->statut)->toBe('refuse')->and(seqEtat($i)->statut)->toBe('arretee')
        ->and(seqEtat($i)->motif_arret)->toBe('garde:' . EligibiliteAdresse::OPPOSITION)
        ->and((new DepotSocleDb)->injectesLe($this->ws, JourEnvoi::de($this->maintenant)))->toBe(0);
});

test('P2-B : l\'ancienne forme (deux inscriptions ACTIVES de la même adresse dans l\'espace) est refusée par la base (23505)', function () {
    $sid = seqSequence($this);
    [, $contact] = seqFiche($this, 'dup@zz-client.example.invalid');
    $i = seqInscrire($this, $sid, $contact);
    $ligne = (array) DB::table('envoi_inscriptions')->where('id', $i)->first();
    $code = null;
    try {
        DB::transaction(fn () => DB::table('envoi_inscriptions')->insert(['id' => (string) Str::uuid(), 'sequence_id' => seqSequence($this)] + $ligne));
    } catch (QueryException $e) {
        $code = (string) $e->getCode();
    }
    expect($code)->toBe('23505')->and(DB::table('envoi_inscriptions')->where('workspace_id', $this->ws)->where('statut', 'active')->count())->toBe(1);
});

test('ENV-L5B : un lien au premier mail à froid bloque le départ sans écarter le destinataire', function () {
    config(['envoi.liens.mode' => 'bloquer']);
    $sid = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $sid, 'workspace_id' => $this->ws, 'nom' => 'S liens', 'fenetre_debut' => 9, 'fenetre_fin' => 17]);
    DB::table('envoi_sequence_etapes')->insert([
        'workspace_id' => $this->ws, 'sequence_id' => $sid, 'rang' => 1, 'delai_jours_ouvres' => 0,
        'sujet' => 'Sujet', 'corps' => 'Voir https://' . SEQ_DOMAINE . '/offre',
    ]);
    [, $contact] = seqFiche($this, 'liens@zz-client.example.invalid');
    $ins = seqInscrire($this, $sid, $contact);

    // Test modifié : pourquoi (suite serveur ENV-L5B) — un refus de contenu est un REPORT, plus une erreur technique.
    expect(($this->seq)()->executer($this->ws, $this->maintenant))->toBe([Sequenceur::REPORTE => 1])
        ->and(seqMessages($ins))->toBe([])
        ->and((int) seqEtat($ins)->echecs)->toBe(0)
        ->and(seqEtat($ins)->statut)->toBe('active');
});

test('ENV-L5B : un lien écrit sans « https:// » bloque aussi le départ', function (string $lien) {
    config(['envoi.liens.mode' => 'bloquer']);
    $sid = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $sid, 'workspace_id' => $this->ws, 'nom' => 'S liens nus', 'fenetre_debut' => 9, 'fenetre_fin' => 17]);
    DB::table('envoi_sequence_etapes')->insert([
        'workspace_id' => $this->ws, 'sequence_id' => $sid, 'rang' => 1, 'delai_jours_ouvres' => 0,
        'sujet' => 'Sujet', 'corps' => "Voir {$lien} merci",
    ]);
    [, $contact] = seqFiche($this, 'liens-nus@zz-client.example.invalid');
    $ins = seqInscrire($this, $sid, $contact);

    expect(($this->seq)()->executer($this->ws, $this->maintenant))->toBe([Sequenceur::REPORTE => 1])
        ->and(seqMessages($ins))->toBe([]);
})->with(['bit.ly/x', 'piege.example/offre', 'https:/bit.ly/x']);

test('ENV-L5B suite : refus de contenu => ni compteur technique ni contact arrêté, UNE alerte par campagne', function (string $corps) {
    config(['envoi.liens.mode' => 'bloquer']);
    $sid = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $sid, 'workspace_id' => $this->ws, 'nom' => 'S alerte', 'fenetre_debut' => 9, 'fenetre_fin' => 17]);
    DB::table('envoi_sequence_etapes')->insert(['workspace_id' => $this->ws, 'sequence_id' => $sid, 'rang' => 1, 'delai_jours_ouvres' => 0, 'sujet' => 'Sujet', 'corps' => $corps]);
    $ids = [];
    foreach (['a', 'b', 'c'] as $n) {
        [, $contact] = seqFiche($this, "alerte-{$n}@zz-client.example.invalid");
        $ids[] = seqInscrire($this, $sid, $contact);
    }
    // Vrai contrôle de contenu à la composition, comme en service.
    $composeur = new class implements ComposeurSequence
    {
        public function composer(DemandeComposition $d): string
        {
            (new ControleurContenu)->exiger([$d->corps]);

            return "Subject: {$d->sujet}\r\n\r\n{$d->corps}";
        }
    };
    Log::spy();
    for ($i = 0; $i < 6; $i++) {
        expect(seqSurMesure($this, $composeur)->executer($this->ws, $this->maintenant))->toBe([Sequenceur::REPORTE => 3]);
        DB::table('envoi_inscriptions')->whereIn('id', $ids)->update(['prochaine_echeance' => $this->maintenant->format('c')]);
    }
    foreach ($ids as $id) {
        expect((int) seqEtat($id)->echecs)->toBe(0)->and((int) seqEtat($id)->reports)->toBe(0)->and(seqEtat($id)->statut)->toBe('active');
    }
    Log::shouldHaveReceived('critical')->once();
    expect(DB::table('business_events')->where('action', 'envoi.campagne.contenu_refuse')->count())->toBe(1);
})->with(['lien' => 'Voir https://bit.ly/x', 'contenu' => 'Rendez-vous à Grenoble']);

test('un contenu refusé sonne dans la cloche et part par courriel, une fois par campagne', function () {
    AlertesE5::allumer($this->ws);
    config(['envoi.liens.mode' => 'bloquer']);
    $sid = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $sid, 'workspace_id' => $this->ws, 'nom' => 'S cloche', 'fenetre_debut' => 9, 'fenetre_fin' => 17]);
    DB::table('envoi_sequence_etapes')->insert(['workspace_id' => $this->ws, 'sequence_id' => $sid, 'rang' => 1, 'delai_jours_ouvres' => 0, 'sujet' => 'S', 'corps' => 'Voir https://bit.ly/x']);
    foreach (['a', 'b'] as $n) {
        [, $contact] = seqFiche($this, "cloche-{$n}@zz-client.example.invalid");
        seqInscrire($this, $sid, $contact);
    }

    expect(($this->seq)()->executer($this->ws, $this->maintenant))->toBe([Sequenceur::REPORTE => 2])
        ->and(AlertesE5::cloche())->toBe(['Envoi : des messages sont retenus par leur contenu'])
        ->and(AlertesE5::courriels())->toBe(1)
        ->and(WorkspaceContext::current())->toBe($this->ws);
});

test('ENV-L5B suite : hôte pas encore contrôlé => attente de 2 h, hôte enregistré, aucune alerte de campagne', function () {
    config(['envoi.liens.mode' => 'avertir', 'envoi.reel_actif' => true, 'envoi.liens.surveillance_active' => true]);
    $sid = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $sid, 'workspace_id' => $this->ws, 'nom' => 'S attente', 'fenetre_debut' => 9, 'fenetre_fin' => 17]);
    DB::table('envoi_sequence_etapes')->insert(['workspace_id' => $this->ws, 'sequence_id' => $sid, 'rang' => 1, 'delai_jours_ouvres' => 0, 'sujet' => 'S', 'corps' => 'Voir https://' . SEQ_DOMAINE . '/offre']);
    [, $contact] = seqFiche($this, 'attente@zz-client.example.invalid');
    $ins = seqInscrire($this, $sid, $contact);
    // Une réponse antérieure de l'adresse : relance, donc aucun motif de contenu ne masque l'attente.
    DB::table('envoi_inscriptions_evenements')->insert(['workspace_id' => $this->ws, 'inscription_id' => $ins, 'entreprise_id' => seqEtat($ins)->entreprise_id, 'empreinte_adresse' => seqEtat($ins)->empreinte_adresse, 'evenement' => 'reponse']);

    expect(($this->seq)()->executer($this->ws, $this->maintenant))->toBe([Sequenceur::REPORTE => 1])
        ->and(new DateTimeImmutable((string) seqEtat($ins)->prochaine_echeance))->toEqual($this->maintenant->modify('+2 hours'))
        ->and(DB::table('envoi_liens_hotes')->where('workspace_id', $this->ws)->pluck('hote')->all())->toBe([SEQ_DOMAINE])
        ->and(DB::table('business_events')->where('action', 'envoi.campagne.contenu_refuse')->count())->toBe(0)
        ->and((int) seqEtat($ins)->echecs)->toBe(0);
});

/** Séquence d'une étape dont le corps porte un lien du domaine d'envoi, destinataire en relance (aucun motif de contenu) : [inscription]. */
function seqAttenteLien(object $t, string $email, string $corps = 'Voir https://' . SEQ_DOMAINE . '/offre'): string
{
    config(['envoi.liens.mode' => 'avertir', 'envoi.reel_actif' => true, 'envoi.liens.surveillance_active' => true]);
    $sid = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $sid, 'workspace_id' => $t->ws, 'nom' => 'S panne', 'fenetre_debut' => 9, 'fenetre_fin' => 17]);
    DB::table('envoi_sequence_etapes')->insert(['workspace_id' => $t->ws, 'sequence_id' => $sid, 'rang' => 1, 'delai_jours_ouvres' => 0, 'sujet' => 'S', 'corps' => $corps]);
    [, $contact] = seqFiche($t, $email);
    $ins = seqInscrire($t, $sid, $contact);
    DB::table('envoi_inscriptions_evenements')->insert(['workspace_id' => $t->ws, 'inscription_id' => $ins, 'entreprise_id' => seqEtat($ins)->entreprise_id, 'empreinte_adresse' => seqEtat($ins)->empreinte_adresse, 'evenement' => 'reponse']);

    return $ins;
}

test('ENV-L5B relecture : surveillance en panne => les envois attendent ET une alerte critique le dit, une par heure', function () {
    $ids = [seqAttenteLien($this, 'panne-a@zz-client.example.invalid'), seqAttenteLien($this, 'panne-b@zz-client.example.invalid')];
    // L'hôte est surveillé depuis longtemps ; son dernier contrôle favorable date de trois heures (tâche arrêtée, base DNS muette…).
    DB::table('envoi_liens_hotes')->insert(['workspace_id' => $this->ws, 'hote' => SEQ_DOMAINE, 'non_liste_le' => now()->subHours(3), 'vu_le' => now()->subHours(3), 'cree_le' => now()->subDays(5)]);
    Log::spy();
    $alertes = fn (int $n) => Log::shouldHaveReceived('critical')->withArgs(fn (string $m) => str_starts_with($m, 'envoi.liens_surveillance_en_panne'))->times($n);

    expect(($this->seq)()->executer($this->ws, $this->maintenant))->toBe([Sequenceur::REPORTE => 2]);
    $alertes(1);
    foreach ($ids as $id) {
        expect(seqEtat($id)->statut)->toBe('active')->and((int) seqEtat($id)->echecs)->toBe(0);
    }
    $this->travel(61)->minutes();
    DB::table('envoi_inscriptions')->whereIn('id', $ids)->update(['prochaine_echeance' => $this->maintenant->format('c')]);
    ($this->seq)()->executer($this->ws, $this->maintenant);
    $alertes(2);
});

test('ENV-L5B relecture : lien mort => essai toutes les 2 h, aucune alerte de campagne ; un refus d\'une autre nature alerte de nouveau', function () {
    $ins = seqAttenteLien($this, 'mort@zz-client.example.invalid');
    config(['envoi.liens.surveillance_active' => false, 'envoi.liens.sonde_active' => true]);
    DB::table('envoi_liens_hotes')->insert(['workspace_id' => $this->ws, 'hote' => SEQ_DOMAINE, 'sonde_statut' => 'injoignable', 'sonde_controle_le' => now()]);
    $alertes = fn () => DB::table('business_events')->where('action', 'envoi.campagne.contenu_refuse')->count();
    $rejouer = function () use ($ins): void {
        DB::table('envoi_inscriptions')->where('id', $ins)->update(['prochaine_echeance' => $this->maintenant->format('c')]);
        expect(($this->seq)()->executer($this->ws, $this->maintenant))->toBe([Sequenceur::REPORTE => 1]);
    };
    $rejouer();
    expect(new DateTimeImmutable((string) seqEtat($ins)->prochaine_echeance))->toEqual($this->maintenant->modify('+2 hours'))
        ->and(seqEtat($ins)->derniere_erreur)->toBe(MotifLien::PREFIXE . MotifLien::LienInjoignable->texte(SEQ_DOMAINE))
        ->and($alertes())->toBe(0);

    // Le vrai problème de contenu, plus tard : l'incident passager n'a pas usé l'alerte. Un motif d'une autre nature alerte aussi.
    config(['envoi.liens.hotes_listes' => [SEQ_DOMAINE]]);
    $rejouer();
    $rejouer();
    expect($alertes())->toBe(1);
    config(['envoi.liens.hotes_listes' => [], 'envoi.liens.site_principal' => SEQ_DOMAINE]);
    $rejouer();
    $rejouer();
    expect($alertes())->toBe(2);
});

/** Rejoue les inscriptions données tout de suite. */
function seqRejouer($t, string ...$ids): void
{
    DB::table('envoi_inscriptions')->whereIn('id', $ids)->update(['prochaine_echeance' => $t->maintenant->format('c')]);
    ($t->seq)()->executer($t->ws, $t->maintenant);
}

test('ENV-L5B relecture 2 : un hôte injoignable oublié depuis 90 jours est de nouveau sondé, puis le message passe', function () {
    $ins = seqAttenteLien($this, 'oublie@zz-client.example.invalid');
    config(['envoi.liens.surveillance_active' => false, 'envoi.liens.sonde_active' => true, 'envoi.liens.mode' => 'bloquer', 'envoi.reel_actif' => false]);
    DB::table('envoi_liens_hotes')->insert(['workspace_id' => $this->ws, 'hote' => SEQ_DOMAINE, 'sonde_statut' => 'injoignable', 'sonde_echecs' => 3,
        'vu_le' => now()->subDays(91), 'cree_le' => now()->subDays(200), 'sonde_controle_le' => now()->subDays(91)]);
    // La séquence ne fait pas revoir l'hôte (cas du lien de désinscription, absent du gabarit).
    DB::table('envoi_sequence_etapes')->where('workspace_id', $this->ws)->update(['corps' => 'Bonjour']);

    seqRejouer($this, $ins);
    expect(seqEtat($ins)->derniere_erreur)->toContain(MotifLien::LienInjoignable->texte(SEQ_DOMAINE));

    app()->instance(ResolveurAdresses::class, Mockery::mock(ResolveurAdresses::class, ['a' => ['93.184.215.14'], 'aaaa' => []]));
    Http::fake(['*' => Http::response('', 200)]);
    $this->artisan('envoi:liens:sonde')->assertSuccessful();
    seqRejouer($this, $ins);
    expect(seqMessages($ins)[0]->statut ?? null)->toBe('envoye');
});

test('ENV-L5B relecture 2 : la sonde passe mais l\'hôte ne répond pas encore 3 fois => attente sans fausse alerte de panne', function () {
    $ins = seqAttenteLien($this, 'muet@zz-client.example.invalid');
    config(['envoi.liens.surveillance_active' => false, 'envoi.liens.sonde_active' => true]);
    DB::table('envoi_liens_hotes')->insert(['workspace_id' => $this->ws, 'hote' => SEQ_DOMAINE, 'sonde_statut' => 'douteux', 'sonde_echecs' => 2,
        'joignable_le' => now()->subMinutes(175), 'sonde_controle_le' => now()->subMinutes(55), 'vu_le' => now(), 'cree_le' => now()->subDays(5)]);
    Log::spy();
    seqRejouer($this, $ins);
    expect(seqEtat($ins)->derniere_erreur)->toContain(MotifLien::ControleEnAttente->texte(SEQ_DOMAINE));
    Log::shouldNotHaveReceived('critical');
});

test('ENV-L5B relecture 2 : interrupteur tout juste allumé sur un hôte ancien => pas d\'alerte ; toujours rien à l\'essai suivant => alerte', function (string $allume, ?int $dernierJours) {
    $ins = seqAttenteLien($this, 'allumage@zz-client.example.invalid');
    config(['envoi.liens.surveillance_active' => $allume === 'liste', 'envoi.liens.sonde_active' => $allume === 'sonde']);
    $dernier = $dernierJours === null ? null : now()->subDays($dernierJours);
    DB::table('envoi_liens_hotes')->insert(['workspace_id' => $this->ws, 'hote' => SEQ_DOMAINE, 'vu_le' => now(), 'cree_le' => now()->subDays(60)]
        + ($allume === 'liste' ? ['non_liste_le' => $dernier, 'liste_controle_le' => $dernier] : ['joignable_le' => $dernier, 'sonde_controle_le' => $dernier]));
    Log::spy();
    seqRejouer($this, $ins);
    Log::shouldNotHaveReceived('critical');
    $this->maintenant = $this->maintenant->modify('+2 hours');
    $this->travel(2)->hours();
    seqRejouer($this, $ins);
    Log::shouldHaveReceived('critical')->withArgs(fn (string $m) => str_starts_with($m, 'envoi.liens_surveillance_en_panne'))->once();
})->with(['liste', 'sonde'])->with(['jamais contrôlé' => null, 'contrôlé il y a 30 jours' => 30]);

/** Tout répond : sonde à 200, aucune mise en liste. Aucun réseau réel. */
function seqReseauSain(): void
{
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response('', 200)]);
    app()->instance(ResolveurAdresses::class, Mockery::mock(ResolveurAdresses::class, ['a' => ['93.184.215.14'], 'aaaa' => []]));
    $listes = Mockery::mock(ResolveurListes::class, ['adresses' => ['127.0.0.1']]);
    $listes->shouldReceive('interroger')->andReturnUsing(fn (string $nom) => match ($nom) {
        'dbltest.com.dbl.spamhaus.org' => ['127.0.1.2'], 'test.surbl.org.multi.surbl.org' => ['127.0.0.126'], default => []
    });
    app()->instance(ResolveurListes::class, $listes);
}

function seqAlertesPanne(int $n): void
{
    if ($n === 0) {
        Log::shouldNotHaveReceived('critical', [Mockery::on(fn ($m) => str_starts_with((string) $m, 'envoi.liens_surveillance_en_panne')), Mockery::any()]);
    } else {
        Log::shouldHaveReceived('critical')->withArgs(fn (string $m) => str_starts_with($m, 'envoi.liens_surveillance_en_panne'))->times($n);
    }
}

test('ENV-L5B relecture 3 : tout hôte d\'un message retenu est recontrôlé, et une issue existe toujours', function (string $etat, array $allumes, string $age) {
    $ins = seqAttenteLien($this, 'issue@zz-client.example.invalid');
    [$listes, $sonde] = [in_array('listes', $allumes, true), in_array('sonde', $allumes, true)];
    config(['envoi.liens.surveillance_active' => $listes, 'envoi.liens.sonde_active' => $sonde]);
    $vu = now()->modify($age);
    $veille = $vu->copy()->subDay();
    DB::table('envoi_liens_hotes')->insert(['workspace_id' => $this->ws, 'hote' => SEQ_DOMAINE, 'vu_le' => $vu, 'cree_le' => now()->subDays(200)] + match ($etat) {
        'sain' => ['liste_statut' => 'non_liste', 'liste_controle_le' => $vu, 'non_liste_le' => $vu, 'sonde_statut' => 'joignable', 'sonde_controle_le' => $vu, 'joignable_le' => $vu],
        'douteux' => ['liste_statut' => 'douteux', 'liste_controle_le' => $vu, 'non_liste_le' => $veille, 'sonde_statut' => 'douteux', 'sonde_controle_le' => $vu, 'joignable_le' => $veille],
        'injoignable' => ['sonde_statut' => 'injoignable', 'sonde_echecs' => 3, 'sonde_controle_le' => $vu, 'joignable_le' => $veille],
        'suspendu' => ['liste_statut' => 'liste', 'liste_controle_le' => $vu, 'suspendu_le' => $vu, 'suspension_motif' => 'zz-essai'],
        'jamais contrôlé' => [],
    });
    // Le gabarit ne porte plus l'hôte (cas du lien de désinscription) : seul le message retenu peut le faire revoir.
    DB::table('envoi_sequence_etapes')->where('workspace_id', $this->ws)->update(['corps' => 'Bonjour']);
    seqReseauSain();
    Log::spy();
    seqRejouer($this, $ins);

    $sondeAJour = $etat === 'sain' && $age === '-1 hour';
    expect(seqMessages($ins) === [])->toBe($etat === 'suspendu' || $listes || ($sonde && ! $sondeAJour));
    if (seqMessages($ins) === []) {
        if ($etat === 'suspendu' && ! $listes) {
            // Listes éteintes : la reprise est impossible. Quelqu'un doit le savoir ; l'issue est de rallumer.
            seqAlertesPanne(1);
            config(['envoi.liens.surveillance_active' => $listes = true]);
        }
        $this->artisan('envoi:liens:listes')->assertSuccessful();
        $this->artisan('envoi:liens:sonde')->assertSuccessful();
        $hote = DB::table('envoi_liens_hotes')->where('workspace_id', $this->ws)->where('hote', SEQ_DOMAINE)->first();
        foreach (array_filter(['non_liste_le' => $listes, 'joignable_le' => $sonde]) as $colonne => $_) {
            expect(strtotime((string) $hote->{$colonne}))->toBeGreaterThan(now()->subMinutes(5)->getTimestamp(), $colonne);
        }
        if ($etat === 'suspendu') {
            expect((new DepotHotesLiens)->reprendre($this->ws, (int) $hote->id, (string) Str::uuid(), 'Reprise fictive de test'))->toBeNull();
        }
        seqRejouer($this, $ins);
    }
    expect(seqMessages($ins)[0]->statut ?? null)->toBe('envoye');
})->with(['sain', 'douteux', 'injoignable', 'suspendu', 'jamais contrôlé'])
    ->with(['sonde seule' => [['sonde']], 'listes seules' => [['listes']], 'les deux' => [['listes', 'sonde']], 'aucune' => [[]]])
    ->with(['1 h' => '-1 hour', '89 j' => '-89 days', '91 j' => '-91 days']);

test('ENV-L5B relecture 3 : retenu par un hôte suspendu, un message garde aussi ses hôtes injoignables sous surveillance', function () {
    // L'hôte suspendu n'est pas parent de l'autre : la suspension ne porte que sur lui.
    [$suspendu, $autre] = ['promo.' . SEQ_DOMAINE, 'autre.' . SEQ_DOMAINE];
    $ins = seqAttenteLien($this, 'deux-hotes@zz-client.example.invalid', "Voir https://{$suspendu}/a et https://{$autre}/b");
    config(['envoi.liens.surveillance_active' => false, 'envoi.liens.sonde_active' => true]);
    DB::table('envoi_liens_hotes')->insert([
        ['workspace_id' => $this->ws, 'hote' => $suspendu, 'suspendu_le' => now()->subDays(91), 'sonde_statut' => 'joignable', 'joignable_le' => now(), 'sonde_controle_le' => now(), 'vu_le' => now()->subDays(91)],
        ['workspace_id' => $this->ws, 'hote' => $autre, 'suspendu_le' => null, 'sonde_statut' => 'injoignable', 'joignable_le' => null, 'sonde_controle_le' => now()->subDays(91), 'vu_le' => now()->subDays(91)],
    ]);
    seqRejouer($this, $ins);
    expect(seqEtat($ins)->derniere_erreur)->toContain(MotifLien::HoteSuspendu->debut())
        ->and(strtotime((string) DB::table('envoi_liens_hotes')->where('hote', $autre)->value('vu_le')))->toBeGreaterThan(now()->subHour()->getTimestamp());
});

test('ENV-L5B relecture 3 : hôte suspendu et toujours listé => aucune alerte de panne tant que le contrôle passe ; alerte s\'il ne passe plus', function () {
    $ins = seqAttenteLien($this, 'liste@zz-client.example.invalid');
    DB::table('envoi_liens_hotes')->insert(['workspace_id' => $this->ws, 'hote' => SEQ_DOMAINE, 'liste_statut' => 'liste', 'suspendu_le' => now()->subDays(3),
        'non_liste_le' => now()->subDays(3), 'liste_controle_le' => now()->subMinutes(10), 'vu_le' => now()->subDays(100), 'cree_le' => now()->subDays(200)]);
    Log::spy();
    seqRejouer($this, $ins);
    seqAlertesPanne(0);
    DB::table('envoi_liens_hotes')->where('hote', SEQ_DOMAINE)->update(['liste_controle_le' => now()->subHours(3)]);
    seqRejouer($this, $ins);
    seqAlertesPanne(1);
});

test('ENV-L5B relecture 3 : SECOND interrupteur allumé quand le message attendait déjà => pas d\'alerte ; toujours aucun passage deux heures après => alerte', function (string $second) {
    $ins = seqAttenteLien($this, 'second@zz-client.example.invalid');
    config(['envoi.liens.surveillance_active' => $second === 'sonde', 'envoi.liens.sonde_active' => $second === 'listes']);
    DB::table('envoi_liens_hotes')->insert(['workspace_id' => $this->ws, 'hote' => SEQ_DOMAINE, 'vu_le' => now(), 'cree_le' => now()->subDays(60)]);
    // Le premier contrôle passe encore, sans résultat favorable : l'hôte est muet, ou tout juste inscrit pour les listes.
    $premier = fn () => DB::table('envoi_liens_hotes')->where('hote', SEQ_DOMAINE)->update($second === 'listes'
        ? ['sonde_statut' => 'injoignable', 'sonde_echecs' => 3, 'sonde_controle_le' => now()]
        : ['liste_statut' => 'liste', 'suspendu_le' => now()->subHours(5), 'liste_controle_le' => now()]);
    $deuxHeures = function () use ($premier): void {
        $this->maintenant = $this->maintenant->modify('+2 hours');
        $this->travel(2)->hours();
        $premier();
    };
    $premier();
    Log::spy();
    seqRejouer($this, $ins);
    $deuxHeures();
    config(['envoi.liens.surveillance_active' => true, 'envoi.liens.sonde_active' => true]);
    seqRejouer($this, $ins);
    seqAlertesPanne(0);
    $deuxHeures();
    seqRejouer($this, $ins);
    seqAlertesPanne(1);
})->with(['listes', 'sonde']);

// --- finitions : une alerte par campagne et par hôte injoignable, hôtes de tout le cycle, débit du serveur ---------------------

/** Alertes « campagne en attente d'un hôte injoignable » parties, sous la forme [séquence ou campagne, hôte]. */
function seqAlertesInjoignable(): array
{
    return DB::table('business_events')->where('action', 'envoi.campagne.hote_injoignable')->orderBy('id')->get()
        ->map(fn ($e) => [$e->resource_id, json_decode((string) $e->context, true)['hote']])->all();
}

test('ENV-L5B finitions : une NOUVELLE campagne qui attend un hôte déjà signalé injoignable alerte, une fois par campagne et par hôte', function () {
    $hotes = ['a.' . SEQ_DOMAINE, 'b.' . SEQ_DOMAINE];
    $premiere = seqAttenteLien($this, 'camp-1@zz-client.example.invalid', "Voir https://{$hotes[0]}/x");
    config(['envoi.liens.surveillance_active' => false, 'envoi.liens.sonde_active' => true]);
    foreach ($hotes as $h) {
        DB::table('envoi_liens_hotes')->insert(['workspace_id' => $this->ws, 'hote' => $h, 'sonde_statut' => 'injoignable', 'sonde_echecs' => 3, 'sonde_controle_le' => now(), 'vu_le' => now(), 'cree_le' => now()->subDays(5)]);
    }
    Log::spy();
    $critiques = fn (int $n) => Log::shouldHaveReceived('critical')->withArgs(fn (string $m) => str_starts_with($m, 'envoi.campagne_hote_injoignable'))->times($n);
    $sequence = fn (string $ins): string => (string) seqEtat($ins)->sequence_id;

    seqRejouer($this, $premiere);
    $critiques(1);
    // Deuxième campagne, deux destinataires, même hôte plus un autre : une alerte par hôte, pas par destinataire.
    $deuxieme = seqAttenteLien($this, 'camp-2@zz-client.example.invalid', "Voir https://{$hotes[0]}/x et https://{$hotes[1]}/y");
    [, $contact] = seqFiche($this, 'camp-2-bis@zz-client.example.invalid');
    $bis = seqInscrire($this, $sequence($deuxieme), $contact);
    DB::table('envoi_inscriptions_evenements')->insert(['workspace_id' => $this->ws, 'inscription_id' => $bis, 'entreprise_id' => seqEtat($bis)->entreprise_id, 'empreinte_adresse' => seqEtat($bis)->empreinte_adresse, 'evenement' => 'reponse']);
    config(['envoi.liens.surveillance_active' => false, 'envoi.liens.sonde_active' => true]);
    // Les nouveaux essais, toutes les deux heures, ne répètent rien.
    for ($i = 0; $i < 3; $i++) {
        seqRejouer($this, $premiere, $deuxieme, $bis);
        $this->travel(2)->hours();
        $this->maintenant = $this->maintenant->modify('+2 hours');
        DB::table('envoi_liens_hotes')->update(['sonde_controle_le' => now()]);
    }
    $critiques(3);
    expect(seqAlertesInjoignable())->toBe([[$sequence($premiere), $hotes[0]], [$sequence($deuxieme), $hotes[0]], [$sequence($deuxieme), $hotes[1]]]);
});

test('ENV-L5B finitions : deux pannes de surveillance le même cycle => UNE alerte, qui cite les hôtes de TOUS les messages retenus', function () {
    $hotes = ['a.' . SEQ_DOMAINE, 'b.' . SEQ_DOMAINE];
    $ids = array_map(fn (string $h, int $i) => seqAttenteLien($this, "cycle-{$i}@zz-client.example.invalid", "Voir https://{$h}/x"), $hotes, [1, 2]);
    foreach ($hotes as $h) {
        DB::table('envoi_liens_hotes')->insert(['workspace_id' => $this->ws, 'hote' => $h, 'non_liste_le' => now()->subHours(3), 'liste_controle_le' => now()->subHours(3), 'vu_le' => now()->subHours(3), 'cree_le' => now()->subDays(5)]);
    }
    Log::spy();
    seqRejouer($this, ...$ids);
    seqAlertesPanne(1);
    Log::shouldHaveReceived('critical')->withArgs(fn (string $m, array $c = []) => str_starts_with($m, 'envoi.liens_surveillance_en_panne') && $c['hotes'] === $hotes && $c['workspace_id'] === $this->ws)->once();
});

test('ENV-L5B finitions : hôte SUSPENDU sans passage des listes depuis plus d\'un jour => premier constat muet, puis une alerte s\'il dure', function (?int $jours) {
    $ins = seqAttenteLien($this, 'suspendu-vieux@zz-client.example.invalid');
    DB::table('envoi_liens_hotes')->insert(['workspace_id' => $this->ws, 'hote' => SEQ_DOMAINE, 'liste_statut' => 'liste', 'suspendu_le' => now()->subDays(40), 'suspension_motif' => 'zz-essai',
        'liste_controle_le' => $jours === null ? null : now()->subDays($jours), 'vu_le' => now()->subDays(100), 'cree_le' => now()->subDays(200)]);
    Log::spy();
    seqRejouer($this, $ins);
    expect(seqEtat($ins)->derniere_erreur)->toContain(MotifLien::HoteSuspendu->texte(SEQ_DOMAINE));
    seqAlertesPanne(0); // la surveillance vient peut-être d'être rallumée
    $this->travel(2)->hours();
    $this->maintenant = $this->maintenant->modify('+2 hours');
    seqRejouer($this, $ins);
    seqAlertesPanne(1);
    expect(seqEtat($ins)->statut)->toBe('active');
})->with(['deux jours' => 2, 'trente jours' => 30, 'jamais' => null]);

test('débit du serveur d\'envoi : nouvel essai au délai demandé, borné, dans la fenêtre ; jamais au jour suivant sans raison', function (string $heure, ?int $demande, string $attendu) {
    $ins = seqInscrire($this, seqSequence($this, 1), seqFiche($this, 'debit@zz-client.example.invalid')[1]);
    $this->maintenant = new DateTimeImmutable($heure, new DateTimeZone('Europe/Paris'));
    $refuse = true;
    $this->faux = new ServeurEspion(function () use (&$refuse, $demande) {
        return $refuse ? throw EnvoiRefuse::gardeFouServeur('debit', $demande) : ResultatInjection::accepte((string) Str::uuid());
    });
    for ($i = 0; $i < 12; $i++) { // plus que REPORTS_MAX : une attente n'arrête jamais l'inscription
        DB::table('envoi_inscriptions')->where('id', $ins)->update(['prochaine_echeance' => $this->maintenant->format('c')]);
        expect(($this->seq)()->executer($this->ws, $this->maintenant))->toBe([Sequenceur::REPORTE => 1]);
    }
    $echeance = new DateTimeImmutable((string) seqEtat($ins)->prochaine_echeance);
    expect($echeance)->toEqual(new DateTimeImmutable($attendu, new DateTimeZone('Europe/Paris')))
        ->and((int) seqEtat($ins)->reports)->toBe(0)->and(seqEtat($ins)->statut)->toBe('active');
    $refuse = false;
    $this->maintenant = $echeance;
    expect(($this->seq)()->executer($this->ws, $this->maintenant))->toBe([Sequenceur::ENVOYE => 1]);
})->with([
    'délai du serveur' => ['2026-11-16 10:00:00', 60, '2026-11-16 10:01:00'],
    'délai plus long' => ['2026-11-16 10:00:00', 600, '2026-11-16 10:10:00'],
    'sans délai lisible' => ['2026-11-16 10:00:00', null, '2026-11-16 10:01:00'],
    'nul : borné en bas' => ['2026-11-16 10:00:00', 0, '2026-11-16 10:01:00'],
    'démesuré : borné en haut' => ['2026-11-16 10:00:00', 999999, '2026-11-16 11:00:00'],
    'après la fermeture : prochain jour ouvré' => ['2026-11-20 16:59:30', 60, '2026-11-23 09:00:00'],
]);

test('autres garde-fous du serveur (plafond, lien, domaine) : toujours reportés au jour ouvré suivant', function (string $motif) {
    $ins = seqInscrire($this, seqSequence($this, 1), seqFiche($this, 'plafond@zz-client.example.invalid')[1]);
    $this->faux = new ServeurEspion(fn () => throw EnvoiRefuse::gardeFouServeur($motif, 900));
    expect(($this->seq)()->executer($this->ws, $this->maintenant))->toBe([Sequenceur::REPORTE => 1])
        ->and(new DateTimeImmutable((string) seqEtat($ins)->prochaine_echeance))->toEqual($this->maintenant->modify('+1 day'));
})->with(['plafond', 'pause_abus', 'lien_interdit', 'from_interdit']);

/** Séquence de deux étapes au corps donné, destinataire en relance (aucun motif de contenu) : [inscription]. */
function seqRelance(object $t, string $email, string $corps): string
{
    $sid = seqSequence($t, 2);
    DB::table('envoi_sequence_etapes')->where('sequence_id', $sid)->update(['corps' => $corps]);
    [, $contact] = seqFiche($t, $email);
    $ins = seqInscrire($t, $sid, $contact);
    DB::table('envoi_inscriptions_evenements')->insert(['workspace_id' => $t->ws, 'inscription_id' => $ins, 'entreprise_id' => seqEtat($ins)->entreprise_id, 'empreinte_adresse' => seqEtat($ins)->empreinte_adresse, 'evenement' => 'reponse']);

    return $ins;
}

test('ENV-L5B suites : une ancienne attente résolue par un envoi réussi ne fait pas alerter dès le premier refus suivant', function () {
    config(['envoi.liens.mode' => 'avertir', 'envoi.reel_actif' => true, 'envoi.liens.surveillance_active' => true, 'envoi.liens.sonde_active' => false]);
    $ins = seqRelance($this, 'resolue@zz-client.example.invalid', 'Voir https://' . SEQ_DOMAINE . '/offre');
    DB::table('envoi_liens_hotes')->insert(['workspace_id' => $this->ws, 'hote' => SEQ_DOMAINE, 'vu_le' => now(), 'cree_le' => now()->subDays(60)]);
    $avancer = function (string $duree): void {
        $this->maintenant = $this->maintenant->modify($duree);
        $this->travelTo(now()->modify($duree));
    };
    $panne = fn (string $m) => str_starts_with($m, 'envoi.liens_surveillance_en_panne');
    Log::spy();
    seqRejouer($this, $ins);
    expect(seqEtat($ins)->derniere_erreur)->toContain(MotifLien::ControleEnAttente->debut());

    // La surveillance passe, le premier message part : l'attente est résolue.
    $avancer('+2 hours');
    DB::table('envoi_liens_hotes')->where('hote', SEQ_DOMAINE)->update(['non_liste_le' => now(), 'liste_controle_le' => now()]);
    seqRejouer($this, $ins);
    expect(seqMessages($ins)[0]->statut)->toBe('envoye');

    // Trois jours plus tard, surveillance éteinte puis tout juste rallumée : premier refus, pas encore une panne.
    $avancer('+3 days');
    seqRejouer($this, $ins);
    expect(seqMessages($ins))->toHaveCount(1)->and((int) seqEtat($ins)->etape_courante)->toBe(2);
    Log::shouldNotHaveReceived('critical', [Mockery::on($panne), Mockery::any()]);

    // Toujours aucun passage deux heures après : c'en est une.
    $avancer('+2 hours');
    seqRejouer($this, $ins);
    Log::shouldHaveReceived('critical')->withArgs($panne)->once();
});

/**
 * Un ouvrier réserve le message puis gèle ; `$pendant` se passe ; il se réveille avec `$issue`.
 *
 * @return array{0: string, 1: string, 2: string} résultat (ou bilan), inscription, échéance laissée par `$pendant`
 */
function seqGele(object $t, Closure $pendant, Closure $issue): array
{
    [, $c] = seqFiche($t, Str::random(8) . '@zz-client.example.invalid');
    $i = seqInscrire($t, seqSequence($t), $c);
    DB::table('envoi_inscriptions')->where('id', $i)->update(['reports' => Sequenceur::REPORTS_MAX - 1]);
    $echeance = '';
    $serveur = new ServeurEspion(function () use ($pendant, $issue, $i, &$echeance) {
        $pendant($i);
        $echeance = (string) seqEtat($i)->prochaine_echeance;

        return $issue();
    });

    return [json_encode(seqAvecServeur($t, $serveur)->executer($t->ws, $t->maintenant), JSON_THROW_ON_ERROR), $i, $echeance];
}

test('ouvrier gelé puis réveillé : le message parti par un autre ouvrier et l\'échéance de sa relance ne bougent plus', function (Closure $issue, string $resultat) {
    Log::spy();
    [$r, $i, $echeance] = seqGele($this, function (string $i): void {
        $tard = $this->lundi->modify('+2 hours');
        DB::table('envoi_messages')->where('inscription_id', $i)->update(['maj_le' => $this->lundi->modify('-1 minute')->format('c')]); // réservation ancienne pour le second
        $this->maintenant = $tard;
        expect(seqAvecServeur($this, new ServeurEspion(fn () => ResultatInjection::accepte('id-second')))->traiter($this->ws, $i, $tard))->toBe(Sequenceur::ENVOYE);
        $this->maintenant = $this->lundi;
    }, $issue);
    expect($r)->toBe(json_encode([$resultat => 1]))
        ->and(seqMessages($i)[0]->statut)->toBe('envoye')->and(seqMessages($i)[0]->refus)->toBeNull()
        ->and(seqEtat($i)->statut)->toBe('active')->and((int) seqEtat($i)->etape_courante)->toBe(2)->and((int) seqEtat($i)->reports)->toBe(0)->and((int) seqEtat($i)->echecs)->toBe(0)
        ->and(seqEtat($i)->prochaine_echeance)->toBe($echeance)->and(new DateTimeImmutable($echeance))->toBeGreaterThan($this->lundi->modify('+1 day +1 hour'));
    Log::shouldNotHaveReceived('critical');
})->with([
    'refus d\'attente' => [fn () => throw EnvoiRefuse::reservationReprise(), Sequenceur::DEJA],
    'refus net' => [fn () => throw EnvoiRefuse::autreEspace(), Sequenceur::DEJA],
    'refus avant envoi' => [fn () => throw ServeurEnvoiRefuse::motif('garde'), Sequenceur::DEJA],
    'report d\'attente' => [fn () => ResultatInjection::reporte(new DateTimeImmutable('2026-11-17')), Sequenceur::DEJA],
    'report d\'échec' => [fn () => ResultatInjection::reporteEchec(new DateTimeImmutable('2026-11-17')), Sequenceur::DEJA],
    'refus définitif du serveur' => [fn () => throw new RefusDefinitifServeur('5xx'), Sequenceur::DEJA],
    'connexion perdue' => [fn () => throw new RuntimeException('connexion perdue pendant le gel'), Sequenceur::ERREUR],
]);

test('ouvrier gelé puis réveillé : le message repris par un autre ouvrier, en route ou conclu, n\'est plus à lui', function (array $etat, string $statut) {
    [$r, $i, $echeance] = seqGele($this, fn (string $i) => DB::table('envoi_messages')->where('inscription_id', $i)->update($etat), fn () => throw EnvoiRefuse::reservationReprise());
    expect($r)->toBe(json_encode([Sequenceur::DEJA => 1]))->and(seqMessages($i)[0]->statut)->toBe($statut)->and(seqEtat($i)->prochaine_echeance)->toBe($echeance);
})->with(['en route' => [['maj_le' => '2026-11-16 12:00:00+01'], 'reserve'], 'conclu au même instant' => [['statut' => 'envoye'], 'envoye']]);

test('ouvrier gelé puis réveillé : une étape avancée autrement n\'est pas reportée', function () {
    [$r, $i, $echeance] = seqGele(
        $this,
        fn (string $i) => DB::table('envoi_inscriptions')->where('id', $i)->update(['etape_courante' => 2, 'prochaine_echeance' => $this->lundi->modify('+7 days')->format('c')]),
        fn () => throw EnvoiRefuse::toutArreter(),
    );
    expect($r)->toBe(json_encode([Sequenceur::DEJA => 1]))->and(seqEtat($i)->prochaine_echeance)->toBe($echeance);
});

test('ouvrier gelé, opposition lue au réveil : le message déjà parti reste « envoyé », l\'inscription est arrêtée', function () {
    [, $i] = seqGele($this, fn (string $i) => DB::table('envoi_messages')->where('inscription_id', $i)->update(['statut' => 'envoye']), fn () => throw EnvoiRefuse::opposition());
    expect(seqMessages($i)[0]->statut)->toBe('envoye')->and(seqEtat($i)->motif_arret)->toBe('garde:' . EligibiliteAdresse::OPPOSITION);
});

test('message en route chez un ouvrier : un autre passage sans boîte disponible ne le note pas « reporté », le départ se conclut', function () {
    [, $c] = seqFiche($this, 'route@zz-client.example.invalid');
    $i = seqInscrire($this, seqSequence($this), $c);
    $vu = [];
    $serveur = new ServeurEspion(function () use ($i, &$vu) {
        $sansBoite = new Sequenceur(
            $this->faux,
            new LecteurFicheDb,
            $this->composeur,
            new ParametresExpedition(SEQ_DOMAINE, 'from@' . SEQ_DOMAINE, 'ZZ'),
            choixBoite: new ChoixBoite(app(DepotChauffe::class), app(SourceExpeditionDb::class)),
        );
        $vu = [$sansBoite->traiter($this->ws, $i, $this->lundi->modify('+5 minutes')), seqMessages($i)[0]->statut];

        return ResultatInjection::accepte('id-route');
    });
    expect(seqAvecServeur($this, $serveur)->traiter($this->ws, $i, $this->lundi))->toBe(Sequenceur::ENVOYE)->and($vu)->toBe([Sequenceur::REPORTE, 'reserve'])
        ->and(seqMessages($i)[0]->statut)->toBe('envoye')->and((int) seqEtat($i)->etape_courante)->toBe(2);
});

/* ---- E1 : le flux prospection ne lit que les inscriptions « entreprises » ---- */

/** Une inscription active et échue d'une autre population (« personnes » ou « reseau ») : son id. */
function seqInscrireAutre(object $t, string $sequence, string $population, ?DateTimeImmutable $echeance = null): string
{
    $id = (string) Str::uuid();
    $cible = ['personne_id' => random_int(1, 10 ** 9)];
    if ($population === 'reseau') {
        $apporteur = (string) Str::uuid();
        DB::table('reseau_apporteurs')->insert(['id' => $apporteur, 'workspace_id' => $t->ws, 'reference_externe' => 'ref-' . $apporteur, 'type' => 'particulier']);
        $cible = ['reseau_apporteur_id' => $apporteur];
    } else {
        DB::table('envoi_reglages')->insertOrIgnore(['workspace_id' => $t->ws, 'cle' => 'envoi.population_personnes', 'valeur' => 'true', 'auteur' => 'fondateur']);
    }
    DB::table('envoi_inscriptions')->insert($cible + [
        'id' => $id, 'workspace_id' => $t->ws, 'sequence_id' => $sequence, 'population' => $population, 'contact_id' => null, 'entreprise_id' => null,
        'empreinte_adresse' => hash('sha256', $id), 'statut' => 'active', 'prochaine_echeance' => ($echeance ?? $t->maintenant)->format('c'), 'version_figee' => '{}',
    ]);

    return $id;
}

/** La ligne n'a pas bougé et aucun message n'a été réservé. */
function seqIntacte(object $t, string $inscription, array $avant): void
{
    expect((array) DB::table('envoi_inscriptions')->where('id', $inscription)->first())->toBe($avant)
        ->and($avant['statut'])->toBe('active')
        ->and(seqMessages($inscription))->toBe([]);
}

test('inscription_reseau_echue_reste_active_sans_message', function () {
    $id = seqInscrireAutre($this, seqSequence($this), 'reseau');
    $avant = (array) DB::table('envoi_inscriptions')->where('id', $id)->first();

    expect(($this->seq)()->executer($this->ws, $this->maintenant))->toBe([]);
    seqIntacte($this, $id, $avant);
});

test('inscription_personnes_echue_reste_active', function () {
    $id = seqInscrireAutre($this, seqSequence($this), 'personnes');
    $avant = (array) DB::table('envoi_inscriptions')->where('id', $id)->first();

    expect(($this->seq)()->executer($this->ws, $this->maintenant))->toBe([]);
    seqIntacte($this, $id, $avant);
});

test('appel_direct_de_traiter_sur_reseau_ignore', function () {
    $id = seqInscrireAutre($this, seqSequence($this), 'reseau');
    $avant = (array) DB::table('envoi_inscriptions')->where('id', $id)->first();

    expect(($this->seq)()->traiter($this->ws, $id, $this->maintenant))->toBe(Sequenceur::IGNORE);
    seqIntacte($this, $id, $avant);
});

test('cent_inscriptions_reseau_n_affament_pas_les_entreprises', function () {
    $sid = seqSequence($this);
    for ($i = 0; $i < 100; $i++) {
        seqInscrireAutre($this, $sid, 'reseau', $this->maintenant->modify('-1 day'));
    }
    [, $contact] = seqFiche($this, 'a@zz-client.example.invalid');
    $id = seqInscrire($this, $sid, $contact);

    expect(($this->seq)()->executer($this->ws, $this->maintenant, 100))->toBe([Sequenceur::ENVOYE => 1])
        ->and(seqMessages($id))->toHaveCount(1);
});

test('entreprise_inchangee', function () {
    [, $contact] = seqFiche($this, 'a@zz-client.example.invalid');
    $id = seqInscrire($this, seqSequence($this), $contact);

    expect(($this->seq)()->executer($this->ws, $this->maintenant))->toBe([Sequenceur::ENVOYE => 1])
        ->and(DB::table('envoi_inscriptions')->where('id', $id)->value('population'))->toBe('entreprises')
        ->and((int) DB::table('envoi_inscriptions')->where('id', $id)->value('etape_courante'))->toBe(2)
        ->and(seqMessages($id))->toHaveCount(1);
});

/* ---- E1b : équité entre séquences dans la sélection du cycle ---- */

/**
 * Des inscriptions « entreprises » actives et échues (fiches absentes : seule la sélection est observée).
 * `$minutes` : ancienneté de chaque échéance, dans l'ordre d'insertion.
 *
 * @param  list<int>  $minutes
 * @return list<string> les identifiants, dans le même ordre
 */
function seqEchues(object $t, string $sequence, array $minutes): array
{
    $lignes = [];
    foreach ($minutes as $m) {
        $id = (string) Str::uuid();
        $lignes[] = [
            'id' => $id, 'workspace_id' => $t->ws, 'sequence_id' => $sequence, 'contact_id' => random_int(1, 10 ** 12), 'entreprise_id' => random_int(1, 10 ** 12),
            'empreinte_adresse' => hash('sha256', $id), 'prochaine_echeance' => $t->maintenant->modify("-{$m} minutes")->format('c'), 'version_figee' => '{}',
        ];
    }
    DB::table('envoi_inscriptions')->insert($lignes);

    return array_column($lignes, 'id');
}

/** Lance un cycle et rend les inscriptions retenues par la sélection, dans l'ordre où le cycle les prend. */
function seqOrdreDuCycle(object $t, int $limite = 100): array
{
    $ordre = [];
    DB::listen(function ($q) use (&$ordre): void {
        if (str_contains($q->sql, "= 'pause'")) { // relecture de la pause, faite une fois avant chaque inscription
            $ordre[] = $q->bindings[1];
        }
    });
    ($t->seq)()->executer($t->ws, $t->maintenant, $limite);

    return $ordre;
}

test('une_seule_campagne_ordre_inchange', function () {
    $minutes = [5, 40, 1, 90, 12, 33, 2];
    $ids = seqEchues($this, seqSequence($this), $minutes);
    $attendu = array_combine($ids, $minutes);
    arsort($attendu); // la plus ancienne échéance d'abord

    expect(seqOrdreDuCycle($this))->toBe(array_keys($attendu));
});

test('campagne_a_500_echues_campagne_b_10_echues_b_passe_dans_le_meme_cycle', function () {
    $a = seqEchues($this, seqSequence($this), range(1000, 1499)); // toutes plus anciennes que celles de B
    $b = seqEchues($this, seqSequence($this), range(1, 10));

    $ordre = seqOrdreDuCycle($this);

    expect(array_intersect($b, $ordre))->toHaveCount(10)
        ->and(array_intersect($a, $ordre))->toHaveCount(90);
});

test('sequence_en_pause_toujours_sautee', function () {
    $pause = seqSequence($this);
    seqEchues($this, $pause, range(100, 119));
    DB::table('envoi_sequences_gestes')->insert(['workspace_id' => $this->ws, 'sequence_id' => $pause, 'geste' => 'pause', 'auteur' => 'test']);
    $actives = seqEchues($this, seqSequence($this), [3, 2, 1]);

    expect(seqOrdreDuCycle($this))->toBe($actives);
});

test('limite_de_100_respectee', function () {
    $a = seqEchues($this, seqSequence($this), range(1000, 1079));
    $b = seqEchues($this, seqSequence($this), range(1, 80));

    $ordre = seqOrdreDuCycle($this);

    expect($ordre)->toHaveCount(100)
        ->and(array_intersect($a, $ordre))->toHaveCount(50)
        ->and(array_intersect($b, $ordre))->toHaveCount(50);
});

test('sequence_courte_rend_ses_places_aux_autres', function () {
    $a = seqEchues($this, seqSequence($this), range(1000, 1199));
    $b = seqEchues($this, seqSequence($this), range(1, 10));
    $c = seqEchues($this, seqSequence($this), range(500, 699));

    $ordre = seqOrdreDuCycle($this);

    expect($ordre)->toHaveCount(100)
        ->and(array_intersect($a, $ordre))->toHaveCount(45)
        ->and(array_intersect($b, $ordre))->toHaveCount(10)
        ->and(array_intersect($c, $ordre))->toHaveCount(45);
});

test('plus_de_sequences_que_de_places_les_plus_anciennes_d_abord', function () {
    [$recente] = seqEchues($this, seqSequence($this), [1]);
    [$ancienne] = seqEchues($this, seqSequence($this), [90, 80]);
    [$moyenne] = seqEchues($this, seqSequence($this), [40]);

    expect(seqOrdreDuCycle($this, 2))->toBe([$ancienne, $moyenne])->not->toContain($recente);
});

test('echeances_egales_ordre_stable_et_futures_ignorees', function () {
    $ids = seqEchues($this, seqSequence($this), [5, 5, 5, 5, 5]);
    DB::table('envoi_inscriptions')->where('id', $ids[4])->update(['prochaine_echeance' => $this->maintenant->modify('+5 minutes')->format('c')]);
    $attendu = array_slice($ids, 0, 4);
    sort($attendu);

    expect(seqOrdreDuCycle($this))->toBe($attendu);
});

test('demande_de_validation_ne_prend_aucune_place', function () {
    $a = seqEchues($this, seqSequence($this), [90, 80, 70]);
    $b = seqEchues($this, seqSequence($this), [10]);
    $evenement = DB::table('envoi_evenements')->insertGetId([
        'workspace_id' => $this->ws, 'boite' => 'zz-boite', 'uid_validity' => 1, 'uid' => 1, 'empreinte_message' => hash('sha256', 'zz-message'),
        'classe' => 'validation_demandee', 'statut' => 'a_rattacher', 'empreinte_expediteur' => hash('sha256', 'zz-expediteur'), 'recu_le' => $this->maintenant->format('c'),
    ]);
    DB::table('envoi_validations')->insert(['workspace_id' => $this->ws, 'evenement_id' => $evenement, 'inscription_id' => $a[0], 'filtre' => 'zz-filtre']);

    expect(seqOrdreDuCycle($this, 2))->toBe([$a[1], $b[0]]);
});

test('sequences_d_un_autre_espace_jamais_lues', function () {
    $autre = (object) ['ws' => AuteurRegistre::espace('zz-envoi-e1b-autre'), 'maintenant' => $this->maintenant];
    WorkspaceContext::run($autre->ws, fn () => seqEchues($autre, seqSequence($autre), [500, 400]));
    $ici = seqEchues($this, seqSequence($this), [2, 1]);

    expect(seqOrdreDuCycle($this))->toBe($ici);
});

/* ───────── Recette D4 : un domaine trop récent fait attendre, il n'use pas les dix reports ───────── */

test('D4 : douze jours ouvrés sur un domaine trop récent : l’inscription attend sans compteur, puis part quand il a l’âge', function () {
    DB::table('envoi_domaines')->where('workspace_id', $this->ws)->update(['achete_le' => $this->lundi->modify('-1 day')->format('Y-m-d')]);
    $sid = seqSequence($this, 1);
    [, $c] = seqFiche($this, 'jeune@zz-client.example.invalid');
    $ins = seqInscrire($this, $sid, $c);

    foreach ([0, 1, 2, 3, 4, 7, 8, 9, 10, 11, 14, 15] as $jour) {
        $this->maintenant = $this->lundi->modify("+{$jour} days");
        expect(($this->seq)()->executer($this->ws, $this->maintenant))->toBe([Sequenceur::REPORTE => 1], "jour +{$jour}");
    }
    expect(seqEtat($ins)->statut)->toBe('active')
        ->and((int) seqEtat($ins)->reports)->toBe(0)
        ->and($this->faux->appels)->toBe(0);

    $this->maintenant = $this->lundi->modify('+21 days');
    expect(($this->seq)()->executer($this->ws, $this->maintenant))->toBe([Sequenceur::ENVOYE => 1]);
});

/** Une séquence de CAMPAGNE sur une liste faite de ces entreprises ; `$famille` : la campagne d'origine d'une copie « pour les nouveaux ». */
function seqSequenceDeCampagne(object $t, array $entreprises, ?string $famille = null): array
{
    $liste = (int) DB::table('listes_manuelles')->insertGetId(['workspace_id' => $t->ws, 'nom' => 'Liste ' . Str::random(6)]);
    foreach ($entreprises as $e) {
        DB::table('listes_manuelles_membres')->insert(['workspace_id' => $t->ws, 'liste_id' => $liste, 'company_id' => $e, 'origine' => 'coche']);
    }
    $campagne = app(DepotCampagnes::class)->creer($t->ws, 'Campagne fictive', ['type' => 'liste', 'reference' => (string) $liste, 'libelle' => 'Cible fictive'], [], 2, [], 'le fondateur', [], $famille);
    foreach ([2 => 'a_valider', 3 => 'programmee'] as $version => $statut) {
        DB::table('envoi_campagnes')->where('id', $campagne)->update(['statut' => $statut, 'version' => $version]);
    }
    $sequence = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $sequence, 'workspace_id' => $t->ws, 'nom' => 'Séquence de campagne', 'fenetre_debut' => 9, 'fenetre_fin' => 17, 'campagne_id' => $campagne]);
    foreach ([0, 2] as $i => $delai) { // le texte nomme la campagne : « déjà reçu CE message » ne joue jamais ici
        DB::table('envoi_sequence_etapes')->insert(['workspace_id' => $t->ws, 'sequence_id' => $sequence, 'rang' => $i + 1, 'delai_jours_ouvres' => $delai,
            'sujet' => 'Sujet ' . substr($campagne, 0, 8) . ' étape ' . ($i + 1), 'corps' => 'Corps ' . substr($campagne, 0, 8) . ' étape ' . ($i + 1)]);
    }
    // Chemin légal du lancement : lien, préparation terminée, « en cours », puis la reprise de la séquence.
    DB::table('envoi_campagnes')->where('id', $campagne)->update(['sequence_id' => $sequence, 'version' => 4]);
    DB::table('envoi_campagnes_materialisations')->insert(['campagne_id' => $campagne, 'workspace_id' => $t->ws, 'sequence_id' => $sequence]);
    DB::table('envoi_campagnes_materialisations')->where('campagne_id', $campagne)->update(['etat' => 'terminee', 'terminee_le' => now(), 'compteurs' => '{"inscrits":1,"membres":1,"retenus":1}']);
    DB::table('envoi_campagnes')->where('id', $campagne)->update(['statut' => 'en_cours', 'version' => 5]);
    DB::table('envoi_sequences_gestes')->insert(['workspace_id' => $t->ws, 'sequence_id' => $sequence, 'geste' => 'reprise', 'auteur' => 'campagne:lancer']);

    return [$campagne, $sequence];
}

/** Un message d'une autre séquence est parti à cette fiche, à cette date (ligne au registre). */
function seqDejaSollicitee(object $t, string $sequence, string $campagne, int $entreprise, int $contact, DateTimeImmutable $le): void
{
    $depart = (string) Str::uuid();
    DB::table('envoi_departs')->insert(['id' => $depart, 'workspace_id' => $t->ws, 'user_id' => AuteurRegistre::pour($t->ws), 'cle_depart' => 'zz-' . $depart,
        'empreinte_destinataire' => hash('sha256', 'd' . $depart), 'empreinte_message' => hash('sha256', 'm' . $depart), 'issue' => 'parti']);
    DB::table('envoi_registre_envois')->insert(['workspace_id' => $t->ws, 'depart_id' => $depart, 'empreinte_destinataire' => hash('sha256', 'd' . $depart),
        'parti_le' => $le->format('c'), 'origine' => 'campagne', 'entreprise_id' => $entreprise, 'contact_id' => $contact,
        'campagne_id' => $campagne, 'sequence_id' => $sequence, 'inscription_id' => (string) Str::uuid(), 'etape' => 1]);
}

test('au départ du premier message : sollicitée entre-temps par une autre campagne, ou déjà servie par la même famille : arrêt, rien ne part', function (bool $memeFamille, string $motif) {
    [$entreprise, $contact] = seqFiche($this, 'b@zz-client.example.invalid');
    [$ancienne, $avant] = seqSequenceDeCampagne($this, [$entreprise]);
    [, $sid] = seqSequenceDeCampagne($this, [$entreprise], $memeFamille ? $ancienne : null);
    $ins = seqInscrire($this, $sid, $contact);
    seqDejaSollicitee($this, $avant, $ancienne, $entreprise, $contact, $this->lundi->modify($memeFamille ? '-400 days' : '-5 days'));

    expect(($this->seq)()->executer($this->ws, $this->maintenant))->toBe([Sequenceur::ARRETEE => 1]);
    expect(seqEtat($ins)->motif_arret)->toBe($motif)->and(seqMessages($ins))->toBe([])
        ->and(DB::table('envoi_inscriptions_evenements')->where('workspace_id', $this->ws)->count())->toBe(0);
})->with([
    'autre campagne' => [false, 'garde:sollicitee_recemment'],
    'même famille' => [true, 'garde:deja_recu_campagne'],
]);

test('au départ : la relance à 3 jours part, même si une autre campagne a écrit entre-temps ; au-delà du délai, le premier message part', function () {
    [$entreprise, $contact] = seqFiche($this, 'c@zz-client.example.invalid');
    [$ancienne, $avant] = seqSequenceDeCampagne($this, [$entreprise]);
    [, $sid] = seqSequenceDeCampagne($this, [$entreprise]);
    $ins = seqInscrire($this, $sid, $contact);
    seqDejaSollicitee($this, $avant, $ancienne, $entreprise, $contact, $this->lundi->modify('-91 days'));

    expect(($this->seq)()->executer($this->ws, $this->maintenant))->toBe([Sequenceur::ENVOYE => 1]);
    seqDejaSollicitee($this, $avant, $ancienne, $entreprise, $contact, $this->lundi->modify('+1 day'));
    $this->maintenant = $this->lundi->modify('+3 days');

    expect(($this->seq)()->executer($this->ws, $this->maintenant))->toBe([Sequenceur::ENVOYE => 1])->and(seqMessages($ins))->toHaveCount(2);
});

test('au départ, dans la MÊME campagne : la même personne sous deux fiches, ou deux fiches fusionnées depuis : un seul message', function (bool $personne) {
    [$e1, $c1] = seqFiche($this, 'd1@zz-client.example.invalid');
    [$e2, $c2] = seqFiche($this, 'd2@zz-client.example.invalid');
    [, $sid] = seqSequenceDeCampagne($this, [$e1, $e2]);
    $ins = [seqInscrire($this, $sid, $c1), seqInscrire($this, $sid, $c2)];
    $personne ? DB::table('contacts')->whereIn('id', [$c1, $c2])->update(['person_key' => 'zz-meme-personne'])
        : DB::table('fusions_fiches')->insert(['workspace_id' => $this->ws, 'garde_id' => $e1, 'absorbee_id' => $e2, 'motif' => 'nom_cp', 'mode' => 'manuel', 'absorbee_supprimee_le' => now()]);

    expect(($this->seq)()->executer($this->ws, $this->maintenant))->toEqualCanonicalizing([Sequenceur::ENVOYE => 1, Sequenceur::ARRETEE => 1]);
    expect(array_filter(array_map(fn (string $i): ?string => seqEtat($i)->motif_arret, $ins)))->toHaveCount(1)->toContain('garde:deja_recu_campagne')
        ->and(DB::table('envoi_inscriptions_evenements')->where('workspace_id', $this->ws)->count())->toBe(0);
})->with(['même personne' => true, 'fiches fusionnées' => false]);

test('au départ : un premier message vers la même entreprise est EN ROUTE par une autre campagne : on attend, rien ne part ; l\'issue connue, on tranche', function (bool $parti) {
    [$entreprise, $c1] = seqFiche($this, 'e1@zz-client.example.invalid');
    [, $c2] = seqFiche($this, 'e2@zz-client.example.invalid', $entreprise);
    [, $s1] = seqSequenceDeCampagne($this, [$entreprise]);
    [, $s2] = seqSequenceDeCampagne($this, [$entreprise]);
    [$i1, $i2] = [seqInscrire($this, $s1, $c1), seqInscrire($this, $s2, $c2)];
    $vu = null;
    $serveur = new ServeurEspion(function () use ($i2, $parti, &$vu) {
        $vu = [($this->seq)()->traiter($this->ws, $i2, $this->lundi), $this->faux->appels, seqEtat($i2)->statut, (int) seqEtat($i2)->reports, seqMessages($i2)];

        return $parti ? ResultatInjection::accepte('id-en-route') : throw new RefusDefinitifServeur('5xx');
    });

    seqAvecServeur($this, $serveur)->traiter($this->ws, $i1, $this->lundi);

    expect($vu)->toBe([Sequenceur::DEJA, 0, 'active', 0, []])->and(new DateTimeImmutable((string) seqEtat($i2)->prochaine_echeance))->toBeGreaterThan($this->lundi);
    $this->maintenant = $this->lundi->modify('+2 hours');
    expect(($this->seq)()->executer($this->ws, $this->maintenant))->toBe([$parti ? Sequenceur::ARRETEE : Sequenceur::ENVOYE => 1])
        ->and(seqEtat($i2)->motif_arret)->toBe($parti ? 'garde:sollicitee_recemment' : null);
})->with(['il est parti' => true, 'il est refusé' => false]);
