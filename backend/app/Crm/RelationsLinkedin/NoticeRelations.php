<?php

namespace App\Crm\RelationsLinkedin;

use App\Crm\Collecte\NoticeCollecte;

/**
 * La notice d'information (RGPD art. 14) doit être complète AVANT tout ajout réel de relations : ces personnes n'ont pas
 * donné leurs données elles-mêmes. Mêmes valeurs et même validation que la notice publique ({@see NoticeCollecte}),
 * dites ici en mots simples. Le contrôle à blanc, qui n'enregistre rien, reste ouvert.
 */
final class NoticeRelations
{
    private const A_COMPLETER = [
        'responsable' => 'le nom du responsable des données',
        'adresse' => 'son adresse postale',
        'contact' => 'une adresse pour le joindre',
    ];

    /** @return array{pret: bool, manques: list<string>, responsable: ?string, contact: ?string, page: string} */
    public static function etat(): array
    {
        $manques = [];
        $valeurs = [];
        foreach (self::A_COMPLETER as $cle => $texte) {
            $valeur = trim((string) config('notice.' . $cle));
            if ($valeur === '' || str_contains($valeur, '[') || str_contains($valeur, ']')) {
                $manques[] = $texte;
                $valeur = null;
            }
            $valeurs[$cle] = $valeur;
        }
        if (config('notice.valide') !== true) {
            $manques[] = 'votre validation du texte de la notice';
        }

        return [
            'pret' => $manques === [] && NoticeCollecte::manques() === [],
            'manques' => $manques,
            'responsable' => $valeurs['responsable'],
            'contact' => $valeurs['contact'],
            'page' => route('notice.collecte'),
        ];
    }
}
