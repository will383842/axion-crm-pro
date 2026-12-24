<?php

/* Envoi PR-8 — le séquenceur et le registre des départs. Données FICTIVES (`*.example.test`), faux serveur, aucun réseau, aucun envoi réel. */

use App\Crm\FichesProtegees;
use App\Envoi\Contrat\MessageAEnvoyer;
use App\Envoi\Contrat\ResultatInjection;
use App\Envoi\Contrat\ServeurEnvoi;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\Exceptions\EnvoiRefuse;
use App\Envoi\Exceptions\InjectionIncertaine;
use App\Envoi\Exceptions\RefusDefinitifServeur;
use App\Envoi\JourEnvoi;
use App\Envoi\Message\ComposeurMessage;
use App\Envoi\Message\SignatureDkim;
use App\Envoi\PasserelleLocale;
use App\Envoi\Registre\LectureRegistre;
use App\Envoi\Sequence\ComposeurSequence;
use App\Envoi\Sequence\ComposeurSequenceMessage;
use App\Envoi\Sequence\DemandeComposition;
use App\Envoi\Sequence\Inscriptions;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Envoi\Sequence\ParametresExpedition;
use App\Envoi\Sequence\Sequenceur;
use App\Envoi\Simulateur\FauxServeurEnvoi;
use App\Models\User;
use App\Socle\Espace\FonctionsEspace;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Tests\Support\AuteurRegistre;
use Tests\Support\DoublonsFixtures as F;
use Tests\Support\ServeurEspion;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->group('envoi');

const SRG_DOMAINE = 'zz-srg.example.test';
const SRG_ADRESSE = 'dest@client.example.test';

beforeEach(function () {
    config(['envoi.cle_empreinte_personnes' => 'cle-fictive-de-test-0123456789-abcdef']);
    $this->ws = F::espace('zz-srg');
    $this->auteur = AuteurRegistre::pour($this->ws);
    $this->t = new DateTimeImmutable('2026-11-16 10:00:00', new DateTimeZone('Europe/Paris'));
    FonctionsEspace::regler($this->ws, 'federations', true);
    (new DepotSocleDb)->eteindreTemoins($this->ws, 'test-srg');
    WorkspaceContext::set($this->ws);
    DB::table('envoi_domaines')->insert(['workspace_id' => $this->ws, 'nom' => SRG_DOMAINE, 'achete_le' => '2026-01-01']);
    $avant = $this->t->modify('-3 days')->format('c');
    $e = F::fiche($this->ws, 'ZZ Entreprise', ['country_code' => 'FR', 'first_info_at' => $avant]);
    F::lier($this->ws, $e, F::tag($this->ws, FichesProtegees::TAG_FEDERATIONS));
    $this->contact = (int) DB::table('contacts')->insertGetId(['workspace_id' => $this->ws, 'company_id' => $e, 'first_name' => 'Alix', 'last_name' => 'Test', 'email' => SRG_ADRESSE, 'email_status' => 'valid', 'created_at' => $avant, 'first_info_at' => $avant]);
    DB::table('envoi_verdicts_adresse')->insert(['workspace_id' => $this->ws, 'empreinte_adresse' => ListeSuppression::empreinte(SRG_ADRESSE), 'verdict' => 'valide', 'verifie_le' => $this->t->modify('-2 days')->format('c'), 'source' => 'test']);
    $this->faux = new FauxServeurEnvoi;
    $this->ins = srgInscrire($this);
});
afterEach(fn () => WorkspaceContext::clear());

/** Une séquence d'une étape (même texte à chaque appel : c'est donc LE MÊME message) et l'inscription du contact. */
function srgInscrire(object $t, string $sujet = 'Objet', string $corps = 'Bonjour {{prenom|vous}}'): string
{
    $sid = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $sid, 'workspace_id' => $t->ws, 'nom' => 'ZZ', 'fenetre_debut' => 9, 'fenetre_fin' => 17]);
    DB::table('envoi_sequence_etapes')->insert(['workspace_id' => $t->ws, 'sequence_id' => $sid, 'rang' => 1, 'delai_jours_ouvres' => 0, 'sujet' => $sujet, 'corps' => $corps]);

    return (new Inscriptions(new LecteurFicheDb))->inscrire($t->ws, $sid, $t->contact, $t->t);
}

