<?php

/**
 * T3 : l'essai aux témoins continue après l'ouverture (mode témoins éteint), sans exception au feu vert. Trois barrières (porte, passerelle,
 * adaptateur Kumo), chacune suffisante seule. Serveur simulé, données fictives, aucun envoi réel.
 */

use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Contrat\MessageAEnvoyer;
use App\Envoi\Contrat\ResultatInjection;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\EmpreinteTemoin;
use App\Envoi\Exceptions\EnvoiRefuse;
use App\Envoi\JourEnvoi;
use App\Envoi\PasserelleLocale;
use App\Envoi\Restauration\TemoinBase;
use App\Envoi\Serveur\FabriqueServeurKumo;
use App\Envoi\Temoins\PorteTemoins;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Support\AccordFeuVert;
use Tests\Support\EspaceTemoins;
use Tests\Support\ServeurEspion;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->group('envoi');

const ETO_ETRANGER = 'dest@client.example.test';

beforeEach(function () {
    $this->pki = (string) tempnam(sys_get_temp_dir(), 'essai-ouvert');
    EspaceTemoins::reglages($this->pki);
    // Midi figé, mais jamais en retard sur la base : l'après-midi, ses contrôles paraîtraient datés du futur et seraient refusés.
    Carbon::setTestNow(Carbon::createFromTimestamp(max(now()->getTimestamp(), time()), 'Europe/Paris'));
    config(['envoi.serveur.tolere_transaction_englobante' => true, 'envoi.smtp_tolere_transaction_englobante' => true]);
    $this->recus = [];
    $this->evenements = [];
    EspaceTemoins::serveur(function ($r, string $a): ?array {
        $this->recus[] = ['a' => $a, 'message' => base64_decode(json_decode($r->body(), true)['message'])];

        return null;
    }, fn ($r): ?array => str_contains($r->url(), 'evenements')
        ? [200, ['epoque' => '0123456789abcdef', 'evenements' => $this->evenements, 'curseur_suivant' => (string) max([0, ...array_column($this->evenements, 'seq')])]]
        : null);
    $this->ws = EspaceTemoins::creer();
    Artisan::call('envoi:sante');
});

afterEach(function () {
    Carbon::setTestNow();
    WorkspaceContext::clear();
    @unlink($this->pki);
});

/** Espace ouvert : les points prouvés par les témoins sont déposés, feu vert accordé, sortie des témoins sous cet accord. */
function etoOuvrir(string $ws): void
{
    foreach (EspaceTemoins::NON_PROUVES as $code) {
        EspaceTemoins::prouver($ws, $code);
    }
    AccordFeuVert::sortirDesTemoins($ws);
    Artisan::call('envoi:sante');
}

/** @return array{0: int, 1: string} */
function etoEssai(string $ws): array
{
    WorkspaceContext::clear();
    $code = Artisan::call('envoi:temoins-envoyer', ['workspace' => $ws, '--auteur' => 'testeur']);

    return [$code, Artisan::output()];
}

function etoMessage(string $ws, string $a, bool $essai = true): MessageAEnvoyer
{
    $d = EspaceTemoins::domaine($ws);
    $corps = "From: contact@{$d}\r\nList-Unsubscribe: <https://app.example.test/u/abc>, <mailto:contact@{$d}>\r\nList-Unsubscribe-Post: List-Unsubscribe=One-Click\r\nSubject: S\r\n\r\nCorps";
    $id = (string) Str::uuid();

    return new MessageAEnvoyer($ws, $a, "contact@{$d}", 'S', $corps, 'k-' . $id, $id, 'rb-' . str_replace('-', '', $id) . '0123456789@bounce.' . $d, essaiTemoin: $essai);
}

/** La clé et l'identifiant d'injection de l'essai du témoin Gmail. */
function etoInjection(string $ws): string
{
    $cle = 'temoin-' . JourEnvoi::de()->format('Y-m-d') . '-' . substr(EmpreinteTemoin::pourDecision(EspaceTemoins::adresse('gmail')), 0, 32);

    return (string) DB::table('envoi_injections_locales')->where('workspace_id', $ws)->where('cle_idempotence', $cle)->value('id_injection');
}

