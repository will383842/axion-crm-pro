<?php

use App\Crm\SuiviBoites\ConsignerEnvoiExterne;
use App\Crm\SuiviBoites\DemandeReleve;
use App\Crm\SuiviBoites\DepotSuiviBoites;
use App\Crm\SuiviBoites\HotesSuivis;
use App\Crm\SuiviBoites\LecteurEnvoyes;
use App\Crm\SuiviBoites\MessageEnvoye;
use App\Crm\SuiviBoites\SansCitation;
use App\Crm\SuiviBoites\SuiviBoites;
use App\Envoi\Chiffrement\CoffreClesPersonnes;
use App\Envoi\Registre\DejaRecus;
use App\Envoi\Registre\EmpreinteRegistre;
use App\Envoi\Registre\LectureRegistre;
use App\Envoi\Registre\MasquageRegistre;
use App\Envoi\Sequence\Sequenceur;
use App\Jobs\ReleverBoiteSuivieJob;
use App\Services\Dedup\DeduplicationService;
use App\Services\Rgpd\GdprErasureService;
use App\Support\WorkspaceContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;
use Tests\Support\BoiteReliee;
use Tests\Support\DoublonsFixtures as F;
use Tests\Support\FauxProtocoleImap;
use Tests\Support\FauxServeurImap;
use Webklex\PHPIMAP\Config;
use Webklex\PHPIMAP\Exceptions\ConnectionFailedException;

/* EM-15 — la relève des boîtes reliées, contre un FAUX serveur IMAP au niveau du fil. Aucun réseau, aucun envoi, données fictives (.test). */
uses(BaseRoutesEnvoi::class)->group('envoi');

const RBR_CONTACT = 'alex.connu@zz-client.test';
const RBR_INCONNU = 'inconnu.total@zz-ailleurs.test';

beforeEach(function () {
    Http::preventStrayRequests();
    BoiteReliee::allumer();
    $this->ws = $this->espace(true);
    WorkspaceContext::set($this->ws->id);
    $this->moi = $this->compte($this->ws, 'operator');
    $this->depot = app(DepotSuiviBoites::class);
    $this->entreprise = F::fiche($this->ws->id, 'ZZ Client', ['siren' => '949999916']);
    $this->contact = F::contact($this->ws->id, $this->entreprise, 'Alex', 'ZZCONNU', ['email' => RBR_CONTACT]);
    $this->brancher = fn (bool $texte = false, ?object $qui = null): string => (string) $this->depot->brancher($this->ws->id, ($qui ?? $this->moi)->id, 'imap.gmail.com', 'moi@zz-boite.test', BoiteReliee::MOT_DE_PASSE, $texte);
    $this->relever = fn (string $boite, ?object $qui = null): string => BoiteReliee::releve()->relever($this->ws->id, ($qui ?? $this->moi)->id, $boite);
    $this->lignes = fn (): array => DB::table('envoi_registre_envois as r')->join('envoi_departs as d', 'd.id', '=', 'r.depart_id')->join('envoi_contenus_envoyes as c', 'c.id', '=', 'r.contenu_id')
        ->where('r.workspace_id', $this->ws->id)->orderBy('r.parti_le')->get(['r.*', 'd.issue', 'd.cle_depart', 'd.user_id', 'c.objet_chiffre', 'c.texte_chiffre'])->all();
});

afterEach(fn () => WorkspaceContext::clear());

test('un message envoyé à un contact connu entre au registre : départ parti, objet chiffré sans texte, origine boite_externe', function () {
    BoiteReliee::deposer(5, 'Alex <ALEX.Connu@zz-client.test>', 'm5@zz-boite.test', 'Proposition');
    expect(($this->relever)(($this->brancher)()))->toBe('lue');
    [$l] = $lignes = ($this->lignes)();
    $lu = app(LectureRegistre::class)->lire($this->moi, $this->ws->id, $l->contenu_id, RBR_CONTACT, 'essai');
    expect($lignes)->toHaveCount(1)
        ->and([$l->origine, $l->fournisseur, $l->issue, $l->user_id, (int) $l->contact_id, (int) $l->entreprise_id])->toBe(['boite_externe', 'gmail', 'parti', $this->moi->id, $this->contact, $this->entreprise])
        ->and([$l->campagne_id, $l->sequence_id, $l->inscription_id, $l->etape])->toBe([null, null, null, null])
        ->and($l->cle_depart)->toBe(hash('sha256', 'm5@zz-boite.test|' . EmpreinteRegistre::calculer($this->ws->id, RBR_CONTACT)))
        ->and($l->objet_chiffre)->not->toContain('Proposition')
        ->and([$lu['objet'], $lu['texte']])->toBe(['Proposition', ''])
        ->and(abs(strtotime($l->parti_le) - now()->subDays(2)->getTimestamp()))->toBeLessThan(5);
});