/** La vraie passerelle devant le faux serveur. */
function srgPasserelle(object $t): PasserelleLocale
{
    return new PasserelleLocale($t->faux, new DepotSocleDb, true, 300, fn () => $t->t, $t->ws, 300, fn () => WorkspaceContext::current());
}

/** Un tour du séquenceur ; sans serveur fourni : la vraie passerelle devant le faux serveur. */
function srgTour(object $t, ?ServeurEnvoi $serveur = null, ?ComposeurSequence $composeur = null): array
{
    $jour = $t->t->format('c');
    DB::table('envoi_domaines')->where('workspace_id', $t->ws)->update(['dmarc_verifie_le' => $jour, 'spf_verifie_le' => $jour, 'dkim_verifie_le' => $jour]);
    $composeur ??= new class implements ComposeurSequence
    {
        public function composer(DemandeComposition $d): string
        {
            return "Message-ID: {$d->messageId}\r\n\r\n{$d->corps}";
        }
    };
    $serveur ??= srgPasserelle($t);

    return (new Sequenceur($serveur, new LecteurFicheDb, $composeur, new ParametresExpedition(SRG_DOMAINE, 'from@' . SRG_DOMAINE, 'ZZ SAS')))->executer($t->ws, $t->t);
}

function srgIssue(string $ins): ?string
{
    return DB::table('envoi_departs')->where('cle_depart', 'seq-' . $ins . '-1')->value('issue');
}

/** Rejoue l'étape comme après un plantage avant la conclusion, deux heures plus tard. */
function srgRejouer(object $t): void
{
    DB::table('envoi_messages')->where('inscription_id', $t->ins)->update(['statut' => 'reserve']);
    DB::table('envoi_inscriptions')->where('id', $t->ins)->update(['statut' => 'active', 'motif_arret' => null, 'etape_courante' => 1]);
    $t->t = $t->t->modify('+2 hours');
}

test('temps C : départ parti, puis contenu chiffré, puis registre, et le texte se relit par la porte du registre', function () {
    $ordre = [];
    DB::listen(function ($q) use (&$ordre) {
        if (preg_match('/^(update "envoi_departs"|insert into "(?:envoi_contenus_envoyes|envoi_registre_envois)")/', $q->sql, $m) === 1) {
            $ordre[] = $m[1];
        }
    });
    expect(srgTour($this))->toBe([Sequenceur::ENVOYE => 1])
        ->and($ordre)->toBe(['update "envoi_departs"', 'insert into "envoi_contenus_envoyes"', 'insert into "envoi_registre_envois"']);

    $r = DB::table('envoi_registre_envois')->sole();
    $c = DB::table('envoi_contenus_envoyes')->sole();
    expect(srgIssue($this->ins))->toBe('parti')
        ->and($r->contenu_id)->toBe($c->id)->and($r->origine)->toBe('sequence')->and($r->inscription_id)->toBe($this->ins)->and((int) $r->contact_id)->toBe($this->contact)
        ->and($c->texte_chiffre)->not->toContain('Alix')
        ->and(DB::table('envoi_departs')->value('user_id'))->toBe($this->auteur);
    Gate::before(fn () => true);
    $lu = app(LectureRegistre::class)->lire(User::findOrFail($this->auteur), $this->ws, $c->id, SRG_ADRESSE, 'test');
    expect($lu['objet'])->toBe('Objet')->and($lu['texte'])->toBe('Bonjour Alix');
});

