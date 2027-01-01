<?php

/**
 * L'essai aux témoins éprouve chaque domaine d'envoi, et garde une preuve par domaine : sans livraison récente confirmée chez les six témoins,
 * un domaine n'écrit à aucun vrai destinataire. Vraie chaîne, passerelle distante simulée, données fictives, aucun réseau.
 */

use App\Envoi\Campagnes\RaisonBlocage;
use App\Envoi\Contrat\MessageAEnvoyer;
use App\Envoi\Contrat\ServeurEnvoi;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\Exceptions\EnvoiRefuse;
use App\Envoi\FeuVert\JugementDomaines;
use App\Envoi\FeuVert\ListeFeuVert;
use App\Envoi\Information\DomainesInformation;
use App\Envoi\JourEnvoi;
use App\Envoi\Sante\VueSante;
use App\Envoi\Sequence\SourceExpeditionDb;
use App\Envoi\Temoins\EssaiTemoins;
use App\Envoi\Temoins\MesureFamilles;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccordFeuVert;
use Tests\Support\EspaceTemoins;
use Tests\Support\LienCampagneSequence;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->group('envoi');

beforeEach(function () {
    $this->pki = (string) tempnam(sys_get_temp_dir(), 'temoins-domaine');
    EspaceTemoins::reglages($this->pki);
    config(['envoi.serveur.tolere_transaction_englobante' => true, 'envoi.smtp_tolere_transaction_englobante' => true]); // transaction de RefreshDatabase
    $this->recus = [];
    EspaceTemoins::serveur(function ($r, string $a): ?array {
        $this->recus[] = ['a' => $a, 'message' => base64_decode(json_decode($r->body(), true)['message'])];

        return null;
    });
    $this->ws = EspaceTemoins::creer();
    Artisan::call('envoi:sante');
    $this->un = EspaceTemoins::domaine($this->ws);
    $this->deux = tpdSecondDomaine($this->ws);
});

afterEach(function () {
    Carbon::setTestNow();
    WorkspaceContext::clear();
    @unlink($this->pki);
});

/** Un second domaine prêt : boîte active, adaptateur réel, contrôles du jour verts. */
function tpdSecondDomaine(string $ws): string
{
    $domaine = 'deux-' . substr($ws, 0, 8) . EspaceTemoins::DOMAINE_FIN;
    WorkspaceContext::run($ws, function () use ($ws, $domaine): void {
        $ip = DB::table('envoi_ips')->where('workspace_id', $ws)->value('id');
        DB::table('envoi_domaines')->insert(['workspace_id' => $ws, 'nom' => $domaine, 'achete_le' => '2026-01-01', 'flux' => 'prospection', 'ip_id' => $ip]);
        DB::selectOne('SELECT envoi_domaine_adaptateur_changer(?, ?, ?, ?)', [$ws, $domaine, 'kumo', 'test']);
        DB::table('envoi_boites')->insert(['workspace_id' => $ws, 'adresse' => 'contact@' . $domaine, 'hote' => 'imap.example.test', 'port' => 587, 'identifiants_chiffres' => 'x']);
        $le = now()->format('c');
        DB::table('envoi_controles_dns')->insert(['workspace_id' => $ws, 'domaine' => $domaine, 'controle_le' => $le, 'pret' => true, 'pause' => false]);
        DB::table('envoi_controles_listes')->insert(['workspace_id' => $ws, 'type' => 'domaine', 'ressource' => $domaine, 'statut' => 'non_liste', 'zone' => 'z.example.test', 'pause' => false, 'controle_le' => $le]);
    });

    return $domaine;
}

/** @return array{0: int, 1: string} */
function tpdLancer(string $ws, array $options = []): array
{
    WorkspaceContext::clear();
    $code = Artisan::call('envoi:temoins-envoyer', $options + ['workspace' => $ws, '--auteur' => 'testeur']);

    return [$code, Artisan::output()];
}

/** @return array<string, int> messages reçus par le serveur simulé, par domaine expéditeur */
function tpdParDomaine(array $recus): array
{
    $n = [];
    foreach ($recus as $r) {
        preg_match('~^From: [^\r\n]*@([a-z0-9.-]+)~mi', $r['message'], $m);
        $n[$m[1]] = ($n[$m[1]] ?? 0) + 1;
    }
    ksort($n);

    return $n;
}

