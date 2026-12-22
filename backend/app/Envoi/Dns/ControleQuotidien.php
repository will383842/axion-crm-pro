<?php

namespace App\Envoi\Dns;

use App\Envoi\Depot\DepotSocle;
use Closure;
use DateTimeImmutable;

/**
 * Contrôle quotidien de cohérence d'UN domaine. Branché sur la porte existante sans
 * changer son contrat : un domaine « pas prêt » (PTR incohérent, SPF/DKIM/DMARC en
 * échec) n'est PAS marqué vérifié ce jour, donc la porte le refuse ; DMARC absent
 * ajoute une pause journalisée.
 */
final class ControleQuotidien
{
    public const AUTEUR = 'envoi:controle-dns';

    /** @param Closure(): DateTimeImmutable $maintenant */
    public function __construct(
        private readonly ResolveurDns $dns,
        private readonly DepotControlesDns $controles,
        private readonly DepotSocle $journal,
        private readonly Closure $maintenant,
        private readonly ?DepotParametresDns $parametres = null,
    ) {}

    public function controler(string $workspaceId, ConfigurationDomaine $c): RapportControle
    {
        $quand = ($this->maintenant)();
        $rapport = (new ControleurDns($this->dns))->controler($c);
        $this->controles->enregistrer($workspaceId, $rapport, $quand);

        $this->parametres?->ecrire($workspaceId, $c, $rapport, $this->valeursLues($c), $quand);

        if ($rapport->pause()) {
            $this->journal->journaliser($workspaceId, 'pause_domaine_dmarc_absent', self::AUTEUR, ['domaine' => $c->domaine]);
        }
        if ($rapport->pret()) {
            $this->controles->marquerVerifie($workspaceId, $c->domaine, $quand);
        }

        return $rapport;
    }

    /**
     * Première valeur lue par rôle (tâche planifiée seulement : c'est elle qui a le droit d'interroger le réseau).
     *
     * @return array<string, string>
     */
    private function valeursLues(ConfigurationDomaine $c): array
    {
        $premier = fn (array $l, string $prefixe = ''): ?string => collect($l)->first(fn ($v) => $prefixe === '' || stripos((string) $v, $prefixe) === 0);
        $lues = [
            'spf' => $premier($this->dns->txt($c->domaine), 'v=spf1'),
            'dkim' => $premier($this->dns->txt($c->selecteur . '._domainkey.' . $c->domaine)),
            'dmarc' => $premier($this->dns->txt('_dmarc.' . $c->domaine), 'v=DMARC1'),
            'bounce_mx' => $premier(array_map('strval', $this->dns->mx('bounce.' . $c->domaine))),
        ];

        return array_map('strval', array_filter($lues, fn ($v) => $v !== null));
    }
}