test('le registre garde EXACTEMENT l objet et le texte partis, même quand une valeur a laissé sa place au repli', function (string $societe, string $objet, string $texte) {
    config(['envoi.cle_desinscription' => str_repeat('k', 40), 'envoi.desinscription_hote' => 'app', 'envoi.desinscription_hotes' => ['app' => 'https://app.example.test', 'api' => 'https://api.example.test']]);
    DB::table('envoi_inscriptions')->where('id', $this->ins)->update(['statut' => 'arretee', 'motif_arret' => 'test']);
    DB::table('companies')->where('workspace_id', $this->ws)->update(['denomination' => $societe]);
    srgInscrire($this, 'Pour {{organisation|vous}}', "Bonjour {{prenom|vous}},\nIci axion-ia.com {{organisation|votre société}}");
    $parti = null;
    $espion = new ServeurEspion(function (MessageAEnvoyer $m) use (&$parti): ResultatInjection {
        $parti = $m->corps;

        return ResultatInjection::accepte('sim-1');
    });
    $composeur = new ComposeurSequenceMessage(new ComposeurMessage(SRG_DOMAINE, null, SignatureDkim::Serveur), ['raison_sociale' => 'ZZ', 'forme' => 'SAS', 'adresse_postale' => '1 rue Exemple', 'bloc_information' => 'Article 14.']);

    expect(srgTour($this, $espion, $composeur))->toBe([Sequenceur::ENVOYE => 1]);
    // Relu dans le message remis au serveur : l'en-tête, puis la partie texte avant le pied.
    expect(preg_match('/^Subject: (.*)\r$/m', $parti, $s))->toBe(1)
        ->and(preg_match('~text/plain.*?\r\n\r\n(.*?)\r\n\r\n--~s', $parti, $c))->toBe(1);
    $envoye = ['objet' => $s[1], 'texte' => str_replace("\r\n", "\n", quoted_printable_decode($c[1]))];
    expect($envoye)->toBe(['objet' => $objet, 'texte' => $texte]);

    Gate::before(fn () => true);
    $lu = app(LectureRegistre::class)->lire(User::findOrFail($this->auteur), $this->ws, DB::table('envoi_registre_envois')->sole()->contenu_id, SRG_ADRESSE, 'test');
    expect(['objet' => $lu['objet'], 'texte' => $lu['texte']])->toBe($envoye);
})->with([
    'valeur écartée' => ['.NET Conseil', 'Pour vous', "Bonjour Alix,\nIci axion-ia.com votre société"],
    'témoin : valeur gardée' => ['ZZ Conseil', 'Pour ZZ Conseil', "Bonjour Alix,\nIci axion-ia.com ZZ Conseil"],
]);

test('2 tours = 1 envoi : second tour sans effet, puis reprise après plantage conclue par le REGISTRE sans rappeler le serveur', function () {
    $espion = new ServeurEspion(fn (): ResultatInjection => ResultatInjection::accepte('sim-1'));   // ne sait PAS dire « déjà accepté »
    expect(srgTour($this, $espion))->toBe([Sequenceur::ENVOYE => 1])->and(srgTour($this, $espion))->toBe([]);

    srgRejouer($this);
    expect(srgTour($this, $espion))->toBe([Sequenceur::ENVOYE => 1])
        ->and($espion->appels)->toBe(1)
        ->and(DB::table('envoi_messages')->value('statut'))->toBe('envoye')
        ->and(DB::table('envoi_registre_envois')->count())->toBe(1);
});

/** Un tour qui plante APRÈS `$avant` et avant la conclusion ; puis le prénom change et deux heures passent. */
function srgPlanter(object $t, Closure $avant): void
{
    expect(srgTour($t, new ServeurEspion(function (MessageAEnvoyer $m) use ($avant): never {
        $avant($m);
        throw new RuntimeException('plantage');
    })))->toBe([Sequenceur::ERREUR => 1])->and(DB::table('envoi_messages')->value('statut'))->toBe('reserve');
    DB::table('contacts')->where('id', $t->contact)->update(['first_name' => 'Camille']);
    $t->t = $t->t->modify('+2 hours');
}