test('lecture seule sur le fil : seulement LOGIN, LIST, EXAMINE, SEARCH, FETCH d’en-têtes, LOGOUT', function () {
    BoiteReliee::deposer(5, RBR_CONTACT, 'm5@zz-boite.test');
    BoiteReliee::deposer(6, RBR_INCONNU, 'm6@zz-boite.test');
    ($this->relever)(($this->brancher)());
    $verbes = array_values(array_unique(array_map(static fn (string $c): string => preg_replace('/^((?:UID )?[A-Z]+).*$/s', '$1', $c), FauxServeurImap::commandes())));
    $toutes = implode("\n", FauxServeurImap::commandes());
    expect($verbes)->toBe(['LOGIN', 'LIST', 'EXAMINE', 'UID SEARCH', 'UID FETCH', 'LOGOUT'])
        ->and($toutes)->toContain('EXAMINE "[Gmail]/Sent Mail"')->toContain('BODY.PEEK[HEADER]')->not->toContain('BODY.PEEK[]')->not->toContain('BODY[');
});

test('avec l’accord de l’auteur : le texte est gardé chiffré, sans citation, et demandé pour les seuls contacts connus', function () {
    BoiteReliee::deposer(5, RBR_CONTACT, 'm5@zz-boite.test', corps: "Merci, c’est noté.\r\n\r\nLe lun. 5 janv. 2026 à 10:00, Alex <alex@zz-client.test> a\r\nécrit :\r\n> MOTS D’UN AUTRE");
    BoiteReliee::deposer(6, RBR_INCONNU, 'm6@zz-boite.test');
    BoiteReliee::deposer(7, RBR_CONTACT, 'm7@zz-boite.test', 'Gros fichier', taille: 9_000_000);
    ($this->relever)(($this->brancher)(true));
    $textes = array_map(fn (object $l): ?string => app(LectureRegistre::class)->lire($this->moi, $this->ws->id, $l->contenu_id, RBR_CONTACT, 'essai')['texte'], ($this->lignes)());
    expect($textes)->toEqualCanonicalizing(['Merci, c’est noté.', ''])
        ->and(($this->lignes)()[0]->texte_chiffre)->not->toContain('Merci')
        ->and(array_values(array_filter(FauxServeurImap::commandes(), static fn (string $c): bool => str_contains($c, 'BODY.PEEK[]'))))->toBe(['UID FETCH 5:5 (UID BODY.PEEK[])']);
});

test('un destinataire inconnu, en corbeille ou d’un autre espace n’est écrit nulle part, journal compris', function () {
    F::contact($this->ws->id, $this->entreprise, 'Zoé', 'ZZCORBEILLE', ['email' => 'zoe.corbeille@zz-client.test', 'deleted_at' => now()]);
    $autre = $this->espace(true)->id;
    WorkspaceContext::run($autre, fn () => F::contact($autre, F::fiche($autre, 'ZZ Voisin'), 'Vic', 'ZZVOISIN', ['email' => 'vic.voisin@zz-voisin.test']));
    BoiteReliee::deposer(5, RBR_INCONNU, 'm5@zz-boite.test', 'Secret');
    BoiteReliee::deposer(6, 'zoe.corbeille@zz-client.test', 'm6@zz-boite.test');
    BoiteReliee::deposer(7, 'vic.voisin@zz-voisin.test', 'm7@zz-boite.test');
    BoiteReliee::deposer(8, RBR_CONTACT, 'm8@zz-boite.test', enTetes: ['Cc' => RBR_INCONNU]);
    $journal = [];
    Event::listen(MessageLogged::class, function ($e) use (&$journal): void {
        $journal[] = $e->message . json_encode($e->context);
    });
    ($this->relever)(($this->brancher)());
    expect(($this->lignes)())->toHaveCount(1)
        ->and(DB::table('envoi_departs')->count())->toBe(1)->and(DB::table('envoi_cles_personnes')->count())->toBe(1)
        ->and(implode("\n", $journal))->not->toContain('zz-ailleurs')->not->toContain('zz-client')->not->toContain('zz-voisin');
});

