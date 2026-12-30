/** Accords et phrases communes de « Mes relations LinkedIn ». */
export const nombre = (n: number): string => n.toLocaleString('fr-FR');
export const pluriel = (n: number, un: string, plusieurs: string): string => `${nombre(n)} ${n > 1 ? plusieurs : un}`;

export const AJOUT_FERME = 'L’ajout n’est pas encore ouvert : vous pouvez contrôler votre fichier, rien ne sera enregistré.';
export const AUCUN_EMAIL = 'Elles ne recevront aucun e-mail : elles n’ont ni entreprise ni adresse.';

/** « ligne 7 » ou « lignes 4, 9, 12 » (cinquante au plus). */
export function numeros(lignes: readonly number[]): string {
  const vus = lignes.slice(0, 50).join(', ');
  return `${lignes.length > 1 ? 'lignes' : 'ligne'} ${vus}${lignes.length > 50 ? '…' : ''}`;
}
