<?php

namespace App\Envoi\Sequence;

/** Ce que le composeur reçoit pour UN message de séquence (fil de relance inclus). */
final class DemandeComposition
{
    /**
     * @param  list<string>  $references
     * @param  array<string, string>  $variables  valeurs NETTOYÉES des champs de fusion (F2a) ; absentes => le repli s'applique
     */
    public function __construct(
        public readonly string $workspaceId,
        public readonly string $destinataire,
        public readonly string $expediteur,
        public readonly string $sujet,
        public readonly string $corps,
        public readonly string $messageId,
        public readonly ?string $inReplyTo,
        public readonly array $references,
        public readonly array $variables = [],
        /** Essai aux témoins seulement : le lien de désinscription est un lien d'essai (`LienEssai`), qui n'oppose personne. */
        public readonly ?string $cleEssai = null,
        /** Réponse écrite par une personne : texte brut, sans version HTML. */
        public readonly bool $texteSeul = false,
    ) {}
}