/**
 * Ce qu'écrit le tirage quand le serveur confirme l'arrivée des essais partis d'un domaine.
 *
 * @param  int  $combien  nombre de témoins confirmés
 */
function tpdLivrer(string $ws, string $domaine, int $recul = 0, int $combien = 6): void
{
    $jour = JourEnvoi::de()->modify("-{$recul} days");
    $temoins = WorkspaceContext::run($ws, fn () => DB::table('envoi_temoins')->where('workspace_id', $ws)->orderBy('fournisseur')->pluck('empreinte')->all());
    foreach (array_slice($temoins, 0, $combien) as $empreinte) {
        $cle = 'temoin-' . $jour->format('Y-m-d') . '-' . substr((string) $empreinte, 0, 32) . '-' . substr(hash('sha256', $domaine), 0, 16);
        (new DepotSocleDb)->journaliser($ws, MesureFamilles::ESSAI_LIVRE, 'tirage', ['cle' => $cle], $jour);
    }
}

/** Un message ordinaire à un vrai destinataire (mode témoins quitté, feu vert tenu pour valable). */
function tpdEcrire(string $ws, string $domaine): string
{
    $corps = "From: contact@{$domaine}\r\nList-Unsubscribe: <https://app.example.test/u/abc>, <mailto:contact@{$domaine}>\r\nList-Unsubscribe-Post: List-Unsubscribe=One-Click\r\nSubject: S\r\n\r\nCorps";
    $id = (string) Str::uuid();

    return WorkspaceContext::run($ws, function () use ($ws, $domaine, $corps, $id): string {
        try {
            $m = new MessageAEnvoyer($ws, 'dest@client.example.test', "contact@{$domaine}", 'S', $corps, 'k-' . $id, $id, 'rb-' . str_replace('-', '', $id) . '0123456789@bounce.' . $domaine);

            return app(ServeurEnvoi::class)->injecter($m)->accepte ? 'accepte' : 'reporte';
        } catch (EnvoiRefuse $e) {
            return $e->getMessage();
        }
    });
}

/** Une campagne en cours, qui part de cette boîte. */
function tpdCampagne(string $ws, string $boite): string
{
    return WorkspaceContext::run($ws, function () use ($ws, $boite): string {
        $id = (string) Str::uuid();
        DB::table('envoi_campagnes')->insert(['id' => $id, 'workspace_id' => $ws, 'nom' => 'Campagne ZZ', 'cible' => json_encode(['type' => 'liste', 'reference' => 'zz', 'libelle' => 'ZZ']), 'boites' => '{' . $boite . '}', 'nb_etapes' => 1, 'saisie' => '{"contenu":[]}', 'cree_par' => 'test']);
        foreach (['a_valider', 'programmee'] as $i => $statut) {
            DB::table('envoi_campagnes')->where('id', $id)->update(['statut' => $statut, 'version' => $i + 2]);
        }
        $seq = LienCampagneSequence::poser(DB::connection(), $ws, $id, 3, 1);
        DB::table('envoi_campagnes_materialisations')->insert(['campagne_id' => $id, 'workspace_id' => $ws, 'sequence_id' => $seq['sequence']]);
        DB::table('envoi_campagnes_materialisations')->where('campagne_id', $id)->update(['etat' => 'terminee', 'terminee_le' => now(), 'compteurs' => json_encode(['inscrits' => 1, 'membres' => 1, 'retenus' => 1])]);
        DB::table('envoi_campagnes')->where('id', $id)->update(['statut' => 'en_cours', 'version' => $seq['version'] + 1]);
        DB::table('envoi_sequences_gestes')->insert(['workspace_id' => $ws, 'sequence_id' => $seq['sequence'], 'geste' => 'reprise', 'auteur' => 'test']);

        return $id;
    });
}

function tpdOuvrir(string $ws): void
{
    AccordFeuVert::sortirDesTemoins($ws);
    AccordFeuVert::famillesMesurees($ws, now()->toDateTimeImmutable()); // sinon le frein « famille non mesurée » retient à lui seul
    app()->bind(ListeFeuVert::class, fn () => Mockery::mock(ListeFeuVert::class)->shouldReceive('motifsDeNePasContinuer', 'motifsDuDomaine')->andReturn([])->getMock());
}