function etoTirer(object $t, array $evenements): void
{
    $t->evenements = $evenements;
    WorkspaceContext::clear();
    expect(Artisan::call('envoi:tirer-evenements', ['workspace' => $t->ws]))->toBe(0, Artisan::output());
}

/** Second domaine de prospection, prêt, avec sa boîte et ses contrôles du jour. */
function etoSecondDomaine(string $ws): string
{
    $d = 'bis-' . EspaceTemoins::domaine($ws);
    WorkspaceContext::run($ws, function () use ($ws, $d): void {
        $ip = (string) DB::table('envoi_domaines')->where('workspace_id', $ws)->value('ip_id');
        DB::table('envoi_domaines')->insert(['workspace_id' => $ws, 'nom' => $d, 'achete_le' => '2026-01-01', 'flux' => 'prospection', 'ip_id' => $ip]);
        DB::selectOne('SELECT envoi_domaine_adaptateur_changer(?, ?, ?, ?)', [$ws, $d, 'kumo', 'test']);
        DB::table('envoi_boites')->insert(['workspace_id' => $ws, 'adresse' => 'contact@' . $d, 'hote' => 'imap.example.test', 'port' => 587, 'identifiants_chiffres' => 'x']);
        DB::table('envoi_controles_dns')->insert(['workspace_id' => $ws, 'domaine' => $d, 'controle_le' => now()->format('c'), 'pret' => true, 'pause' => false]);
        DB::table('envoi_controles_listes')->insert(['workspace_id' => $ws, 'type' => 'domaine', 'ressource' => $d, 'statut' => 'non_liste', 'zone' => 'z.example.test', 'pause' => false, 'controle_le' => now()->format('c')]);
    });

    return $d;
}

test('sorti des témoins avec un feu vert en vigueur et tout vert : les six témoins reçoivent l’essai', function () {
    etoOuvrir($this->ws);
    [$code, $sortie] = etoEssai($this->ws);
    expect($code)->toBe(0, $sortie)->and(array_column($this->recus, 'a'))->toBe(array_map(EspaceTemoins::adresse(...), DepotSocleDb::FOURNISSEURS_TEMOINS));
});

test('après l’ouverture, aucune exception au feu vert : un seul manque et rien ne part', function (Closure $casser) {
    etoOuvrir($this->ws);
    $casser($this->ws);
    [$code] = etoEssai($this->ws);
    expect($code)->toBe(1)->and($this->recus)->toBe([]);
})->with([
    'feu vert retiré' => [fn (string $ws) => AccordFeuVert::poser($ws, 'retire')],
    'accord remplacé par un nouveau, sans nouvelle sortie' => [fn (string $ws) => AccordFeuVert::poser($ws)],
    'arrêt général' => [fn (string $ws) => (new DepotSocleDb)->armerToutArreter($ws, 'test')],
    'DNS rouge' => [fn (string $ws) => DB::table('envoi_controles_dns')->insert(['workspace_id' => $ws, 'domaine' => EspaceTemoins::domaine($ws), 'controle_le' => now()->addMinute()->format('c'), 'pret' => false, 'pause' => false])],
    'frein des témoins rouge' => [fn () => config(['envoi.temoins_releve_actif' => false])],
    'base déclarée restaurée' => [function () {
        $temoin = new TemoinBase(sys_get_temp_dir() . '/eto-' . Str::random(12), static fn (): string => 'base-de-test');
        $temoin->constater('test');
        $temoin->declarer(now()->toDateTimeImmutable(), 'test');
        app()->instance(TemoinBase::class, $temoin);
    }],
]);

