<?php

namespace App\Envoi\Dns;

use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Parcourt tous les domaines d'envoi : une erreur sur un domaine (ou sur la lecture des
 * domaines d'un espace) est comptée puis le lot continue. Les avertissements ne citent
 * jamais le nom du domaine.
 */
final class ControleDnsLot
{
    /**
     * @param  array<string, array<string, string>>  $config
     * @param  Closure(): iterable<string>  $espaces
     * @param  Closure(string): iterable<string>  $domainesDe
     * @param  Closure(string, string=, string=): void  $avertir  message, puis espace et domaine s'il n'a pas de configuration
     * @param  Closure(string): void  $afficher
     * @param  ?Closure(string, ConfigurationDomaine): ConfigurationDomaine  $nommer  espace et domaine -> le même, avec le nom réellement annoncé
     */
    public function __construct(
        private readonly ControleQuotidien $controle,
        private readonly array $config,
        private readonly Closure $espaces,
        private readonly Closure $domainesDe,
        private readonly Closure $avertir,
        private readonly Closure $afficher,
        private readonly ?Closure $nommer = null,
    ) {}

    /** @return int nombre de domaines (ou lectures) en échec */
    public function executer(): int
    {
        $echecs = 0;
        try {
            $espaces = [...($this->espaces)()];
        } catch (Throwable) {
            ($this->avertir)('ALERTE : lecture de la liste des espaces impossible : aucun domaine contrôlé');

            return 1;
        }
        foreach ($espaces as $ws) {
            $ws = (string) $ws;
            try {
                $noms = [...($this->domainesDe)($ws)];
            } catch (Throwable) {
                $echecs++;
                ($this->avertir)('lecture des domaines d\'un espace impossible : espace ignoré');

                continue;
            }
            foreach ($noms as $nom) {
                $p = $this->config[(string) $nom] ?? null;
                if ($p === null) {
                    $echecs++; // un domaine d'envoi non contrôlé n'est pas « tout va bien »
                    ($this->avertir)('ALERTE : domaine sans configuration DNS : non contrôlé', $ws, (string) $nom);

                    continue;
                }
                try {
                    $c = new ConfigurationDomaine((string) $nom, (string) ($p['selecteur'] ?? ''), (string) ($p['helo'] ?? ''), (string) ($p['ip'] ?? ''));
                } catch (InvalidArgumentException) {
                    $echecs++;
                    ($this->avertir)('configuration DNS invalide : non contrôlé');

                    continue;
                }
                try {
                    $regle = $c->helo;
                    $c = $this->nommer === null ? $c : ($this->nommer)($ws, $c);
                    $this->direLeNom($c, $regle);
                    $r = $this->controle->controler($ws, $c);
                    ($this->afficher)(sprintf('%s : %s%s', $c->domaine, $r->pret() ? 'prêt' : 'pas prêt', $r->pause() ? ' (pause)' : ''));
                } catch (Throwable) {
                    $echecs++;
                    ($this->avertir)('contrôle DNS en échec pour un domaine : suite du lot');
                }
            }
        }

        return $echecs;
    }

    private function direLeNom(ConfigurationDomaine $c, string $regle): void
    {
        if ($c->origine === OrigineNom::ILLISIBLE) {
            ($this->avertir)('ALERTE : le serveur d\'envoi n\'a pas donné le nom annoncé depuis l\'IP d\'un domaine : pas prêt');
        } elseif ($c->origine === OrigineNom::REGLAGE && $this->nommer !== null) {
            ($this->avertir)('nom annoncé pas encore lu sur le serveur d\'envoi : DNS inverse comparé au seul réglage');
        } elseif ($c->helo !== $regle) {
            ($this->avertir)('le serveur d\'envoi annonce un autre nom que le réglage « helo » : c\'est le nom annoncé qui est contrôlé ; corriger ENVOI_DNS_DOMAINES');
        }
    }
}
