<?php

namespace App\Envoi\Message;

/**
 * Le pied d'information du message unique à l'adresse générale (art. 13 et 14 du RGPD), ajouté par le code à la place du bloc habituel.
 * Raison sociale et adresse postale : identité de l'espace. Durée et contact : `config/notice.php`. Une valeur manquante, une notice non
 * validée ou un texte refusé par le contrôle du contenu ferment l'envoi : on ne complète jamais.
 */
final class MessageAdresseGenerale
{
    public const GABARIT = <<<'TXT'
        Nous écrivons à l'adresse générale de votre entreprise, une seule fois : sans réponse de votre part, nous ne vous relancerons pas.
        Qui nous sommes : [raison sociale], [adresse postale]. Ce message est une proposition commerciale entre professionnels.
        D'où vient cette adresse : [source].
        Ce que nous gardons : le nom, les coordonnées et l'activité de votre entreprise, [durée], pour lui proposer nos services (intérêt légitime, article 6.1.f du RGPD). Ces informations ne sont pas vendues ; seuls notre équipe et nos prestataires d'hébergement et d'envoi y ont accès.
        Ne plus être contactés : cliquez sur « Se désinscrire ». Cela vaut pour toute votre entreprise.
        Si ces informations concernent une personne, elle peut demander à les consulter, les corriger ou les effacer, ou s'y opposer : [contact]. Elle peut aussi saisir la CNIL.
        TXT;

    public static function texte(string $raisonSociale, string $adressePostale, string $source): ?string
    {
        $valeurs = [
            '[raison sociale]' => trim($raisonSociale), '[adresse postale]' => trim($adressePostale), '[source]' => trim($source),
            '[durée]' => trim((string) config('notice.duree')), '[contact]' => trim((string) config('notice.contact')),
        ];
        foreach ($valeurs as $valeur) {
            if ($valeur === '' || str_contains($valeur, '[')) { // « [… à renseigner] »
                return null;
            }
        }
        if (config('notice.valide') !== true) {
            return null;
        }
        $texte = strtr(self::GABARIT, $valeurs);

        return (new ControleurContenu)->analyser([$texte]) === [] ? $texte : null;
    }
}