test('la porte refuse SEULE : non-témoin, accord retiré ou remplacé ; le témoin passe sous l’accord de la sortie', function () {
    etoOuvrir($this->ws);
    $serveur = new ServeurEspion(fn () => ResultatInjection::accepte('id'));
    $remettre = fn (string $a) => fn () => WorkspaceContext::run($this->ws, fn () => app(PorteTemoins::class)->remettre(etoMessage($this->ws, $a), fn () => $serveur->injecter(etoMessage($this->ws, $a))));
    $gmail = EspaceTemoins::adresse('gmail');
    expect($remettre($gmail)()->accepte)->toBeTrue()
        ->and($remettre(ETO_ETRANGER))->toThrow(EnvoiRefuse::class, 'hors de la liste des témoins');
    AccordFeuVert::poser($this->ws); // nouvel accord : la sortie des témoins ne porte pas sur lui
    expect($remettre($gmail))->toThrow(EnvoiRefuse::class, 'sans feu vert en vigueur');
    AccordFeuVert::poser($this->ws, 'retire');
    expect($remettre($gmail))->toThrow(EnvoiRefuse::class, 'sans feu vert en vigueur')->and($serveur->appels)->toBe(1);
});

test('la passerelle refuse SEULE un essai vers un non-témoin, mode éteint ; le message ordinaire y reste permis', function () {
    etoOuvrir($this->ws);
    $espion = new ServeurEspion(fn () => ResultatInjection::accepte('id'));
    $p = new PasserelleLocale($espion, new DepotSocleDb, true, 300, null, $this->ws, 300, fn () => WorkspaceContext::current());
    WorkspaceContext::run($this->ws, function () use ($p, $espion): void {
        expect(fn () => $p->injecter(etoMessage($this->ws, ETO_ETRANGER)))->toThrow(EnvoiRefuse::class, 'hors de la liste des témoins')->and($espion->appels)->toBe(0)
            ->and($p->injecter(etoMessage($this->ws, ETO_ETRANGER, false))->accepte)->toBeTrue();
    });
});

test('l’adaptateur Kumo refuse SEUL un essai vers un non-témoin, mode éteint ; le message ordinaire y reste permis', function () {
    etoOuvrir($this->ws);
    $kumo = app(FabriqueServeurKumo::class)($this->ws, EspaceTemoins::domaine($this->ws));
    WorkspaceContext::run($this->ws, function () use ($kumo): void {
        expect(fn () => $kumo->injecter(etoMessage($this->ws, ETO_ETRANGER)))->toThrow(EnvoiRefuse::class, 'hors de la liste des témoins')->and($this->recus)->toBe([])
            ->and($kumo->injecter(etoMessage($this->ws, ETO_ETRANGER, false))->accepte)->toBeTrue();
    });
});

test('premier domaine en pause : le deuxième sert ; le deuxième lancement du jour garde le même Message-ID', function () {
    $second = etoSecondDomaine($this->ws);
    etoOuvrir($this->ws);
    app(DepotChauffe::class)->pauseDomaine($this->ws, EspaceTemoins::domaine($this->ws), 'domaine_plaintes', 'test', JourEnvoi::de());
    [$code, $sortie] = etoEssai($this->ws);
    expect($code)->toBe(0, $sortie)->and($this->recus)->toHaveCount(6)->and($this->recus[0]['message'])->toContain('contact@' . $second);
    $noter = fn () => DB::table('envoi_messages_envoyes')->where('workspace_id', $this->ws)->orderBy('message_id_empreinte')->pluck('message_id_empreinte')->all();
    $avant = $noter();
    // La pause change de domaine : la clé du jour garde le domaine réservé, sinon le Message-ID noté serait faux.
    app(DepotChauffe::class)->leverPauseDomaine($this->ws, EspaceTemoins::domaine($this->ws), 'test', JourEnvoi::de());
    [$code, $sortie] = etoEssai($this->ws);
    expect($code)->toBe(0, $sortie)->and($sortie)->toContain('déjà envoyé')->and($this->recus)->toHaveCount(6)->and($noter())->toBe($avant)->toHaveCount(6);
});

