<?php

namespace Tests\Feature\Envoi;

use App\Envoi\Desinscription\EnregistrerOpposition;
use App\Envoi\Reponses\EchangesEnvoyes;
use App\Envoi\Reponses\RefusDeRepondre;
use App\Envoi\Reponses\ServiceReponses;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Closure;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use PDO;
use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;
use Tests\Support\DoublonsFixtures as F;

/**
 * Avant l'ouverture des envois — le départ d'une réponse se réserve dans la MÊME transaction que le contrôle d'opposition. Aucun écran ne
 * l'appelle encore, aucun envoi. Fixtures fictives (exemple.test).
 */
uses(BaseRoutesEnvoi::class)->group('envoi');

const DEP_REPOND = 'alex.depart+salon@exemple.test';

beforeEach(function () {
    $this->ws = $this->espace(true);
    $this->owner = $this->compte($this->ws, 'owner');
    WorkspaceContext::set($this->ws->id);
    $contact = F::contact($this->ws->id, F::fiche($this->ws->id, 'ZZ Entreprise'), 'Alex', 'ZZDEPART', ['email' => 'alex.fiche@exemple.test']);
    $evt = DB::table('envoi_evenements')->insertGetId(['workspace_id' => $this->ws->id, 'boite' => 'b@exemple.test', 'uid_validity' => 1, 'uid' => 1, 'empreinte_message' => hash('sha256', 'dep'),
        'classe' => 'reponse_humaine', 'statut' => 'a_rattacher', 'empreinte_expediteur' => ListeSuppression::empreinte(DEP_REPOND), 'recu_le' => now()]);
    $this->id = (int) DB::table('envoi_reponses')->insertGetId(['workspace_id' => $this->ws->id, 'evenement_id' => $evt, 'objet_chiffre' => Crypt::encryptString('Objet'), 'extrait_chiffre' => Crypt::encryptString('Texte reçu'),
        'expediteur_chiffre' => Crypt::encryptString(DEP_REPOND), 'empreinte_expediteur' => ListeSuppression::empreinte(DEP_REPOND), 'recue_le' => now(), 'conserver_jusqu_au' => now()->addYear()->toDateString()]);
    foreach ([['classement', null], ['fiche', $contact]] as [$geste, $fiche]) {
        DB::table('envoi_reponses_classements')->insert(['workspace_id' => $this->ws->id, 'reponse_id' => $this->id, 'geste' => $geste, 'classement' => 'question', 'auteur' => 'classificateur', 'confiance' => 80, 'contact_id' => $fiche]);
    }
    $this->cle = (string) Str::uuid();
    ServiceReponses::$niveauTolere = DB::transactionLevel();
    // Comme en production : le rôle applicatif, sous RLS.
    $sous = function (Closure $geste): mixed {
        DB::statement('SET ROLE "' . config('database.connections.pgsql_app.username') . '"');
        try {
            return $geste(app(ServiceReponses::class));
        } finally {
            DB::statement('RESET ROLE');
        }
    };
    $this->reserver = fn (string $corps = 'Texte'): array => $sous(fn (ServiceReponses $s): array => $s->reserverDepart($this->ws->id, $this->owner->id, $this->id, $this->cle, $corps));
    $this->confirmer = fn (string $cle, ?int $reponse = null): ?string => $sous(fn (ServiceReponses $s): ?string => $s->confirmerDepart($this->ws->id, $reponse ?? $this->id, $cle));
    $c = config('database.connections.pgsql');
    $this->tiers = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', $c['host'], $c['port'], $c['database']), $c['username'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
});

afterEach(function () {
    ServiceReponses::$niveauTolere = 0;
});

/** Une AUTRE connexion peut-elle prendre le verrou du STOP de cette adresse ? */
function depVerrouLibre(object $t, string $adresse): bool
{
    $q = $t->tiers->prepare('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 0))::int');
    $q->execute(['envoi_stop|' . $t->ws->id . '|' . ListeSuppression::empreinte($adresse)]);

    return (int) $q->fetchColumn() === 1;
}

test('réserver : un départ en cours, une seule fois par clé ; un autre texte sous la même clé est refusé', function () {
    $cle = EchangesEnvoyes::cleReponse($this->id, $this->cle);
    expect(($this->reserver)())->toBe(['reserve', $cle])->and(($this->reserver)(" Texte\n"))->toBe(['en_cours', null])->and(($this->reserver)('Autre'))->toBe(['autre_contenu', null]);
    $d = DB::table('envoi_departs')->sole();
    expect([$d->issue, $d->cle_depart, $d->user_id, $d->empreinte_message])->toBe(['en_cours', $cle, $this->owner->id, EchangesEnvoyes::empreinteTexte($cle, 'Texte')]);
});

