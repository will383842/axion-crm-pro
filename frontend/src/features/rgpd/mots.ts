/** Les mots des demandes RGPD, communs à « Demandes RGPD » et à « À traiter › Effacements » : la même demande porte le même nom partout. */
export const STATUTS_RGPD: Record<string, string> = { pending: 'À traiter', processing: 'En cours', done: 'Traitée', rejected: 'Rejetée', expired: 'Expirée' };

export const TYPES_RGPD: Record<string, string> = { access: 'Accès', portability: 'Portabilité', erasure: 'Effacement', rectification: 'Rectification', opposition: 'Opposition' };

/** Ce qui se passe quand on traite un effacement. */
export const EXPLICATION_EFFACEMENT =
  'La personne reste à l’écart de tous les envois et ses données sont gardées. Rien n’est supprimé : cette action indique seulement que la mise à l’écart est faite. Une demande déjà traitée ne peut pas l’être une deuxième fois.';
