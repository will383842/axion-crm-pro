/**
 * Lecture, dans le navigateur, du fichier des relations de l'archive LinkedIn : des notes en tête, puis une ligne
 * de titres (anglais ou français). Rien ne part au serveur ici. Seuls le prénom, le nom, le lien du profil et la
 * date sont gardés : l'e-mail, l'entreprise et le poste, s'ils sont là, ne quittent pas le poste.
 */
import { lireCsv, lireTexte, sansAccents } from '@/features/contacts/import/lireFichier';
import type { LigneRelation } from './api';

/** Plafonds du serveur. */
export const PERSONNES_MAX = 30_000;
const LIGNES_AVANT_LES_TITRES = 20;

const TITRES: Record<Exclude<keyof LigneRelation, 'ligne'>, string[]> = {
  prenom: ['firstname', 'prenom'],
  nom: ['lastname', 'nom', 'nomdefamille'],
  url: ['url', 'profileurl', 'urlduprofil', 'liendeprofil', 'lienduprofil', 'lien'],
  date: ['connectedon', 'connectele', 'datedemiseenrelation', 'relationdepuis', 'date'],
};

export type Lecture = { lignes: LigneRelation[] } | { erreur: string };

const PAS_LE_BON = 'Ce fichier n’est pas la liste des relations : choisissez le fichier Connections.csv de votre archive LinkedIn.';

/** La ligne de titres est la première qui a une colonne de lien ET une colonne de nom ; son séparateur vaut pour la suite. */
function trouverTitres(texte: string): { rang: number; separateur: string } | null {
  const debut = texte.split('\n', LIGNES_AVANT_LES_TITRES);
  for (const [rang, ligne] of debut.entries()) {
    for (const separateur of [',', ';', '\t']) {
      const titres = lireCsv(ligne, separateur).colonnes.map(sansAccents);
      if (titres.some((t) => TITRES.url.includes(t)) && titres.some((t) => TITRES.nom.includes(t))) return { rang, separateur };
    }
  }
  return null;
}

export function lireRelations(contenu: string): Lecture {
  const texte = contenu.replace(/^\uFEFF/, '').replace(/\r\n?/g, '\n');
  const titres = trouverTitres(texte);
  if (titres === null) return { erreur: PAS_LE_BON };
  const lu = lireCsv(texte.split('\n').slice(titres.rang).join('\n'), titres.separateur);
  if (lu.lignes.length === 0) return { erreur: 'Ce fichier ne contient aucune personne.' };
  if (lu.lignes.length > PERSONNES_MAX) {
    return { erreur: `Ce fichier contient ${lu.lignes.length.toLocaleString('fr-FR')} personnes : ${PERSONNES_MAX.toLocaleString('fr-FR')} au plus. Découpez-le en plusieurs fichiers.` };
  }
  const cles = lu.colonnes.map(sansAccents);
  const rang = (champ: keyof typeof TITRES): number => cles.findIndex((c) => TITRES[champ].includes(c));
  const rangs = { prenom: rang('prenom'), nom: rang('nom'), url: rang('url'), date: rang('date') };
  return {
    lignes: lu.lignes.map((cellules, i) => ({
      ligne: titres.rang + lu.numeros[i]!,
      prenom: (cellules[rangs.prenom] ?? '').trim(),
      nom: (cellules[rangs.nom] ?? '').trim(),
      url: (cellules[rangs.url] ?? '').trim(),
      date: (cellules[rangs.date] ?? '').trim(),
    })),
  };
}

export async function lireFichierRelations(fichier: File): Promise<Lecture> {
  if (/\.zip$/i.test(fichier.name)) return { erreur: 'Ouvrez d’abord l’archive sur votre ordinateur, puis choisissez le fichier Connections.csv qu’elle contient.' };
  if (/\.xlsx?$/i.test(fichier.name)) return { erreur: 'Choisissez le fichier Connections.csv d’origine, sans l’enregistrer au format Excel.' };
  return lireRelations(await lireTexte(fichier));
}