test('par défaut, chaque domaine écrit à chaque témoin, depuis sa propre boîte ; relancée, rien ne repart', function () {
    [$code, $sortie] = tpdLancer($this->ws);
    expect($code)->toBe(0, $sortie)->and(tpdParDomaine($this->recus))->toBe([$this->deux => 6, $this->un => 6])
        ->and($sortie)->toContain($this->un)->toContain($this->deux)->not->toContain('@');
    [$code, $sortie] = tpdLancer($this->ws);
    expect($code)->toBe(0, $sortie)->and($this->recus)->toHaveCount(12);
});

test('--domaine n’éprouve que ce domaine ; un domaine inconnu est refusé sans rien envoyer', function () {
    [$code, $sortie] = tpdLancer($this->ws, ['--domaine' => Str::upper($this->deux)]);
    expect($code)->toBe(0, $sortie)->and(tpdParDomaine($this->recus))->toBe([$this->deux => 6]);
    [$code, $sortie] = tpdLancer($this->ws, ['--domaine' => 'inconnu.example.test']);
    expect($code)->toBe(1)->and($sortie)->toContain('inconnu')->and($this->recus)->toHaveCount(6);
});

test('un domaine sans preuve récente aux témoins n’écrit à aucun vrai destinataire ; la preuve d’un autre ne vaut pas pour lui', function () {
    tpdOuvrir($this->ws);
    expect(tpdEcrire($this->ws, $this->un))->toContain('domaine_sans_essai_temoin')->and($this->recus)->toBe([]);
    tpdLivrer($this->ws, $this->un);
    expect(tpdEcrire($this->ws, $this->un))->toBe('accepte')
        ->and(tpdEcrire($this->ws, $this->deux))->toContain('domaine_sans_essai_temoin')->and($this->recus)->toHaveCount(1);
});

test('la preuve vaut trois jours et exige les six témoins', function (int $recul, int $combien, bool $permis) {
    tpdOuvrir($this->ws);
    tpdLivrer($this->ws, $this->un, $recul, $combien);
    expect(tpdEcrire($this->ws, $this->un) === 'accepte')->toBe($permis);
})->with([
    'du jour' => [0, 6, true],
    'trois jours' => [3, 6, true],
    'quatre jours' => [4, 6, false],
    'un témoin manque' => [0, 5, false],
]);

test('l’essai d’un domaine compte toujours pour la journée du témoin', function () {
    tpdLivrer($this->ws, $this->deux);
    $mesure = app(MesureFamilles::class);
    expect($mesure->essaiLivreLe($this->ws, 'gmail', JourEnvoi::de()->format('Y-m-d')))->toBeTrue();
});

test('six essais par jour et par domaine au plus, au total', function () {
    $depot = new DepotSocleDb;
    foreach (range(1, 11) as $i) {
        $depot->reserverInjection($this->ws, JourEnvoi::de(), "essai-{$i}", now()->toDateTimeImmutable(), ['essai' => 'temoin']);
    }
    [$code, $sortie] = tpdLancer($this->ws);
    expect($code)->toBe(1)->and($this->recus)->toHaveCount(1)->and(substr_count($sortie, 'reporté'))->toBe(11);
});

test('choix du domaine : celui qui a sa preuve aux témoins d’abord ; en mode témoins, l’ordre d’ajout', function () {
    $ordre = fn (): array => app(SourceExpeditionDb::class)->domainesPrets($this->ws, 'prospection');
    expect($ordre())->toBe([$this->un, $this->deux]);
    tpdOuvrir($this->ws);
    tpdLivrer($this->ws, $this->deux);
    expect($ordre())->toBe([$this->deux, $this->un]);
    tpdLivrer($this->ws, $this->un);
    expect($ordre())->toBe([$this->un, $this->deux]);
});

