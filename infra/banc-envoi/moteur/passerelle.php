<?php

declare(strict_types=1);

// Passerelle du BANC seulement : construit KumoHttp directement (réseau internal, aucune sortie). La variable
// d'envoi réel n'est ni lue ni posée ici ; le serveur réel passe par public/index.php, inchangé.
spl_autoload_register(static function (string $c): void {
    if (str_starts_with($c, 'Passerelle\\')) {
        require '/passerelle/src/'.str_replace('\\', '/', substr($c, 11)).'.php';
    }
});

$stockage = new Passerelle\Stockage('/tmp/passerelle.sqlite', static fn (): int => time());
$sources = new Passerelle\Sources('/etc/axion-envoi/sources.json');
$kumo = new Passerelle\KumoHttp('http://127.0.0.1:8000', $stockage, $sources);
$entetes = [];
foreach (getallheaders() as $k => $v) {
    $entetes[strtolower($k)][] = $v;
}
$passerelle = new Passerelle\Passerelle($stockage, $kumo, ['11111111-1111-4111-8111-111111111111' => (string) getenv('BANC_CLE')], limites: '/banc/limites.json', sources: $sources);
$rep = $passerelle->traiter(new Passerelle\Requete($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI'], (string) file_get_contents('php://input'), $entetes));
http_response_code($rep->statut);
foreach ($rep->entetes as $k => $v) {
    header("$k: $v");
}
echo $rep->corps;
