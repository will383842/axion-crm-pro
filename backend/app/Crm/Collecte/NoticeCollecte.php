<?php

namespace App\Crm\Collecte;

/**
 * La notice publique (`/notice-collecte`, art. 14 du RGPD) est-elle prête ? Tant qu'un texte reste à compléter ou que la mention « Projet de
 * texte » est affichée, aucun passage RÉEL ne part. Tout vient des réglages `NOTICE_*` (config/notice.php) : rien n'est inventé ici, et ce
 * qui manque est dit sans jamais montrer une valeur.
 */
final class NoticeCollecte
{
    private const A_COMPLETER = [
        'responsable' => 'responsable du traitement à compléter (NOTICE_RESPONSABLE)',
        'adresse' => 'adresse postale à compléter (NOTICE_ADRESSE)',
        'contact' => 'contact à compléter (NOTICE_CONTACT)',
    ];

    /** @return list<string> ce qui manque, en clair ; vide : la notice est prête */
    public static function manques(): array
    {
        $manques = [];
        foreach (self::A_COMPLETER as $cle => $texte) {
            $valeur = trim((string) config('notice.' . $cle));
            if ($valeur === '' || str_contains($valeur, '[') || str_contains($valeur, ']')) { // « [… à renseigner] »
                $manques[] = $texte;
            }
        }
        if (config('notice.valide') !== true) {
            $manques[] = 'mention « Projet de texte » encore affichée, à valider par le responsable du projet (NOTICE_VALIDEE)';
        }

        return $manques;
    }
}