test('À, Cc et Cci : une ligne par contact connu', function () {
    F::contact($this->ws->id, $this->entreprise, 'Bea', 'ZZDEUX', ['email' => 'bea@zz-client.test']);
    F::contact($this->ws->id, $this->entreprise, 'Cam', 'ZZTROIS', ['email' => 'cam@zz-client.test']);
    BoiteReliee::deposer(5, '"Connu, Alex" <' . RBR_CONTACT . '>, ' . RBR_INCONNU, 'm5@zz-boite.test', '=?UTF-8?Q?R=C3=A9ponse?=', enTetes: ['Cc' => 'bea@zz-client.test', 'Bcc' => 'cam@zz-client.test']);
    ($this->relever)(($this->brancher)());
    expect(($this->lignes)())->toHaveCount(3)
        ->and(app(LectureRegistre::class)->exporter($this->moi, $this->ws->id, 'cam@zz-client.test')[0]['objet'])->toBe('Réponse');
});

test('l’objet garde ses accents, codé, déjà décodé (extension imap présente) ou écrit tel quel', function (string $ecrit, string $lu) {
    BoiteReliee::deposer(5, RBR_CONTACT, 'm5@zz-boite.test', $ecrit);
    ($this->relever)(($this->brancher)());
    expect(app(LectureRegistre::class)->exporter($this->moi, $this->ws->id, RBR_CONTACT)[0]['objet'])->toBe($lu);
})->with([
    'codé' => ['=?UTF-8?Q?R=C3=A9ponse?=', 'Réponse'],
    'codé en latin' => ['=?ISO-8859-1?Q?R=E9ponse?=', 'Réponse'],
    'codé en deux morceaux' => ['=?UTF-8?Q?R=C3=A9ponse_au?= =?UTF-8?B?IGRldmlz?=', 'Réponse au devis'],
    'codé au milieu' => ['Re: =?UTF-8?B?w6l0w6k=?= 2026', 'Re: été 2026'],
    'déjà lisible' => ['Réponse été', 'Réponse été'],
    'lisible et codé' => ['Été =?UTF-8?Q?=C3=A0_venir?=', 'Été à venir'],
]);

test('relire donne une seule ligne : même curseur, UIDVALIDITY changé, dossier renommé', function () {
    foreach ([5, 6] as $n) {
        BoiteReliee::deposer($n, RBR_CONTACT, "m{$n}@zz-boite.test", "Objet {$n}");
    }
    $boite = ($this->brancher)();
    ($this->relever)($boite);
    FauxServeurImap::$commandes = [];
    ($this->relever)($boite);
    expect(implode("\n", FauxServeurImap::commandes()))->toContain('UID 7:*')->not->toContain('FETCH');

    // La boîte est renumérotée : les mêmes messages, d'autres UID, et un nouveau.
    FauxServeurImap::$uidValidity = 888;
    FauxServeurImap::$messages = [];
    foreach ([5 => 1, 6 => 2, 9 => 3] as $n => $uid) {
        BoiteReliee::deposer($uid, RBR_CONTACT, "m{$n}@zz-boite.test", "Objet {$n}");
    }
    expect(($this->relever)($boite))->toBe('lue')->and(($this->lignes)())->toHaveCount(3)
        ->and((array) DB::table('suivi_curseurs')->first(['uid_validity', 'dernier_uid']))->toBe(['uid_validity' => 888, 'dernier_uid' => 3]);

    FauxServeurImap::$dossiers = ['(\HasNoChildren) "/" "INBOX"', '(\HasNoChildren) "/" "Sent"'];
    expect(($this->relever)($boite))->toBe('lue')->and(($this->lignes)())->toHaveCount(3)->and(DB::table('suivi_curseurs')->count())->toBe(2);
});

