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
     * le retrait est compté, jamais silencieux : dans `doublon` (l'invariant `membres = retenus + Σ MOTIFS` reste vrai, `doublon` et `retenus`
     * bougent du même nombre) et, pour distinguer la cause, dans le sous-compte `doublon_inter_flux` (hors de la somme, comme
     * `retenus_repli_generique`). Si un destinataire retiré était un repli générique, `retenus_repli_generique` baisse d'autant (quand la clé existe).
     *
     * ATTENTION : ne traite qu'UNE page de prospection (`curseurSuivant` conservé). Ce n'est correct que si l'appelant passe les empreintes de TOUT
     * le flux réseau, pas celles de sa propre page. `PopulationsDemandees` n'est branchée nulle part encore.
     *
     * @param  list<string>  $empreintesReseau
     */
    public static function sansDoublonInterFlux(LotDestinataires $prospection, array $empreintesReseau): LotDestinataires
    {
        $deja = array_flip($empreintesReseau);
        $gardes = [];
        $replisRetires = 0;
        foreach ($prospection->destinataires as $d) {
            if (isset($deja[$d->empreinte])) {
                $replisRetires += $d->repliGenerique ? 1 : 0;

                continue;
            }
            $gardes[] = $d;
        }
        $retires = count($prospection->destinataires) - count($gardes);
        $compteurs = $prospection->compteurs;
        $compteurs['doublon'] = ($compteurs['doublon'] ?? 0) + $retires;
        $compteurs['doublon_inter_flux'] = ($compteurs['doublon_inter_flux'] ?? 0) + $retires;
        $compteurs['retenus'] = count($gardes);
        if (array_key_exists('retenus_repli_generique', $compteurs)) {
            $compteurs['retenus_repli_generique'] = max(0, $compteurs['retenus_repli_generique'] - $replisRetires);
        }

        return new LotDestinataires($gardes, $compteurs, $prospection->curseurSuivant);
    }
}