test('un essai livré est noté une fois par jour, au jour de sa clé, même reçu deux fois', function () {
    etoOuvrir($this->ws);
    etoEssai($this->ws);
    $id = etoInjection($this->ws);
    $jour = JourEnvoi::de()->format('Y-m-d');
    etoTirer($this, [['event_id' => 'e:1', 'seq' => 1, 'type' => 'livre', 'id_injection' => $id]]);
    etoTirer($this, [['event_id' => 'e:1', 'seq' => 1, 'type' => 'livre', 'id_injection' => $id], ['event_id' => 'e:2', 'seq' => 2, 'type' => 'livre', 'id_injection' => $id], ['event_id' => 'e:3', 'seq' => 3, 'type' => 'livre', 'id_injection' => 'sim-1']]);
    $lignes = DB::table('envoi_journal_commandes')->where('workspace_id', $this->ws)->where('commande', 'temoins_essai_livre')->get();
    expect($lignes)->toHaveCount(1)->and(substr((string) $lignes[0]->jour, 0, 10))->toBe($jour)
        ->and(json_decode($lignes[0]->details, true)['cle'])->toStartWith("temoin-{$jour}-");
});

test('livraison connue le lendemain : la ligne est datée du jour de la clé', function () {
    etoOuvrir($this->ws);
    etoEssai($this->ws);
    $id = etoInjection($this->ws);
    $jour = JourEnvoi::de()->format('Y-m-d');
    Carbon::setTestNow(now()->addDay());
    etoTirer($this, [['event_id' => 'e:1', 'seq' => 1, 'type' => 'livre', 'id_injection' => $id]]);
    $lignes = DB::table('envoi_journal_commandes')->where('workspace_id', $this->ws)->where('commande', 'temoins_essai_livre')->pluck('jour');
    expect($lignes)->toHaveCount(1)->and(substr((string) $lignes[0], 0, 10))->toBe($jour);
});

test('premier domaine sans contrôle DNS du jour : l’essai part du deuxième', function () {
    $second = etoSecondDomaine($this->ws);
    etoOuvrir($this->ws);
    // Le premier domaine n'est pas (ou plus) relié à un serveur réel : le feu vert n'exige pas de lui un contrôle du jour.
    WorkspaceContext::run($this->ws, fn () => DB::selectOne('SELECT envoi_domaine_adaptateur_changer(?, ?, ?, ?)', [$this->ws, EspaceTemoins::domaine($this->ws), 'faux', 'test']));
    Carbon::setTestNow(now()->addDay());
    // Contrôles du jour pour tout, sauf le DNS du premier domaine : celui d'hier ne vaut plus pour choisir.
    $le = now()->format('c');
    DB::table('envoi_controles_dns')->insert(['workspace_id' => $this->ws, 'domaine' => $second, 'controle_le' => $le, 'pret' => true, 'pause' => false]);
    foreach ([EspaceTemoins::domaine($this->ws), $second] as $d) {
        DB::table('envoi_controles_listes')->insert(['workspace_id' => $this->ws, 'type' => 'domaine', 'ressource' => $d, 'statut' => 'non_liste', 'zone' => 'z.example.test', 'pause' => false, 'controle_le' => $le]);
    }
    DB::table('envoi_journal_commandes')->insert(['workspace_id' => $this->ws, 'commande' => 'evaluation_freins', 'auteur' => 'freins', 'details' => '{}', 'jour' => JourEnvoi::de()->format('Y-m-d')]);
    Artisan::call('envoi:sante');
    [$code, $sortie] = etoEssai($this->ws);
    expect($code)->toBe(0, $sortie)->and($this->recus)->toHaveCount(6)->and($this->recus[0]['message'])->toContain('contact@' . $second);
});