test('les messages arrivent par pages ; plus vieux que 30 jours au branchement, ils ne sont pas repris', function () {
    foreach (range(1, 60) as $n) {
        BoiteReliee::deposer($n, RBR_CONTACT, "m{$n}@zz-boite.test");
    }
    BoiteReliee::deposer(61, RBR_CONTACT, 'vieux@zz-boite.test', enTetes: ['Date' => now()->subDays(45)->format('D, d M Y H:i:s O')]);
    ($this->relever)(($this->brancher)());
    expect(DB::table('envoi_registre_envois')->count())->toBe(60)
        ->and(implode("\n", FauxServeurImap::commandes()))->toContain('SINCE ' . now()->subDays(30)->utc()->format('d-M-Y'));
});

test('une personne opposée ou effacée ne réapparaît pas', function (Closure $refus) {
    $refus($this);
    BoiteReliee::deposer(5, RBR_CONTACT, 'm5@zz-boite.test');
    expect(($this->relever)(($this->brancher)()))->toBe('lue')->and(DB::table('envoi_departs')->count())->toBe(0);
})->with([
    'opposition' => [fn ($t) => app(DeduplicationService::class)->addOptOut(RBR_CONTACT, null, source: 'test', reason: 'test')],
    'effacement' => [function ($t) {
        app(GdprErasureService::class)->erase(RBR_CONTACT);
        // Même si une fiche à cette adresse revenait dans l'espace.
        F::contact($t->ws->id, $t->entreprise, 'Alex', 'ZZREVENU', ['email' => RBR_CONTACT]);
    }],
    'clé détruite' => [function ($t) {
        app(CoffreClesPersonnes::class)->chiffrer($t->ws->id, RBR_CONTACT, 'x');
        app(CoffreClesPersonnes::class)->detruire($t->ws->id, RBR_CONTACT, 'décision fictive', 'test');
    }],
]);

test('RGPD : accès, masquage et effacement voient ces lignes comme les autres du registre', function () {
    BoiteReliee::deposer(5, RBR_CONTACT, 'm5@zz-boite.test', 'Proposition');
    ($this->relever)(($this->brancher)(true));
    $registre = app(LectureRegistre::class);
    [$l] = ($this->lignes)();
    $proprietaire = $this->compte($this->ws, 'owner');
    expect($registre->exporter($proprietaire, $this->ws->id, RBR_CONTACT))->toHaveCount(1)
        ->and($registre->exporter($proprietaire, $this->ws->id, RBR_CONTACT)[0])->toMatchArray(['origine' => 'boite_externe', 'statut' => 'sans_droit', 'objet' => null])
        ->and($registre->exporter($this->moi, $this->ws->id, RBR_CONTACT)[0])->toMatchArray(['statut' => 'ok', 'objet' => 'Proposition']);
    app(MasquageRegistre::class)->masquer($this->ws->id, $l->contenu_id, $proprietaire->id, 'demande de la personne');
    expect($registre->lire($this->moi, $this->ws->id, $l->contenu_id, RBR_CONTACT, 'essai')['statut'])->toBe('masque');

    BoiteReliee::deposer(6, RBR_CONTACT, 'm6@zz-boite.test');
    ($this->relever)((string) $this->depot->lire($this->ws->id, $this->moi->id)->id);
    app(CoffreClesPersonnes::class)->detruire($this->ws->id, RBR_CONTACT, 'décision fictive', 'test');
    expect(collect($registre->exporter($this->moi, $this->ws->id, RBR_CONTACT))->pluck('statut')->sort()->values()->all())->toBe(['cle_detruite', 'masque']);
});

