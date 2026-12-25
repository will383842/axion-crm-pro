/**
 * Passer d'une fiche à une autre remonte l'écran : une saisie faite sur A n'est jamais enregistrée sur B. Changer de page ou de filtre ne
 * remonte rien. Exception, l'éditeur de message : après « Nouveau message » l'adresse change, et l'annonce de l'enregistrement
 * disparaîtrait ; il se vide déjà par sa propre clé.
 */
export const remonterParFiche = ({ routeId, params }: { routeId: string; params: object }): object | undefined =>
  routeId.endsWith('/envoi/campagnes/messages/$messageId') ? undefined : params;
