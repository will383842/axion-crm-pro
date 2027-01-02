/** Les liens faits à partir de données de fiche : rien d'autre que le Web, la messagerie et le téléphone. */

/** `null` si la valeur n'est pas une adresse Web (un « javascript: » enregistré sur une fiche ne devient jamais un lien). */
export function adresseDeSite(valeur: string): string | null {
  const brut = valeur.trim();
  try {
    const url = new URL(/^[a-z][a-z0-9+.-]*:/i.test(brut) ? brut : `https://${brut}`);
    return url.protocol === 'https:' || url.protocol === 'http:' ? url.href : null;
  } catch {
    return null;
  }
}
/** Encodée : une adresse ne peut pas ajouter de destinataire ni de texte au message. */
export const lienCourriel = (adresse: string): string => `mailto:${encodeURIComponent(adresse.trim()).replace(/%40/g, '@')}`;
export const lienAppel = (numero: string): string => `tel:${numero.replace(/[^+\d]/g, '')}`;