test('rien ne part, aucun plafond ni séquence n’est touché ; un message déjà au registre par le CRM n’est pas doublé', function () {
    $compteurs = fn (): array => array_map(fn (string $t): int => DB::table($t)->count(), ['envoi_drapeaux', 'envoi_messages', 'envoi_inscriptions', 'envoi_injections_locales', 'envoi_messages_envoyes', 'envoi_tentatives', 'crm_outbound_events']);
    $injection = (string) DB::table('envoi_injections_locales')->insertGetId(['workspace_id' => $this->ws->id, 'cle_idempotence' => 'zz-suivi', 'adaptateur' => 'faux'], 'id_injection');
    DB::table('envoi_messages_envoyes')->insert(['workspace_id' => $this->ws->id, 'message_id_empreinte' => hash('sha256', 'mid:du-crm@zz-boite.test'), 'empreinte_destinataire' => hash('sha256', 'x'), 'id_injection' => $injection]);
    $avant = $compteurs();
    BoiteReliee::deposer(5, RBR_CONTACT, 'm5@zz-boite.test', 'Objet');
    BoiteReliee::deposer(6, RBR_CONTACT, 'du-crm@zz-boite.test', 'Objet');
    ($this->relever)(($this->brancher)());
    expect($compteurs())->toBe($avant)->and(($this->lignes)())->toHaveCount(1)->and($this->resolutions)->toBe(0)
        ->and(DejaRecus::parmi($this->ws->id, Sequenceur::empreinteMessage('Objet', 'Bonjour, voici ma proposition.'), [EmpreinteRegistre::calculer($this->ws->id, RBR_CONTACT)]))->toBe([]);
});

test('mot de passe refusé : arrêt, un seul avis à son propriétaire, aucun nouvel essai avant une nouvelle saisie', function () {
    $admin = $this->compte($this->ws, 'owner');
    FauxServeurImap::$refusConnexion = 'NO [AUTHENTICATIONFAILED] Invalid credentials ' . BoiteReliee::MOT_DE_PASSE;
    $boite = ($this->brancher)();
    expect(($this->relever)($boite))->toBe('mot_de_passe_refuse');
    FauxServeurImap::$commandes = [];
    app(DemandeReleve::class)->pourEspace($this->ws->id);
    expect(($this->relever)($boite))->toBe('fermee')->and(FauxServeurImap::commandes())->toBe([])
        ->and(DB::table('notifications')->pluck('user_id')->all())->toBe([$this->moi->id])->and($admin->id)->not->toBe($this->moi->id)
        ->and(json_encode(DB::table('notifications')->get()))->not->toContain('zz-boite')->not->toContain(BoiteReliee::MOT_DE_PASSE);
    FauxServeurImap::$refusConnexion = null;
    expect(($this->brancher)())->toBe($boite)->and(($this->relever)($boite))->toBe('lue')
        ->and($this->depot->lire($this->ws->id, $this->moi->id)->etat)->toBe('branchee');
});

test('panne : un seul essai par demande, un seul avis, trois demandes automatiques au plus, le curseur n’avance pas', function (Closure $panne) {
    BoiteReliee::deposer(5, RBR_CONTACT, 'm5@zz-boite.test');
    $panne();
    $boite = ($this->brancher)();
    foreach (range(1, 5) as $i) {
        app(DemandeReleve::class)->pourEspace($this->ws->id);
    }
    $connexions = count(array_filter(FauxServeurImap::commandes(), static fn (string $c): bool => str_starts_with($c, 'LOGIN')));
    expect($connexions)->toBe(DepotSuiviBoites::PANNES_MAX)->and(DB::table('notifications')->count())->toBe(1)
        ->and($this->depot->lire($this->ws->id, $this->moi->id)->etat)->toBe('en_panne')
        ->and((int) DB::table('suivi_curseurs')->max('dernier_uid'))->toBe(0);
    $messages = FauxServeurImap::$messages;
    FauxServeurImap::reinitialiser();
    FauxServeurImap::$messages = $messages;
    expect(($this->relever)($boite))->toBe('lue')->and(($this->lignes)())->toHaveCount(1);
})->with([
    'recherche coupée' => [fn () => FauxServeurImap::$panneSurRecherche = true],
    'dossier introuvable' => [fn () => FauxServeurImap::$dossiers = ['(\HasNoChildren) "/" "INBOX"']],
    'refus passager' => [fn () => FauxServeurImap::$refusConnexion = 'NO [UNAVAILABLE] Temporary problem'],
]);

