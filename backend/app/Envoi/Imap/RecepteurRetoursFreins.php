<?php

namespace App\Envoi\Imap;

use App\Envoi\Contrat\EvenementEnvoi;
use App\Envoi\Retours\AppliquerRetour;

/**
 * Alimente les freins de L7 : chaque retour qui compte (réponse humaine, désinscription, plainte, rebond dur, rebond mou)
 * est transmis à `AppliquerRetour` sous la forme d'un `EvenementEnvoi`. L'identifiant de l'événement est
 * l'EMPREINTE DU MESSAGE (stable : ni UID, ni UIDVALIDITY), pour que L7 compte une seule fois.
 */
final class RecepteurRetoursFreins implements RecepteurRetours
{
    private const TYPES = [
        'reponse_humaine' => 'reponse',
        'desinscription' => 'desinscription',
        'hostile' => 'plainte',
        'rebond_dur' => 'rebond_dur',
        'rebond_mou' => 'rebond_mou',
    ];

    public function __construct(private readonly AppliquerRetour $freins) {}

    public function recevoir(string $workspaceId, RetourDetecte $retour): void
    {
        // Refus de politique 5.7.x : le classificateur le range en « auto_reponse » (ce n'est PAS une adresse morte, aucun arrêt),
        // mais il compte pour le frein PAR DOMAINE (`refus_5_7x`).
        if ($retour->classe === ClasseRetour::AutoReponse && $retour->codeDsn !== null && preg_match('/^5\.7\.\d{1,3}$/', $retour->codeDsn) === 1) {
            $this->freins->appliquer($workspaceId, new EvenementEnvoi($retour->cle . '#refus57x', 'refus_5_7x', $retour->idInjection, $retour->adresse));

            return;
        }
        $type = self::TYPES[$retour->classe->value] ?? null;
        if ($type === null) {
            return;
        }
        $this->freins->appliquer($workspaceId, new EvenementEnvoi($retour->cle, $type, $retour->idInjection, $retour->adresse));
    }
}
