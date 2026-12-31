<?php

namespace App\Envoi\Dns;

use App\Envoi\Serveur\ClientServeurEnvoiHmac;
use App\Envoi\Serveur\ServeurEnvoiRefuse;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Nom que le serveur d'envoi annonce depuis chaque IP (`noms_annonces` de GET /v1/sante, réponse signée). Lecture seule, une fois
 * par espace. Le moteur refuse un message si sa liste donne un autre nom que celui-ci.
 */
final class NomsAnnonces
{
    /** Une coupure brève ne doit pas fermer un domaine jusqu'au contrôle du lendemain. */
    private const ESSAIS = 3;

    private const ATTENTE_SECONDES = 3;

    /** @var array<string, ?array<string, string>> */
    private array $lus = [];

    public function __construct(private readonly ClientServeurEnvoiHmac $client) {}

    /** La configuration du domaine, avec le nom réellement annoncé depuis son IP quand le serveur le donne. */
    public function appliquer(string $ws, ConfigurationDomaine $c): ConfigurationDomaine
    {
        if (! array_key_exists($ws, $this->lus)) {
            $this->lus[$ws] = $this->lire($ws);
        }
        $noms = $this->lus[$ws];

        return $c->avecNomAnnonce($noms[ConfigurationDomaine::normaliserIp($c->ip)] ?? null, $noms !== null && $this->partParLeServeur($ws, $c->domaine));
    }

    /** @return ?array<string, string> IP normalisée => nom ; null : liaison éteinte, rien n'est demandé */
    private function lire(string $ws): ?array
    {
        if (config('envoi.reel_actif') !== true || config('envoi.k1_actif') !== true) {
            return null;
        }
        $sources = WorkspaceContext::run($ws, fn () => DB::table('envoi_serveurs')->where('workspace_id', $ws)->where('actif', true)->pluck('source')->all());
        if (count($sources) !== 1) {
            return []; // comme la fabrique : aucune supposition
        }
        for ($essai = 1; $essai <= self::ESSAIS; $essai++) {
            try {
                return self::noms($this->client->lireSante($ws, (string) $sources[0])['noms_annonces'] ?? null);
            } catch (Throwable $e) {
                Log::warning('envoi:controle-dns : noms annoncés non lus sur le serveur d’envoi.', ['workspace_id' => $ws, 'essai' => $essai, 'exception' => $e::class]);
                if ($e instanceof ServeurEnvoiRefuse && $e->estConfiguration()) {
                    break;
                }
                if ($essai < self::ESSAIS) {
                    Sleep::for(self::ATTENTE_SECONDES)->seconds();
                }
            }
        }

        return [];
    }

    /** @return array<string, string> une entrée mal formée est ignorée : son IP reste sans nom */
    private static function noms(mixed $brut): array
    {
        $noms = [];
        foreach (is_array($brut) ? $brut : [] as $ip => $nom) {
            if (filter_var($ip, FILTER_VALIDATE_IP) !== false && is_string($nom) && ConfigurationDomaine::nomValide($nom)) {
                $noms[ConfigurationDomaine::normaliserIp((string) $ip)] = $nom;
            }
        }

        return $noms;
    }

    private function partParLeServeur(string $ws, string $domaine): bool
    {
        return WorkspaceContext::run($ws, fn (): bool => DB::table('envoi_domaines')->where('workspace_id', $ws)->where('nom', $domaine)->where('adaptateur', 'kumo')->exists());
    }
}
