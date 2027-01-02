/** Un geste annulé reste dans l'historique, écrit « annulé » : jamais montré comme valable. */
export function avecAnnule(libelle: string, ligne: { annule_le?: string | null }): string {
  return ligne.annule_le ? `${libelle} · annulé` : libelle;
}