test('débrancher : le mot de passe chiffré est effacé, la relève est impossible, l’historique reste', function () {
    BoiteReliee::deposer(5, RBR_CONTACT, 'm5@zz-boite.test');
    $boite = ($this->brancher)();
    ($this->relever)($boite);
    $lu = $this->depot->ouvrir($this->ws->id, $this->moi->id, $boite);
    config(['crm.suivi_boites.actif' => false]); // le retrait marche même éteint
    expect($this->depot->debrancher($this->ws->id, $this->moi->id))->toBeTrue();
    config(['crm.suivi_boites.actif' => true]);
    FauxServeurImap::$commandes = [];
    BoiteReliee::deposer(6, RBR_CONTACT, 'm6@zz-boite.test');
    expect(($this->relever)($boite))->toBe('fermee')->and(FauxServeurImap::commandes())->toBe([])
        ->and(DB::table('suivi_boites_acces')->whereNotNull('secret_chiffre')->count())->toBe(0)
        ->and(($this->lignes)())->toHaveCount(1)->and(DB::table('suivi_boites')->value('etat'))->toBe('debranchee')
        // Une lecture commencée avant le retrait n'écrit plus rien et ne ravive pas la boîte.
        ->and(app(ConsignerEnvoiExterne::class)->consigner($lu, (new LecteurFactice)->message(), ''))->toBeFalse()
        ->and($this->depot->noter($lu, 'en_panne'))->toBeFalse()->and(($this->lignes)())->toHaveCount(1);
    expect(($this->brancher)())->not->toBe($boite);
});

/** Un message tel que le lecteur le rend. */
final class LecteurFactice
{
    public function message(): MessageEnvoye
    {
        return new MessageEnvoye(9, 'm9@zz-boite.test', [RBR_CONTACT], 'Objet', new DateTimeImmutable('-1 hour'), 100);
    }
}

test('éteint, sans clé, avec une clé invalide ou égale à celle de l’application : rien ne s’enregistre ni ne se lit', function (array $reglage) {
    BoiteReliee::deposer(5, RBR_CONTACT, 'm5@zz-boite.test');
    $boite = ($this->brancher)();
    config($reglage);
    expect(SuiviBoites::ouvert())->toBeFalse()->and(($this->relever)($boite))->toBe('fermee')
        ->and($this->depot->ouvrir($this->ws->id, $this->moi->id, $boite))->toBeNull()
        ->and(app(DemandeReleve::class)->pourEspace($this->ws->id))->toBe(0)
        ->and(FauxServeurImap::commandes())->toBe([])
        ->and(fn () => $this->depot->brancher($this->ws->id, $this->compte($this->ws, 'operator')->id, 'imap.gmail.com', 'x@zz-boite.test', 'x', false))->toThrow(RuntimeException::class)
        ->and(DB::table('suivi_boites')->count())->toBe(1);
})->with([
    'éteint' => [['crm.suivi_boites.actif' => false]],
    'sans clé' => [['crm.suivi_boites.cle' => '']],
    'clé trop courte' => [['crm.suivi_boites.cle' => 'base64:' . base64_encode('court')]],
    'clé de l’application' => [['crm.suivi_boites.cle' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=', 'app.key' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=']],
    'sans clé des empreintes' => [['envoi.cle_empreinte_personnes' => '']],
]);

test('livré éteint : interrupteur faux et clé vide par défaut, aucune planification', function () {
    $defauts = require config_path('crm.php');
    $prevues = implode(' ', array_map(static fn ($e): string => (string) $e->command . $e->description, app(Schedule::class)->events()));
    expect($defauts['suivi_boites'])->toBe(['actif' => false, 'cle' => ''])->and($prevues)->not->toContain('suivi-boites')->not->toContain('ReleverBoiteSuivie');
    config(['crm.suivi_boites.actif' => false]);
    $this->artisan('crm:suivi-boites-relever', ['--workspace' => $this->ws->id])->expectsOutputToContain('éteintes')->assertSuccessful();
});