test('reprise d\'un message déjà accepté : le registre ne garde AUCUN texte (jamais celui recomposé avec le prénom du moment)', function (string $cas) {
    srgPlanter($this, function (MessageAEnvoyer $m) use ($cas): void {
        if ($cas === 'passerelle') {
            srgPasserelle($this)->injecter($m);

            return;
        }
        $this->faux->injecter($m);   // le serveur a accepté, la passerelle ne l'a pas noté : il dédoublonne au rejeu
        if ($cas === 'reservee') {
            (new DepotSocleDb)->reserverInjection($this->ws, JourEnvoi::de($this->t), $m->cleIdempotence, $this->t);
        }
    });
    expect(srgTour($this))->toBe([Sequenceur::ENVOYE => 1])
        ->and($this->faux->etat()->injectes)->toBe(1)   // un seul message parti
        ->and(srgIssue($this->ins))->toBe('parti')
        ->and(DB::table('envoi_registre_envois')->sole()->contenu_id)->toBeNull()
        ->and(DB::table('envoi_contenus_envoyes')->count())->toBe(0);
})->with(['passerelle', 'reservee', 'serveur seul']);

test('le serveur vient VRAIMENT d\'être appelé (plantage avant l\'appel, ou report) : le texte parti est consigné', function (bool $plantage) {
    if ($plantage) {
        srgPlanter($this, fn () => null);
    } else {
        $this->faux->pause();
        expect(srgTour($this))->toBe([Sequenceur::REPORTE => 1]);
        $this->faux->reprise();
        DB::table('contacts')->where('id', $this->contact)->update(['first_name' => 'Camille']);
        $this->t = $this->t->modify('+1 day');
    }
    expect(srgTour($this))->toBe([Sequenceur::ENVOYE => 1]);
    Gate::before(fn () => true);
    $lu = app(LectureRegistre::class)->lire(User::findOrFail($this->auteur), $this->ws, DB::table('envoi_registre_envois')->sole()->contenu_id, SRG_ADRESSE, 'test');
    expect($lu['texte'])->toBe('Bonjour Camille');
})->with(['plantage avant l\'appel' => [true], 'report puis envoi' => [false]]);

test('espace sans propriétaire : rien ne part ni ne se réserve, même si un AUTRE espace en a un', function () {
    AuteurRegistre::espace('zz-srg-autre');
    DB::table('model_has_roles')->where('team_id', $this->ws)->delete();

    expect(srgTour($this))->toBe([Sequenceur::ERREUR => 1])
        ->and($this->faux->appels)->toBe(0)
        ->and(DB::table('envoi_messages')->count())->toBe(0)
        ->and(DB::table('envoi_departs')->count())->toBe(0);
});

test('GardeDepart : le même message par une AUTRE séquence est refusé avant toute réservation', function () {
    srgTour($this);
    $autre = srgInscrire($this);

    expect(srgTour($this))->toBe([Sequenceur::ARRETEE => 1])
        ->and($this->faux->appels)->toBe(1)
        ->and(DB::table('envoi_inscriptions')->where('id', $autre)->value('motif_arret'))->toBe('garde:deja_recu')
        ->and(DB::table('envoi_messages')->where('inscription_id', $autre)->exists())->toBeFalse()
        ->and(srgIssue($autre))->toBeNull();
});

