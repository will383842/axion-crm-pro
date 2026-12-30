<?php

namespace App\Crm\RelationsLinkedin;

use App\Crm\Collecte\NoticeCollecte;

/**
 * La notice d'information (RGPD art. 14) doit être complète AVANT tout ajout réel de relations : ces personnes n'ont pas
 * donné leurs données elles-mêmes. Mêmes valeurs et même validation que la notice publique ({@see NoticeCollecte}),
 * dites ici en mots simples. Le paragraphe des relations a EN PLUS sa propre validation, éteinte par défaut : une notice
 * déjà validée pour la collecte ne le publie pas. Le contrôle à blanc, qui n'enregistre rien, reste ouvert.
 */
final class NoticeRelations
{
    private const A_COMPLETER = [
        'responsable' => 'le nom du responsable des données',
        'adresse' => 'son adresse postale',
        'contact' => 'une adresse pour le joindre',
    ];

    public const TITRE = 'Vous faites partie des relations LinkedIn du dirigeant';

    /** Le texte soumis à validation (écran) et le texte publié (notice) : un seul et même texte. */
    public const PARAGRAPHE = [
        "Le dirigeant peut garder dans son outil de suivi la liste de ses relations professionnelles, tirée de l'archive officielle qu'il a demandée à LinkedIn : votre prénom, votre nom, le lien de votre profil et la date de mise en relation. Ni votre adresse e-mail, ni vos messages n'en sont repris.",
        "Pourquoi : tenir à jour ses relations professionnelles (intérêt légitime, RGPD, art. 6.1.f). Qui y accède : le dirigeant seul. S'il rattache ensuite cette relation à votre entreprise, elle devient une fiche de contact professionnelle, soumise à cette notice. Aucun message ne part de la liste des relations elle-même.",
        "Combien de temps : tant que la relation existe. Vous pouvez vous y opposer en écrivant à l'adresse de contact ci-dessus : vos prénom, nom et lien sont alors retirés, et une trace minimale est gardée pour que vous n'y reveniez pas.",
    ];

    public static function paragrapheValide(): bool
    {
        return config('notice.relations_valide') === true;
    }

    /** @return array{pret: bool, manques: list<string>, responsable: ?string, contact: ?string, page: string, paragraphe: list<string>} */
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
        if (! self::paragrapheValide()) {
            $manques[] = 'votre validation du paragraphe sur vos relations LinkedIn';
        }

        return [
            'pret' => $manques === [] && NoticeCollecte::manques() === [],
            'manques' => $manques,
            'responsable' => $valeurs['responsable'],
            'contact' => $valeurs['contact'],
            'page' => route('notice.collecte'),
            'paragraphe' => self::PARAGRAPHE,
        ];
    }
}
