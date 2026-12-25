<?php

namespace App\Envoi\Liens;

use App\Crm\Collecte\AgentCollecte;
use App\Envoi\Dns\ResolveurDns;
use App\Envoi\Dns\ResolveurDnsSysteme;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * ENV-L5B — l'hôte d'un lien répond-il ? Une requête HEAD sur sa racine, en https puis en http. Toute réponse sous 500 prouve qu'il
 * répond (une redirection aussi : elle n'est JAMAIS suivie). Anti-SSRF : toutes les adresses résolues doivent être publiques, et la
 * connexion est épinglée sur l'adresse contrôlée, sans mandataire ; délais et taille bornés.
 */
final class SondeLiens
{
    public function __construct(private readonly ResolveurDns $dns) {}

    /** @return array{0: bool, 1: string} joignable, puis le détail (jamais le contenu de la réponse) */
    public function sonder(string $hote): array
    {
        try {
            $adresses = [...$this->dns->a($hote), ...$this->dns->aaaa($hote)];
        } catch (Throwable) {
            $adresses = [];
        }
        if ($adresses === []) {
            return [false, 'dns_sans_adresse'];
        }
        foreach ($adresses as $ip) {
            if (! ResolveurDnsSysteme::adressePublique($ip)) {
                return [false, 'adresse_non_publique'];
            }
        }
        $epingle = str_contains($adresses[0], ':') ? '[' . $adresses[0] . ']' : $adresses[0];
        foreach (['https' => 443, 'http' => 80] as $schema => $port) {
            try {
                $code = Http::connectTimeout(4)->timeout(8)->withoutRedirecting()->withHeaders(['User-Agent' => AgentCollecte::userAgent()])
                    ->withOptions(['proxy' => '', 'curl' => [
                        CURLOPT_RESOLVE => [$hote . ':' . $port . ':' . $epingle],
                        CURLOPT_MAXFILESIZE => 65536,
                        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                    ]])->head($schema . '://' . $hote . '/')->status();
            } catch (Throwable) {
                continue;
            }

            // 501 : l'hôte répond, il ne connaît simplement pas HEAD.
            // Une erreur 5xx est une réponse : pas de second essai en http.
            return [$code < 500 || $code === 501, $schema . '_' . $code];
        }

        return [false, 'connexion_impossible'];
    }
}