test('message d’information : jamais confié à un domaine sans preuve aux témoins, en défaut ou à l’écart', function () {
    $le = now()->toIso8601String();
    DB::table('envoi_domaines')->where('workspace_id', $this->ws)->update(['dmarc_verifie_le' => $le, 'spf_verifie_le' => $le, 'dkim_verifie_le' => $le]);
    $enEtat = fn (): array => array_keys(app(DomainesInformation::class)->enEtat($this->ws, app(SourceExpeditionDb::class), now()->toDateTimeImmutable()));
    tpdOuvrir($this->ws);
    expect($enEtat())->toBe([]);
    tpdLivrer($this->ws, $this->deux);
    expect($enEtat())->toBe([$this->deux]);
    tpdLivrer($this->ws, $this->un);
    expect($enEtat())->toBe([$this->un, $this->deux]);
    DB::table('envoi_domaines')->where('workspace_id', $this->ws)->where('nom', $this->un)->update(['ip_id' => null]);
    expect($enEtat())->toBe([$this->deux]);
    (new DepotSocleDb)->journaliser($this->ws, JugementDomaines::COMMANDE_ECART, 'test', ['domaine' => $this->deux, 'ecarte' => true]);
    expect($enEtat())->toBe([]);
});

test('écrans : un domaine sans preuve aux témoins est dit arrêté, avec sa raison ; rien à dire en mode témoins', function () {
    $vue = fn (): array => app(VueSante::class)->pour($this->ws, now()->toDateTimeImmutable(), false);
    $situations = fn (): array => array_column($vue()['departs_domaines'], 'situation', 'nom');
    expect($situations())->toBe([$this->un => 'envoie', $this->deux => 'envoie']);
    tpdOuvrir($this->ws);
    tpdLivrer($this->ws, $this->deux);
    expect($situations())->toBe([$this->un => 'en_defaut', $this->deux => 'envoie'])
        ->and(array_column($vue()['departs_domaines'], 'raisons', 'nom')[$this->un])->toBe([JugementDomaines::PHRASES[JugementDomaines::SANS_ESSAI]])
        ->and($vue()['feu'])->not->toBe('vert');
});

test('« tous » laisse de côté un domaine à l’écart ; un domaine en défaut dit pourquoi il n’a pas écrit', function () {
    (new DepotSocleDb)->journaliser($this->ws, JugementDomaines::COMMANDE_ECART, 'test', ['domaine' => $this->un, 'ecarte' => true]);
    [$code, $sortie] = tpdLancer($this->ws);
    expect($code)->toBe(0, $sortie)->and(tpdParDomaine($this->recus))->toBe([$this->deux => 6])->and($sortie)->not->toContain($this->un);
    (new DepotSocleDb)->journaliser($this->ws, JugementDomaines::COMMANDE_ECART, 'test', ['domaine' => $this->un, 'ecarte' => false]);
    DB::table('envoi_controles_listes')->insert(['workspace_id' => $this->ws, 'type' => 'domaine', 'ressource' => $this->un, 'statut' => 'liste', 'zone' => 'z.example.test', 'pause' => false, 'controle_le' => now()->format('c')]);
    $bilan = app(EssaiTemoins::class)->envoyer($this->ws, $this->un);
    expect(array_unique(array_column($bilan, 'etat')))->toBe(['refusé'])->and($bilan[0]['detail'])->toContain('liste_noire');
});

test('écran des campagnes : celle dont le domaine n’a pas de preuve aux témoins dit pourquoi elle attend', function () {
    $boite = (string) WorkspaceContext::run($this->ws, fn () => DB::table('envoi_boites')->where('adresse', 'contact@' . $this->un)->value('id'));
    $c = tpdCampagne($this->ws, $boite);
    $raison = fn (): ?array => WorkspaceContext::run($this->ws, fn () => (new RaisonBlocage)->pour($this->ws, [DB::table('envoi_campagnes')->where('id', $c)->sole()])[$c]);
    tpdOuvrir($this->ws);
    expect($raison()['message'])->toContain($this->un, 'boîtes témoins', 'Aucun destinataire n’est abandonné')->not->toContain('Les autres domaines continuent');
    tpdLivrer($this->ws, $this->deux);
    expect($raison()['message'])->toContain($this->un, 'boîtes témoins', 'Les autres domaines continuent');
    tpdLivrer($this->ws, $this->un);
    expect($raison()['message'] ?? '')->not->toContain('boîtes témoins');
});
