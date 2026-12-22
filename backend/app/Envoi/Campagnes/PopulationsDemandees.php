<?php

namespace App\Envoi\Campagnes;

/**
 * V2-36 — populations ouvertes par D6 et K-quater, et FLUX de chacune. Un destinataire part par SON flux :
 * contact du CRM => « prospection » ; apporteur au contrat => « reseau ». Aucune population n'envoie quoi que ce soit ici.
 *
 *  - tous_les_contacts : toute fiche de l'espace (cible « tous »), flux prospection.
 *  - segment           : une liste, audience ou étiquette du CRM (cibles existantes), flux prospection.
 *  - tous_les_apporteurs : apporteurs AU CONTRAT seulement (Q2), flux reseau.
 *  - tout_le_monde     : les deux flux, chacun avec ses propres exclusions. Les prospects apporteurs collectés n'en font JAMAIS partie (D9, V4-23).
 */
final class PopulationsDemandees
{
    public const FLUX = [
        'tous_les_contacts' => ['prospection'],
        'segment' => ['prospection'],
        'tous_les_apporteurs' => ['reseau'],
        'tout_le_monde' => ['prospection', 'reseau'],
    ];

    /** @return list<string> */
    public static function flux(string $demande): array
    {
        return self::FLUX[$demande] ?? throw SelectionRefusee::populationNonOuverte();
    }

    /**
     * « Tout le monde » : une adresse d'apporteur au contrat ne reçoit QUE la lettre du réseau, jamais en plus la prospection.
     * Retire du lot de prospection toute empreinte déjà retenue dans le flux réseau (`$empreintesReseau`, empreintes seules, jamais d'adresse) ;
     * le retrait est compté (`doublon`), jamais silencieux.
     *
     * @param  list<string>  $empreintesReseau
     */
    public static function sansDoublonInterFlux(LotDestinataires $prospection, array $empreintesReseau): LotDestinataires
    {
        $deja = array_flip($empreintesReseau);
        $gardes = array_values(array_filter($prospection->destinataires, static fn (Destinataire $d): bool => ! isset($deja[$d->empreinte])));
        $retires = count($prospection->destinataires) - count($gardes);
        $compteurs = $prospection->compteurs;
        $compteurs['doublon'] = ($compteurs['doublon'] ?? 0) + $retires;
        $compteurs['retenus'] = count($gardes);

        return new LotDestinataires($gardes, $compteurs, $prospection->curseurSuivant);
    }
}