test('arrêter n\'abandonne JAMAIS un départ : issue incertaine, refus 5xx, STOP après un report', function (string $motif) {
    $premier = srgTour($this, new ServeurEspion(fn () => throw match ($motif) {
        'issue_incertaine' => new InjectionIncertaine(new RuntimeException('coupure')),
        'garde:refus_definitif_du_serveur' => new RefusDefinitifServeur('550'),
        'garde:opposition' => EnvoiRefuse::toutArreter(),
    }));
    expect($premier)->not->toHaveKey(Sequenceur::ERREUR);
    if ($motif === 'garde:opposition') {   // le STOP arrive après un premier report
        $this->t = $this->t->modify('+1 day');
        srgTour($this, new ServeurEspion(fn () => throw EnvoiRefuse::opposition()));
    }
    expect(DB::table('envoi_inscriptions')->where('id', $this->ins)->value('motif_arret'))->toBe($motif)
        ->and(srgIssue($this->ins))->toBe('en_cours');

    // Et la place tient : le même message par une autre séquence ne part pas.
    $this->t = $this->t->modify('+1 day');
    $autre = srgInscrire($this);
    $espion = new ServeurEspion(fn (MessageAEnvoyer $m): ResultatInjection => ResultatInjection::accepte('sim-2'));
    srgTour($this, $espion);
    expect($espion->appels)->toBe(0)->and(srgIssue($autre))->toBeNull();
})->with(['issue_incertaine', 'garde:refus_definitif_du_serveur', 'garde:opposition']);

test('seul un refus CERTAIN avant envoi, à la première tentative, abandonne le départ (motif écrit)', function () {
    srgTour($this, new ServeurEspion(fn () => throw EnvoiRefuse::opposition()));

    expect(srgIssue($this->ins))->toBe('abandonne')->and(DB::table('envoi_departs')->value('motif_abandon'))->toBe('opposition');
});

test('sans clé d\'empreinte : refus fermé, rien ne part ni ne se réserve', function () {
    config(['envoi.cle_empreinte_personnes' => '']);

    expect(srgTour($this))->toBe([Sequenceur::ERREUR => 1])
        ->and($this->faux->appels)->toBe(0)->and(DB::table('envoi_messages')->count())->toBe(0);
});

test('envoi:registre-rattraper : deux passages donnent le même nombre, sans texte, sans adresse dans la sortie', function (bool $departReserve) {
    srgTour($this);
    // Message parti AVANT le registre (ou écriture du registre en panne) : on retire les lignes, déclencheurs d'ajout seul suspendus.
    DB::statement('SET session_replication_role = replica');
    DB::table('envoi_registre_envois')->delete();
    DB::table('envoi_contenus_envoyes')->delete();
    $departReserve ? DB::table('envoi_departs')->update(['issue' => 'en_cours']) : DB::table('envoi_departs')->delete();
    DB::statement('SET session_replication_role = origin');

    foreach ([1, 2] as $passage) {
        expect(Artisan::call('envoi:registre-rattraper', ['workspace' => $this->ws]))->toBe(0)
            ->and(Artisan::output())->toContain(($passage === 1 ? 1 : 0) . ' départ(s)')->not->toContain('@')
            ->and(DB::table('envoi_registre_envois')->count())->toBe(1)
            ->and(DB::table('envoi_departs')->where('issue', 'parti')->count())->toBe(1);
    }
    expect(DB::table('envoi_registre_envois')->value('contenu_id'))->toBeNull()
        ->and(DB::table('envoi_contenus_envoyes')->count())->toBe(0)
        ->and(app(LectureRegistre::class)->dejaRecu($this->ws, SRG_ADRESSE, (string) DB::table('envoi_departs')->value('empreinte_message')))->toBeTrue();
})->with(['envoyé avant le registre' => [false], 'écriture du temps C en panne' => [true]]);

test('envoi:registre-rattraper : adresse changée depuis l\'envoi, rien n\'est inventé, la ligne est signalée', function () {
    DB::table('envoi_messages')->insert(['workspace_id' => $this->ws, 'inscription_id' => $this->ins, 'etape' => 1, 'statut' => 'envoye', 'message_id' => '<a@' . SRG_DOMAINE . '>']);
    DB::table('contacts')->where('id', $this->contact)->update(['email' => 'autre@client.example.test']);

    expect(Artisan::call('envoi:registre-rattraper'))->toBe(1)->and(Artisan::output())->toContain('1 à vérifier')
        ->and(DB::table('envoi_departs')->count())->toBe(0);
});