test('compte fermé ou sorti de l’espace : sa boîte n’est plus lue', function (Closure $sortie) {
    $boite = ($this->brancher)();
    $sortie($this);
    expect(($this->relever)($boite))->toBe('fermee')->and($this->depot->aRelever($this->ws->id))->toBe([])->and(FauxServeurImap::commandes())->toBe([]);
})->with([
    'fermé' => [fn ($t) => DB::table('users')->where('id', $t->moi->id)->update(['deleted_at' => now()])],
    'sorti' => [fn ($t) => DB::table('user_workspaces')->insert(['user_id' => $t->moi->id, 'workspace_id' => $t->ws->id, 'role_slug' => 'operator', 'joined_at' => now(), 'revoked_at' => now()])],
]);

test('hôtes : liste fermée, dans le code et en base ; certificat toujours vérifié, port 993', function () {
    $source = (string) file_get_contents(app_path('Crm/SuiviBoites/LecteurEnvoyes.php'));
    expect(array_keys(HotesSuivis::LISTE))->toBe(['imap.gmail.com', 'imap.zoho.eu', 'imappro.zoho.eu', 'imap.zoho.com', 'imappro.zoho.com'])
        ->and(HotesSuivis::PORT)->toBe(993)->and(LecteurEnvoyes::DELAI_SECONDES)->toBeLessThanOrEqual(15)
        ->and(LecteurEnvoyes::protocoleReel(Config::make())->getCertValidation())->toBeTrue()
        ->and($source)->not->toContain('disableCertValidation')->not->toContain('setCertValidation')
        ->and(fn () => $this->depot->brancher($this->ws->id, $this->moi->id, 'imap.zz-pirate.test', 'x@zz-boite.test', 'x', false))->toThrow(RuntimeException::class)
        ->and(fn () => DB::transaction(fn () => DB::table('suivi_boites')->insert(['workspace_id' => $this->ws->id, 'user_id' => $this->moi->id, 'fournisseur' => 'gmail', 'hote' => 'imap.zz-pirate.test', 'adresse' => 'x@zz-boite.test', 'lire_depuis' => now()])))->toThrow(QueryException::class);
});

test('le certificat d’un inconnu est refusé par le vrai protocole', function () {
    $cle = openssl_pkey_new(['private_key_bits' => 2048]);
    $cert = openssl_csr_sign(openssl_csr_new(['commonName' => 'zz-faux.test'], $cle), null, $cle, 1);
    openssl_x509_export($cert, $pem);
    openssl_pkey_export($cle, $pemCle);
    $fichier = tempnam(sys_get_temp_dir(), 'zz');
    file_put_contents($fichier, $pem . $pemCle);
    $serveur = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) explode(':', stream_socket_get_name($serveur, false))[1];
    $pid = pcntl_fork();
    if ($pid === 0) {
        stream_context_set_option($c = stream_socket_accept($serveur, 10), 'ssl', 'local_cert', $fichier);
        @stream_socket_enable_crypto($c, true, STREAM_CRYPTO_METHOD_TLS_SERVER);
        posix_kill(getmypid(), SIGKILL); // sans rejouer les fins de test du parent
    }
    try {
        $p = LecteurEnvoyes::protocoleReel(Config::make());
        $p->setConnectionTimeout(5);
        expect(fn () => $p->connect('127.0.0.1', $port))->toThrow(ConnectionFailedException::class);
    } finally {
        pcntl_waitpid($pid, $etat);
        unlink($fichier);
    }
});

