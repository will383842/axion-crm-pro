<?php

namespace App\Envoi\Droits;

/**
 * ENV-L4B — droits fins de l'envoi, nommés séparément et déclarés en `Gate` (`AuthServiceProvider`), sans migration : chacun s'appuie
 * sur une permission existante, aujourd'hui celle du propriétaire seul. Une permission du même nom, si elle est créée un jour, sera
 * reconnue par `can()` sans toucher aux gardes.
 */
final class DroitsEnvoi
{
    /** Faire partir ou repartir des envois (lancer, reprendre). */
    public const LANCER = 'envoi.lancer';

    /** Passer outre une mise à l'arrêt (réactiver une boîte suspendue). */
    public const FORCER = 'envoi.forcer';

    /** Relever un plafond. Aucune route ne le permet aujourd'hui (`ReglesPrudence` : durcir seulement) ; toute route future exigera ce droit. */
    public const RELEVER_PLAFOND = 'envoi.relever_plafond';

    /** @var array<string, string> droit => permission existante */
    public const DROITS = [
        self::LANCER => 'workspaces.manage',
        self::FORCER => 'workspaces.manage',
        self::RELEVER_PLAFOND => 'workspaces.manage',
    ];
}
