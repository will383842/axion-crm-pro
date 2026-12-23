<?php

declare(strict_types=1);

// Routeur de la passerelle LOCALE DE TEST (php -S). FauxKumo : aucun envoi réel. Ne sert QUE le kit de conformité.
require __DIR__.'/../../passerelle/vendor/autoload.php';

use Passerelle\Configuration;
use Passerelle\FauxKumo;
use Passerelle\Passerelle;
use Passerelle\Requete;
use Passerelle\Stockage;

$entetes = [];
foreach (getallheaders() ?: [] as $k => $v) {
    $entetes[strtolower($k)][] = $v;
}
$base = (string) getenv('PASSERELLE_BASE');
// limites.json jetable (ENV-L1B) : sans lui, aucune injection n'est acceptée.
$limites = $base.'.limites.json';
file_put_contents($limites, json_encode([
    'version' => 1, 'domaines_from' => ['client.example.test'], 'hotes_liens' => ['client.example.test'],
    'domaines_interdits' => [], 'domaines_suspendus' => [],
    'plafonds' => ['jour' => 100, 'heure' => 100, 'domaine_jour' => 100, 'global_jour' => 100], 'debit_minute' => 100,
]), LOCK_EX);
chmod($limites, 0644);
$rep = (new Passerelle(static fn (): Stockage => new Stockage($base, static fn (): int => time()), new FauxKumo, Configuration::cles(), limites: $limites, sources: new \Passerelle\Sources($base.'.sources')))
    ->traiter(new Requete($_SERVER['REQUEST_METHOD'] ?? 'GET', $_SERVER['REQUEST_URI'] ?? '/', (string) file_get_contents('php://input'), $entetes));
http_response_code($rep->statut);
foreach ($rep->entetes as $k => $v) {
    header("$k: $v");
}
echo $rep->corps;