test('aucun mot de passe en clair : base, journaux, erreurs, file, vidage', function () {
    $journal = [];
    Event::listen(MessageLogged::class, function ($e) use (&$journal): void {
        $journal[] = $e->message . print_r($e->context, true);
    });
    FauxServeurImap::$refusConnexion = 'BAD ' . BoiteReliee::MOT_DE_PASSE;
    $boite = ($this->brancher)();
    $acces = $this->depot->ouvrir($this->ws->id, $this->moi->id, $boite);
    $erreur = null;
    try {
        (new LecteurEnvoyes($acces, static fn () => new FauxProtocoleImap(Config::make(), true, 'ssl')))->ouvrir();
    } catch (Throwable $e) {
        $erreur = $e;
    }
    ($this->relever)($boite);
    $base = '';
    foreach (['suivi_boites', 'suivi_boites_acces', 'suivi_curseurs', 'notifications', 'business_events', 'audit_logs'] as $t) {
        $base .= json_encode(DB::table($t)->get());
    }
    expect($acces->motDePasse)->toBe(BoiteReliee::MOT_DE_PASSE)
        ->and($base . implode('', $journal) . print_r($acces, true) . serialize(new ReleverBoiteSuivieJob($this->moi->id, $boite)))->not->toContain(BoiteReliee::MOT_DE_PASSE)
        ->and($erreur?->getPrevious())->toBeNull()->and((string) $erreur?->getMessage())->toBe('Mot de passe refusé.')
        ->and(fn () => serialize($acces))->toThrow(LogicException::class);
});

test('un chiffré recopié sur la boîte d’un autre ne s’ouvre pas ; un accès ne se change pas, rien ne se supprime', function () {
    $autre = $this->compte($this->ws, 'operator');
    [$a, $b] = [($this->brancher)(), ($this->brancher)(false, $autre)];
    $vole = DB::table('suivi_boites_acces')->where('boite_id', $a)->value('secret_chiffre');
    $refuse = fn (Closure $f) => expect(fn () => DB::transaction($f))->toThrow(QueryException::class);
    $refuse(fn () => DB::table('suivi_boites_acces')->where('boite_id', $b)->update(['secret_chiffre' => $vole]));
    $refuse(fn () => DB::table('suivi_boites_acces')->where('boite_id', $b)->delete());
    $refuse(fn () => DB::table('suivi_boites')->where('id', $b)->delete());
    $refuse(fn () => DB::table('suivi_curseurs')->insert(['workspace_id' => $this->ws->id, 'user_id' => $this->moi->id, 'boite_id' => $b, 'dossier' => 'Sent', 'uid_validity' => 1]));
    DB::table('suivi_boites_acces')->where('boite_id', $b)->update(['secret_chiffre' => null, 'retire_le' => now()]);
    DB::table('suivi_boites_acces')->insert(['workspace_id' => $this->ws->id, 'user_id' => $autre->id, 'boite_id' => $b, 'secret_chiffre' => $vole]);
    expect($this->depot->ouvrir($this->ws->id, $autre->id, $b))->toBeNull()
        ->and($this->depot->ouvrir($this->ws->id, $autre->id, $a))->toBeNull()->and($this->depot->ouvrir($this->ws->id, $this->moi->id, $a))->not->toBeNull();
});

test('citations : seuls les mots de l’auteur restent', function (string $texte, string $html, string $attendu) {
    expect(SansCitation::garder($texte, $html))->toBe($attendu);
})->with([
    'sans citation' => ["Bonjour,\nLe devis est prêt.", '', "Bonjour,\nLe devis est prêt."],
    'chevrons' => ["Oui.\n> ses mots", '', 'Oui.'],
    'Le … a écrit' => ["Oui.\n\nLe mar. 6 janv. 2026 à 09:12, Alex <a@zz.test> a écrit :\n\nses mots", '', 'Oui.'],
    'On … wrote' => ["Yes.\nOn Tue, Jan 6, 2026 at 9:12 AM Alex <a@zz.test>\nwrote:\nhis words", '', 'Yes.'],
    'Zoho' => ["Oui.\n---- On Tue, 06 Jan 2026 09:12:00 +0100 Alex <a@zz.test> wrote ----\nses mots", '', 'Oui.'],
    'bloc De / Objet' => ["Oui.\nDe : Alex\nEnvoyé : mardi\nÀ : moi\nObjet : x\nses mots", '', 'Oui.'],
    'transfert' => ["Pour info.\n---------- Forwarded message ---------\nses mots", '', 'Pour info.'],
    'HTML' => ['', '<p>Oui.</p><div class="gmail_quote">ses mots</div>', 'Oui.'],
    'HTML blockquote' => ['', '<p>Oui.</p><blockquote>ses mots</blockquote>', 'Oui.'],
    'UTF-8 invalide' => ["Oui \xFF\n> ses mots", '', 'Oui ?'],
]);
