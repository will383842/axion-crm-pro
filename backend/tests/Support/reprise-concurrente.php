<?php

/**
 * Sous-processus des tests « arrêt pendant une reprise » : lance UNE commande artisan comme en service (auto-commit, rôle applicatif, aucun
 * contexte d'espace), avec la vraie chaîne d'envoi. Seule la passerelle distante est simulée : ce qu'elle a suspendu vit dans un fichier
 * partagé entre processus. Points de rendez-vous : à l'étape `point`, écrit `<dossier>/atteint`, puis attend `<dossier>/continuer`.
 * Usage : php reprise-concurrente.php '<json>' ; clés : dossier, commande, arguments, point (drapeau|feu_vert|hote|serveur|evenements:<curseur>), panne (hote|k1|echec),
 * nom (suffixe des fichiers de rendez-vous), evenements (nombre d'événements que sert la passerelle).
 * Sortie : UNE ligne JSON {code, sortie}.
 */

require __DIR__ . '/garde_environnement_ouvrier.php'; // première instruction : hors APP_ENV=testing, arrêt code 3

use App\Envoi\Depot\DepotSocle;
use App\Envoi\FeuVert\DepotPreuves;
use App\Envoi\FeuVert\ListeFeuVert;
use App\Envoi\Sante\DepotSante;
use App\Envoi\Serveur\SignatureEnvoi;
use App\Envoi\Smtp\ResolveurHote;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\TemoinDeTest;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
TemoinDeTest::poser($app); // base de test tenue pour constatée saine, comme dans `Tests\TestCase`

$o = json_decode($argv[1], true, 8, JSON_THROW_ON_ERROR) + ['arguments' => [], 'point' => '', 'panne' => '', 'nom' => '', 'evenements' => 0];
$dossier = $o['dossier'];
$rendezVous = function (string $ici) use ($o, $dossier): void {
    static $passe = false;
    if ($passe || $o['point'] !== $ici) {
        return;
    }
    $passe = true;
    touch($dossier . '/atteint' . $o['nom']);
    for ($i = 0; $i < 3000 && ! file_exists($dossier . '/continuer' . $o['nom']); $i++) {
        usleep(10_000);
    }
};
$pki = $dossier . '/pki' . getmypid();
file_put_contents($pki, "-----BEGIN FAKE-----\n-----END FAKE-----\n");
config([
    'envoi.reel_actif' => true, 'envoi.k1_actif' => $o['panne'] !== 'k1', 'envoi.cle_empreinte' => str_repeat('A', 40),
    'envoi.serveur.secrets' => ['srv1' => 'secret-de-test'], 'envoi.serveur.urls' => ['srv1' => 'https://envoi.exemple.test'],
    'envoi.serveur.ca_path' => $pki, 'envoi.serveur.client_cert_path' => $pki, 'envoi.serveur.client_key_path' => $pki,
]);
$app->instance(ResolveurHote::class, new class($rendezVous, $o['panne'] === 'hote') implements ResolveurHote
{
    public function __construct(private readonly Closure $rendezVous, private readonly bool $panne) {}

    public function resoudre(string $hote): array
    {
        ($this->rendezVous)('hote');

        return $this->panne ? [] : ['93.184.216.34'];
    }
});
$app->bind(ListeFeuVert::class, fn () => new class(app(DepotPreuves::class), app(DepotSante::class), $rendezVous) extends ListeFeuVert
{
    public function __construct(DepotPreuves $p, DepotSante $s, private readonly Closure $rendezVous)
    {
        parent::__construct($p, $s);
    }

    /** État de chaque domaine : prouvé sur la vraie liste dans FeuVertContinuerTest. */
    public function motifsDuDomaine(string $ws, string $domaine): array
    {
        return [];
    }

    public function motifsDeNePasContinuer(string $ws): array
    {
        $motifs = app(DepotSocle::class)->toutArreter($ws) ? ['arret_general'] : [];
        ($this->rendezVous)('feu_vert');

        return $motifs;
    }
});
Http::preventStrayRequests();
Http::fake(['*' => function (Request $r) use ($o, $dossier, $rendezVous) {
    $ws = $r->header('X-Envoi-Workspace')[0];
    if ($r->method() === 'GET') { // lecture des événements : lots numérotés sans trou
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
        $fin = min((int) $o['evenements'], (int) $q['curseur'] + (int) $q['limite']);
        $lot = (int) $q['curseur'] >= $fin ? [] : array_map(fn (int $i): array => ['event_id' => 'e' . $i, 'seq' => $i, 'type' => 'livre', 'id_injection' => ''], range((int) $q['curseur'] + 1, $fin));
        $rendezVous('evenements:' . (int) $q['curseur']);
        $corps = json_encode(['workspace_id' => $ws, 'epoque' => '0123456789abcdef', 'evenements' => $lot, 'curseur_suivant' => (string) $fin], JSON_THROW_ON_ERROR);
        $sig = SignatureEnvoi::signer('secret-de-test', SignatureEnvoi::chargeReponse($r->header('X-Envoi-Nonce')[0], $ws, 200, $corps));

        return Http::response($corps, 200, ['X-Envoi-Signature' => SignatureEnvoi::entete('1', $sig)]);
    }
    $commande = basename($r->url());
    $commande === 'reprise' && $rendezVous('serveur'); // reçue, pas encore appliquée
    file_put_contents($dossier . '/recus', "{$ws} {$commande}\n", FILE_APPEND | LOCK_EX);
    $ok = $o['panne'] !== 'echec';
    $ok && file_put_contents($dossier . '/etat-' . $ws, $commande === 'pause' ? 'suspendu' : 'repris', LOCK_EX);
    $statut = $ok ? 200 : 502;
    $corps = json_encode(['workspace_id' => $ws, 'commande_id' => json_decode($r->body(), true)['commande_id'], 'statut' => $ok ? 'ok' : 'echec'], JSON_THROW_ON_ERROR);
    $sig = SignatureEnvoi::signer('secret-de-test', SignatureEnvoi::chargeReponse($r->header('X-Envoi-Nonce')[0], $ws, $statut, $corps));

    return Http::response($corps, $statut, ['X-Envoi-Signature' => SignatureEnvoi::entete('1', $sig)]);
}]);
DB::setDefaultConnection('pgsql_app');
DB::listen(function ($q) use ($rendezVous): void {
    str_starts_with($q->sql, 'update "envoi_drapeaux"') && $rendezVous('drapeau'); // drapeau levé, transaction encore ouverte
});
$code = Artisan::call($o['commande'], $o['arguments']);
echo json_encode(['code' => $code, 'sortie' => Artisan::output()], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), "\n";
exit(0);