test('un essai rejeté en observation ne demande aucune validation ; le rebond d’un prospect, si', function () {
    etoOuvrir($this->ws);
    etoEssai($this->ws);
    $messages = [];
    Log::listen(function (MessageLogged $m) use (&$messages): void {
        $messages[] = $m->message;
    });
    $alertes = function () use (&$messages): array {
        return array_values(array_filter($messages, fn (string $m): bool => str_contains($m, 'Rebonds durs à valider')));
    };
    etoTirer($this, [['event_id' => 'e:1', 'seq' => 1, 'type' => 'rebond_dur', 'id_injection' => etoInjection($this->ws), 'observation' => true]]);
    expect($alertes())->toBe([]);

    // Témoin du test : la même alerte sort bien pour un vrai destinataire.
    DB::table('envoi_injections_locales')->insert(['workspace_id' => $this->ws, 'cle_idempotence' => 'seq-prospect', 'adaptateur' => 'kumo']);
    $prospect = (string) DB::table('envoi_injections_locales')->where('workspace_id', $this->ws)->where('cle_idempotence', 'seq-prospect')->value('id_injection');
    DB::table('envoi_messages_envoyes')->insert(['workspace_id' => $this->ws, 'message_id_empreinte' => hash('sha256', 'mid:p'), 'id_injection' => $prospect, 'empreinte_destinataire' => ListeSuppression::empreinte(ETO_ETRANGER)]);
    etoTirer($this, [['event_id' => 'e:2', 'seq' => 2, 'type' => 'rebond_dur', 'id_injection' => $prospect, 'observation' => true]]);
    expect($alertes())->toHaveCount(1);
});

test('boîte d’envoi fermée après l’essai : relancer dit « déjà envoyé », rien ne repart', function () {
    etoOuvrir($this->ws);
    etoEssai($this->ws);
    DB::table('envoi_boites')->where('workspace_id', $this->ws)->update(['etat' => 'en_pause']);
    [$code, $sortie] = etoEssai($this->ws);
    expect($code)->toBe(0, $sortie)->and($sortie)->toContain('déjà envoyé')->not->toContain('non envoyé')->and($this->recus)->toHaveCount(6);
});

test('rebond dur d’un essai : le témoin n’est pas mis à l’écart, l’essai reste permis le lendemain ; un prospect, si', function (bool $observation) {
    etoOuvrir($this->ws);
    etoEssai($this->ws);
    DB::table('envoi_injections_locales')->insert(['workspace_id' => $this->ws, 'cle_idempotence' => 'seq-prospect', 'adaptateur' => 'kumo']);
    $prospect = (string) DB::table('envoi_injections_locales')->where('workspace_id', $this->ws)->where('cle_idempotence', 'seq-prospect')->value('id_injection');
    DB::table('envoi_messages_envoyes')->insert(['workspace_id' => $this->ws, 'message_id_empreinte' => hash('sha256', 'mid:p'), 'id_injection' => $prospect, 'empreinte_destinataire' => ListeSuppression::empreinte(ETO_ETRANGER)]);
    expect(etoInjection($this->ws))->not->toBe(''); // l'essai est vraiment parti
    etoTirer($this, array_map(fn (string $id, int $seq) => ['event_id' => "e:{$seq}", 'seq' => $seq, 'type' => 'rebond_dur', 'id_injection' => $id] + ($observation ? ['observation' => true] : []), [etoInjection($this->ws), $prospect], [1, 2]));
    Artisan::call('envoi:rebonds-observes', ['workspace' => $this->ws, '--appliquer' => true, '--auteur' => 'testeur']);
    expect(ListeSuppression::estSupprimee(EspaceTemoins::adresse('gmail')))->toBeFalse()->and(ListeSuppression::estSupprimee(ETO_ETRANGER))->toBeTrue();
    // Le lendemain, pour de bon : les six témoins reçoivent de nouveau, Gmail compris.
    Carbon::setTestNow(now()->addDay());
    EspaceTemoins::routine($this->ws);
    Artisan::call('envoi:sante');
    $this->recus = [];
    [$code, $sortie] = etoEssai($this->ws);
    expect($code)->toBe(0, $sortie)->and(array_column($this->recus, 'a'))->toBe(array_map(EspaceTemoins::adresse(...), DepotSocleDb::FOURNISSEURS_TEMOINS));
})->with(['appliqué d’office' => false, 'en observation puis validé' => true]);