test('un départ abandonné n’est pas parti : la même clé repart sur un nouvel essai, toujours un seul à la fois', function () {
    $abandonner = fn (string $cle) => DB::table('envoi_departs')->where('cle_depart', $cle)->update(['issue' => 'abandonne', 'motif_abandon' => 'essai']);
    [, $premier] = ($this->reserver)();
    $abandonner($premier);
    expect(($this->reserver)('Autre'))->toBe(['autre_contenu', null]);
    [$etat, $second] = ($this->reserver)();
    expect($etat)->toBe('reserve')->and($second)->not->toBe($premier)->and(($this->reserver)())->toBe(['en_cours', null])
        ->and(DB::table('envoi_departs')->where('issue', 'en_cours')->count())->toBe(1);
    DB::table('envoi_departs')->where('cle_depart', $second)->update(['issue' => 'parti']);
    // Rejouée après une réponse perdue : l'écran apprend qu'elle est partie, rien ne repart.
    $this->actingAs($this->owner)->postJson("/api/v1/envoi/reponses/{$this->id}/repondre", ['corps' => 'Texte', 'cle_rejeu' => $this->cle])->assertOk();
    expect(($this->reserver)())->toBe(['parti', null]);
});

test('des essais tous abandonnés, jusqu’à la borne : refus, jamais une erreur', function () {
    for ($n = 0; $n < EchangesEnvoyes::ESSAIS; $n++) {
        [, $cle] = ($this->reserver)();
        DB::table('envoi_departs')->where('cle_depart', $cle)->update(['issue' => 'abandonne', 'motif_abandon' => 'essai']);
    }
    expect(($this->reserver)())->toBe(['abandonne', null])->and(DB::table('envoi_departs')->count())->toBe(EchangesEnvoyes::ESSAIS);
});

test('personne opposée : aucun départ réservé', function () {
    DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte('alex.fiche@exemple.test'), 'scope' => 'business', 'reason' => 'unsubscribe', 'source' => 'test']);
    expect(($this->reserver)())->toBe(['personne_opposee', null])->and(DB::table('envoi_departs')->count())->toBe(0);
});

test('un STOP en train de s’écrire sur une de ses adresses : aucun départ réservé, et le STOP n’est jamais bloqué par lui', function (string $adresse) {
    $fiche = DB::table('contacts')->where('email', 'alex.fiche@exemple.test')->sole();
    F::contact($this->ws->id, $fiche->company_id, 'Alex', 'ZZALIAS', ['email' => 'alex.fiche+salon@exemple.test']); // même boîte
    $s = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $s, 'workspace_id' => $this->ws->id, 'nom' => 'Sequence ZZ']);
    DB::table('envoi_inscriptions')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $this->ws->id, 'sequence_id' => $s, 'contact_id' => $fiche->id, 'entreprise_id' => $fiche->company_id,
        'empreinte_adresse' => ListeSuppression::empreinte('alex.avant@exemple.test'), 'repli_generique' => false, 'prochaine_echeance' => now(), 'version_figee' => '{}', 'statut' => 'terminee']);
    $debut = microtime(true);
    $this->tiers->beginTransaction();
    expect(depVerrouLibre($this, $adresse))->toBeTrue() // tenu par l'autre connexion jusqu'à la fin de sa transaction
        ->and(($this->reserver)())->toBe(['opposition_illisible', null])->and(DB::table('envoi_departs')->count())->toBe(0);
    // Un départ réservé juste avant ce STOP : il ne se confirme pas non plus.
    $cle = EchangesEnvoyes::cleReponse($this->id, (string) Str::uuid());
    DB::table('envoi_departs')->insert(['workspace_id' => $this->ws->id, 'user_id' => $this->owner->id, 'cle_depart' => $cle, 'empreinte_destinataire' => str_repeat('a', 64), 'empreinte_message' => str_repeat('b', 64)]);
    expect(($this->confirmer)($cle))->toBe('opposition_illisible')->and(DB::table('envoi_departs')->sole()->issue)->toBe('abandonne')
        ->and(microtime(true) - $debut)->toBeLessThan(2.0); // refusé sans attendre
    $this->tiers->rollBack();
    expect(($this->reserver)()[0])->toBe('reserve');
})->with(['celle qui a répondu' => [DEP_REPOND], 'la même sans alias' => ['alex.depart@exemple.test'], 'celle de la fiche' => ['alex.fiche@exemple.test'],
    'un alias dans son entreprise' => ['alex.fiche+salon@exemple.test'], 'une autre où elle a été inscrite' => ['alex.avant@exemple.test']]);

test('départ réservé, transaction pas encore validée : un STOP attend son tour ; témoin : celui d’une autre adresse passe', function () {
    ($this->reserver)();
    expect(depVerrouLibre($this, 'alex.fiche@exemple.test'))->toBeFalse()->and(depVerrouLibre($this, 'autre@exemple.test'))->toBeTrue();
});

