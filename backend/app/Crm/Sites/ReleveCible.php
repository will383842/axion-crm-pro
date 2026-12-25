<?php

namespace App\Crm\Sites;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * RELEVER L'E-MAIL ET LE TÉLÉPHONE DE FICHES PRÉCISES (V3-18), avec les
 * commandes gratuites telles qu'elles sont.
 *
 * Ces commandes avancent par identifiant croissant : un site prouvé aujourd'hui
 * sur une fiche déjà dépassée ne serait jamais relu. Le curseur est donc placé
 * juste avant la fiche, la commande lancée pour UNE fiche, puis le curseur
 * remis. Sa valeur est gardée en base pendant ce temps : après un arrêt brutal,
 * `reparer()` la rétablit. À appeler sous le verrou des traitements de sites.
 */
final class ReleveCible
{
    private const SAUVEGARDE = 'enrichissement:avancer:sauvegarde:';

    private const COMMANDES = [
        EmailSiteVerifie::TRAITEMENT => 'crm:entreprises:email-site-verifie',
        TelephoneSiteVerifie::TRAITEMENT => 'crm:entreprises:telephone-site-verifie',
    ];

    /** @param  Closure(string): int  $lancer  lance la commande pour une fiche, rend son code de sortie */
    public function __construct(private readonly string $workspaceId, private readonly Closure $lancer, private readonly FicheEnvoyable $fiches) {}

    /** Rétablit un curseur resté déplacé par un arrêt brutal. */
    public function reparer(): void
    {
        foreach (array_keys(self::COMMANDES) as $traitement) {
            $this->remettre($traitement);
        }
    }

    /** Rend le premier code de sortie non nul, sinon 0. Une fiche opposée entre-temps n'est pas relevée. */
    public function fiche(int $id): int
    {
        foreach (self::COMMANDES as $traitement => $commande) {
            if ($this->fiches->opposees($this->workspaceId, [$id]) !== []) {
                return 0;
            }
            [$sql, $liaisons] = $traitement === EmailSiteVerifie::TRAITEMENT
                ? EmailSiteVerifie::selectionSql($this->workspaceId, $id - 1, 1)
                : TelephoneSiteVerifie::selectionSql($this->workspaceId, $id - 1, 1);
            if ((int) (DB::selectOne($sql, $liaisons)->id ?? 0) !== $id) {
                continue; // la commande lirait une autre fiche
            }
            DB::transaction(function () use ($traitement, $id): void {
                // + 1 : 0 veut dire « rien à rétablir ».
                CurseurTraitement::ecrire($this->workspaceId, self::SAUVEGARDE . $traitement, 1 + (CurseurTraitement::lire($this->workspaceId, $traitement) ?? 0));
                CurseurTraitement::ecrire($this->workspaceId, $traitement, $id - 1);
            });
            try {
                $code = ($this->lancer)($commande);
            } finally {
                $this->remettre($traitement);
            }
            if ($code !== 0) {
                return $code;
            }
        }

        return 0;
    }

    private function remettre(string $traitement): void
    {
        $garde = CurseurTraitement::lire($this->workspaceId, self::SAUVEGARDE . $traitement) ?? 0;
        if ($garde > 0) {
            DB::transaction(function () use ($traitement, $garde): void {
                CurseurTraitement::ecrire($this->workspaceId, $traitement, $garde - 1);
                CurseurTraitement::remettreAZero($this->workspaceId, self::SAUVEGARDE . $traitement);
            });
        }
    }
}
