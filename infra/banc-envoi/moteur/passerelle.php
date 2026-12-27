<?php

declare(strict_types=1);

// Passerelle du BANC seulement : construit KumoHttp directement (réseau internal, aucune sortie). La variable
// d'envoi réel n'est ni lue ni posée ici ; le serveur réel passe par public/index.php, inchangé.
spl_autoload_register(static function (string $c): void {
    if (str_starts_with($c, 'Passerelle\\')) {
        require '/passerelle/src/'.str_replace('\\', '/', substr($c, 11)).'.php';
    }
});

const MOTEUR = 'http://127.0.0.1:8000';
const WS_A = '11111111-1111-4111-8111-111111111111';
const WS_B = '22222222-2222-4222-8222-222222222222';

/** @return array{0: int, 1: string} appel direct du moteur, pour le banc : code HTTP et corps */
function moteur(string $methode, string $chemin, ?array $corps = null): array
{
    $ch = curl_init(MOTEUR.$chemin);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $methode, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => $corps === null ? '' : json_encode($corps)]);
    $rep = curl_exec($ch);

    return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), is_string($rep) ? $rep : ''];
}

/** Noms des champs et types, jamais les valeurs. */
function types(mixed $v): mixed
{
    return is_array($v) ? array_map(types(...), $v) : get_debug_type($v);
}

/** La FORME d'une réponse, jamais son contenu ; hors JSON, la longueur seule. */
function forme(string $corps): string
{
    $d = json_decode($corps, true);

    return json_last_error() === JSON_ERROR_NONE ? 'JSON '.json_encode(types($d)) : 'pas du JSON, '.strlen($corps).' octets';
}

$stockage = new Passerelle\Stockage('/var/lib/passerelle/passerelle.sqlite', static fn (): int => time());
$sources = new Passerelle\Sources('/etc/axion-envoi/sources.json');

// Outils du banc, hors contrat : ils n'existent pas dans la vraie passerelle.
if ($_SERVER['REQUEST_URI'] === '/banc/pret') {
    http_response_code(moteur('GET', '/api/check-liveness/v1')[0] === 200 ? 200 : 503);

    return;
}
if ($_SERVER['REQUEST_URI'] === '/banc/formes') {
    [$c1, $pose] = moteur('POST', '/api/admin/suspend/v1', ['tenant' => 'forme-du-banc', 'reason' => 'forme', 'duration' => '1m']);
    [$c2, $liste] = moteur('GET', '/api/admin/suspend/v1');
    [$c3, $levee] = moteur('DELETE', '/api/admin/suspend/v1', ['id' => json_decode($pose, true)['id'] ?? '']);
    [$c4, $vide] = moteur('GET', '/api/admin/suspend/v1');
    echo "suspension : $c1, ".forme($pose)."\nliste : $c2, ".forme($liste)."\nlevee : $c3, ".forme($levee)."\nliste apres levee : $c4, ".forme($vide)."\n";

    return;
}
if ($_SERVER['REQUEST_URI'] === '/banc/relancer') {
    // Le moteur attendrait ~20 min avant son prochain essai : on le demande tout de suite, sans rien changer aux messages ni aux files.
    foreach ([WS_A, WS_B] as $ws) {
        foreach ($sources->etat()['etiquettes'] as $etiquette) {
            $code = moteur('POST', '/api/admin/rebind/v1', ['tenant' => $ws.'.'.$etiquette, 'reason' => 'banc', 'data' => new stdClass, 'always_flush' => true])[0];
            if ($code !== 200) {
                http_response_code(502);
                echo $code;

                return;
            }
        }
    }

    return;
}

$kumo = new Passerelle\KumoHttp(MOTEUR, $stockage, $sources);
$entetes = [];
foreach (getallheaders() as $k => $v) {
    $entetes[strtolower($k)][] = $v;
}
$cle = (string) getenv('BANC_CLE');
$passerelle = new Passerelle\Passerelle($stockage, $kumo, [WS_A => $cle, WS_B => $cle], limites: '/banc/limites.json', sources: $sources, arret: new Passerelle\Arret(Passerelle\Arret::DOSSIER));
$rep = $passerelle->traiter(new Passerelle\Requete($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI'], (string) file_get_contents('php://input'), $entetes));
http_response_code($rep->statut);
foreach ($rep->entetes as $k => $v) {
    header("$k: $v");
}
echo $rep->corps;
