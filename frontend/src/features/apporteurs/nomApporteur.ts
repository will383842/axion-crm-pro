/**
 * Le nom d'un apporteur à l'écran, et rien d'autre ailleurs. Isolé exprès : sa mise en ligne attend une confirmation (ADR V2-61). Si la réponse est non,
 * `nomOuReference` rend le titre court et le reste de l'écran ne change pas.
 */
export interface NomRecu {
  reference_externe: string;
  prenom?: string | null;
  nom?: string | null;
  /** Vidé à la demande de la personne : ce n'est pas un oubli du site. */
  nom_efface?: boolean;
}

export const nomDe = (a: NomRecu): string | null => [a.prenom, a.nom].filter(Boolean).join(' ') || null;

/** Sans nom : « Apporteur » et huit signes de la partie propre de la référence. La référence entière reste sur la fiche. */
export const nomOuReference = (a: NomRecu): string => nomDe(a) ?? `Apporteur ${(a.reference_externe.split(':').pop() ?? '').slice(0, 8)}`;