test('confirmer juste avant l’injection : libre, le départ reste en cours ; un refus arrivé depuis l’emporte, le départ est abandonné et la clé ne repart pas', function () {
    $confirmer = $this->confirmer;
    [, $cle] = ($this->reserver)();
    expect($confirmer($cle))->toBeNull()->and(DB::table('envoi_departs')->sole()->issue)->toBe('en_cours')->and($confirmer('inconnue'))->toBe('opposition_illisible');
    DB::table('envoi_departs')->update(['issue' => 'abandonne', 'motif_abandon' => 'essai']);
    [, $cle] = ($this->reserver)(); // un nouvel essai se confirme à son tour
    DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte('alex.fiche@exemple.test'), 'scope' => 'business', 'reason' => 'unsubscribe', 'source' => 'test']);
    expect($confirmer($cle))->toBe('personne_opposee');
    $d = DB::table('envoi_departs')->where('cle_depart', $cle)->sole();
    expect([$d->issue, $d->motif_abandon])->toBe(['abandonne', 'personne_opposee'])->and(($this->reserver)())->toBe(['personne_opposee', null]);
    DB::table('opt_out')->delete(); // témoin : même sans refus, un départ abandonné ne se confirme plus
    expect($confirmer($cle))->toBe('opposition_illisible');
});

test('confirmer deux fois le même départ : « peut partir » une seule fois ; un refus arrivé ensuite n’abandonne pas ce qui est peut-être déjà parti', function () {
    [, $cle] = ($this->reserver)();
    expect(($this->confirmer)($cle))->toBeNull()->and(($this->confirmer)($cle))->toBe('deja_confirme');
    DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte('alex.fiche@exemple.test'), 'scope' => 'business', 'reason' => 'unsubscribe', 'source' => 'test']);
    expect(($this->confirmer)($cle))->toBe('deja_confirme')->and(DB::table('envoi_departs')->sole()->issue)->toBe('en_cours')
        ->and(DB::table('envoi_journal_commandes')->where('commande', 'reponse_confirmee')->pluck('cle_idempotence')->all())->toBe([$cle]);
});

test('la clé d’une autre réponse ne se confirme pas, même si la personne donnée est libre ; elle reste à confirmer sous la sienne', function () {
    $autre = (int) DB::table('envoi_reponses')->insertGetId(['evenement_id' => DB::table('envoi_evenements')->insertGetId(['uid' => 2, 'empreinte_message' => hash('sha256', 'autre')] + (array) DB::table('envoi_evenements')->select(['workspace_id', 'boite', 'uid_validity', 'classe', 'statut', 'empreinte_expediteur', 'recu_le'])->sole())]
        + (array) DB::table('envoi_reponses')->select(['workspace_id', 'objet_chiffre', 'extrait_chiffre', 'expediteur_chiffre', 'empreinte_expediteur', 'recue_le', 'conserver_jusqu_au'])->sole());
    DB::table('envoi_reponses_classements')->insert(['workspace_id' => $this->ws->id, 'reponse_id' => $autre, 'geste' => 'classement', 'classement' => 'question', 'auteur' => 'classificateur', 'confiance' => 80]);
    [, $cle] = ($this->reserver)();
    expect(($this->confirmer)($cle, $autre))->toBe('opposition_illisible')->and(DB::table('envoi_departs')->sole()->issue)->toBe('en_cours')->and(($this->confirmer)($cle))->toBeNull();
});

test('dans une transaction déjà ouverte : refus d’être appelé, rien d’écrit', function () {
    [, $cle] = ($this->reserver)();
    ServiceReponses::$niveauTolere--;
    expect(fn () => ($this->reserver)())->toThrow(LogicException::class)->and(fn () => ($this->confirmer)($cle))->toThrow(LogicException::class)
        ->and(DB::table('envoi_departs')->count())->toBe(1)->and(DB::table('envoi_journal_commandes')->where('commande', 'reponse_confirmee')->count())->toBe(0);
});

test('la liste des adresses change à chaque lecture : nombre de lectures borné, puis refus', function () {
    $fiche = DB::table('contacts')->where('email', 'alex.fiche@exemple.test')->sole();
    $lectures = 0;
    DB::listen(function ($q) use (&$lectures, $fiche): void {
        if ($lectures < 20 && str_contains($q->sql, 'regexp_replace(regexp_replace(')) {
            $lectures++;
            F::contact($this->ws->id, $fiche->company_id, 'Alex', "ZZALIAS{$lectures}", ['email' => "alex.fiche+{$lectures}@exemple.test"]);
        }
    });
    expect(($this->reserver)())->toBe(['opposition_illisible', null])->and($lectures)->toBe(RefusDeRepondre::LECTURES);
    $lectures = 20; // témoin : la liste ne change plus
    expect(($this->reserver)()[0])->toBe('reserve');
});

test('l’opposition par le lien prend le même verrou, jusqu’à la fin de sa transaction', function () {
    DB::table('envoi_liens_desinscription')->insert(['workspace_id' => $this->ws->id, 'reference' => $ref = (string) Str::uuid(), 'empreinte_adresse' => ListeSuppression::empreinte('alex.fiche@exemple.test'), 'portee' => 'business']);
    app(EnregistrerOpposition::class)->executer($this->ws->id, $ref, EnregistrerOpposition::CANAL_PAGE);
    expect(depVerrouLibre($this, 'alex.fiche@exemple.test'))->toBeFalse()->and(($this->reserver)())->toBe(['personne_opposee', null]);
});
