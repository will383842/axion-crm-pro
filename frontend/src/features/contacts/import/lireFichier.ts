/**
 * Lecture d'un fichier CSV dans le navigateur (aucun envoi : la démo n'a pas
 * de serveur réel). Gère les guillemets, le séparateur « ; », « , » ou tabulation,
 * et reconnaît les colonnes par leur titre.
 */
import type { ChampImport, LigneImport } from '../ajout-rapide/types';

export interface FichierLu {
  colonnes: string[];
  lignes: string[][];
  /** Numéro, dans le texte lu, de la ligne où commence chaque entrée de `lignes` (1 pour la première). */
  numeros: number[];
  /** Ligne d'un guillemet ouvert et jamais refermé (tout ce qui suit est dans une seule cellule) ; null sinon. */
  guillemetOuvert: number | null;
}

function detecterSeparateur(entete: string): string {
  const candidats = [';', ',', '\t'];
  return candidats.reduce((meilleur, c) => (entete.split(c).length > entete.split(meilleur).length ? c : meilleur), ';');
}

export function lireCsv(texte: string, separateurImpose?: string): FichierLu {
  const brut = texte.replace(/^\uFEFF/, '').replace(/\r\n?/g, '\n');
  const separateur = separateurImpose ?? detecterSeparateur(brut.split('\n', 1)[0] ?? '');
  const lignes: Array<{ cellules: string[]; numero: number }> = [];
  let ligne: string[] = [];
  let numero = 1;
  let courante = 1;
  let champ = '';
  let entreGuillemets = false;
  for (let i = 0; i < brut.length; i += 1) {
    const c = brut[i]!;
    if (entreGuillemets) {
      if (c === '"' && brut[i + 1] === '"') {
        champ += '"';
        i += 1;
      } else if (c === '"') entreGuillemets = false;
      else {
        if (c === '\n') courante += 1;
        champ += c;
      }
    // Un guillemet n'ouvre une cellule qu'à son début : au milieu d'un nom, c'est un caractère comme un autre.
    } else if (c === '"' && champ.trim() === '') entreGuillemets = true;
    else if (c === separateur) {
      ligne.push(champ);
      champ = '';
    } else if (c === '\n') {
      ligne.push(champ);
      lignes.push({ cellules: ligne, numero });
      ligne = [];
      champ = '';
      courante += 1;
      numero = courante;
    } else champ += c;
  }
  if (champ !== '' || ligne.length > 0) {
    ligne.push(champ);
    lignes.push({ cellules: ligne, numero });
  }
  const utiles = lignes.filter((l) => l.cellules.some((c) => c.trim() !== ''));
  const [entete, ...corps] = utiles;
  return { colonnes: (entete?.cellules ?? []).map((c) => c.trim()), lignes: corps.map((l) => l.cellules), numeros: corps.map((l) => l.numero), guillemetOuvert: entreGuillemets ? numero : null };
}

export const sansAccents = (t: string): string => t.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/[^a-z]/g, '');

const SYNONYMES: Record<Exclude<ChampImport, 'ignorer'>, string[]> = {
  prenom: ['prenom', 'firstname', 'prenomusuel'],
  nom: ['nom', 'lastname', 'nomdefamille', 'nomfamille'],
  email: ['email', 'mail', 'courriel', 'adresseemail', 'adressemail'],
  organisation: ['organisation', 'entreprise', 'societe', 'denomination', 'organization'],
  fonction: ['fonction', 'poste', 'role', 'titre'],
  provenance: ['provenance', 'source', 'origine'],
};

/** Devine, pour chaque colonne, le champ qu'elle remplit. */
export function deviner(colonnes: readonly string[]): ChampImport[] {
  const pris = new Set<ChampImport>();
  return colonnes.map((c) => {
    const cle = sansAccents(c);
    const trouve = (Object.keys(SYNONYMES) as Array<Exclude<ChampImport, 'ignorer'>>).find((champ) => !pris.has(champ) && SYNONYMES[champ].includes(cle));
    if (trouve === undefined) return 'ignorer';
    pris.add(trouve);
    return trouve;
  });
}

/** Met les lignes lues au format que contrôle et importe le faux serveur. */
export function versLignes(fichier: FichierLu, correspondance: readonly ChampImport[], provenanceParDefaut: string): LigneImport[] {
  return fichier.lignes.map((cellules, i) => {
    const valeur = (champ: ChampImport): string => {
      const rang = correspondance.indexOf(champ);
      return rang === -1 ? '' : (cellules[rang] ?? '').trim();
    };
    return {
      // Numéro de ligne tel que l'affiche un tableur (l'en-tête est la ligne 1).
      ligne: i + 2,
      prenom: valeur('prenom'),
      nom: valeur('nom'),
      email: valeur('email'),
      organisation: valeur('organisation'),
      fonction: valeur('fonction'),
      provenance: valeur('provenance') || provenanceParDefaut,
    };
  });
}

/** Un caractère que le décodage n'a pas su lire (U+FFFD) : prévenir, sans bloquer. */
export const CARACTERES_ILLISIBLES = 'Certains caractères de ce fichier sont illisibles : ils apparaissent comme « \uFFFD ». Vérifiez les noms accentués, ou enregistrez de nouveau le fichier au format « CSV UTF-8 ». Vous pouvez aussi continuer.';
export const aDesIllisibles = (texte: string): boolean => texte.includes('\uFFFD');

const MARQUES: ReadonlyArray<readonly [string, readonly number[]]> = [['utf-8', [0xef, 0xbb, 0xbf]], ['utf-16le', [0xff, 0xfe]], ['utf-16be', [0xfe, 0xff]]];

/**
 * Lit un `File` en texte (FileReader : marche aussi sous jsdom). Le CSV « séparateur : point-virgule » d'Excel est en
 * Windows-1252 : lu en UTF-8, « Lefèvre » perdait son accent pour toujours. Une marque d'encodage en tête fait foi (« Texte Unicode »
 * d'Excel : UTF-16) ; sinon UTF-8 strict d'abord, Windows-1252 à défaut.
 */
export function lireTexte(fichier: Blob): Promise<string> {
  return new Promise((resolve, reject) => {
    const lecteur = new FileReader();
    lecteur.onload = () => {
      const octets = new Uint8Array(lecteur.result as ArrayBuffer);
      const marque = MARQUES.find(([, tete]) => tete.every((octet, i) => octets[i] === octet));
      if (marque !== undefined) {
        resolve(new TextDecoder(marque[0]).decode(octets));
        return;
      }
      try {
        resolve(new TextDecoder('utf-8', { fatal: true }).decode(octets));
      } catch {
        resolve(new TextDecoder('windows-1252').decode(octets));
      }
    };
    lecteur.onerror = () => reject(lecteur.error ?? new Error('Lecture impossible'));
    lecteur.readAsArrayBuffer(fichier);
  });
}
