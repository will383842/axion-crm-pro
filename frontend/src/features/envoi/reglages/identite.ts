/** Identité de l'expéditeur : ce qui manque pour écrire, les contrôles du serveur, et le texte proposé à relire. */
import type { Identite } from '@/features/envoi/conformite/composants/api';

/** Sans l'un de ces champs, le serveur ne compose aucun message (`SourceExpeditionDb::CHAMPS_OBLIGATOIRES`). */
const OBLIGATOIRES = [
  ['raison_sociale', 'la raison sociale'],
  ['adresse_postale', 'l’adresse postale'],
  ['bloc_information', 'le bloc d’information (art. 14)'],
] as const;

export function manquantsIdentite(i: Identite): string[] {
  return OBLIGATOIRES.filter(([champ]) => (i[champ] ?? '').trim() === '').map(([, nom]) => nom);
}

export const LONGUEURS = { raison_sociale: 200, forme: 50, adresse_postale: 500, signature: 2000, bloc_information: 4000 } as const;

const NOMS: Record<keyof typeof LONGUEURS, string> = {
  raison_sociale: 'La raison sociale',
  forme: 'La forme',
  adresse_postale: 'L’adresse postale',
  signature: 'La signature',
  bloc_information: 'Le bloc d’information',
};

/** « [à compléter » quelle que soit sa forme : majuscules, accents absents ou décomposés, espaces (même insécables). */
function resteACompleter(texte: string): boolean {
  return /\[\s*a\s*completer/i.test(texte.normalize('NFD').replace(/\p{Mn}+/gu, ''));
}

/** Les mêmes contrôles que le serveur ; `null` : rien à redire. */
export function refusIdentite(i: Identite): string | null {
  for (const champ of Object.keys(LONGUEURS) as Array<keyof typeof LONGUEURS>) {
    const valeur = i[champ] ?? '';
    if (valeur.length > LONGUEURS[champ]) return `${NOMS[champ]} dépasse ${LONGUEURS[champ]} caractères.`;
    if (/[{}]/.test(valeur)) return `${NOMS[champ]} ne peut pas contenir d’accolade : ce texte part tel quel. Retirez-la.`;
  }
  if (resteACompleter(i.bloc_information)) return 'Le bloc d’information contient encore un passage « [à compléter ] » : complétez-le avant d’enregistrer.';
  const rdv = i.lien_rendez_vous;
  if (rdv !== null && rdv !== undefined && (rdv.length > 500 || !rdv.startsWith('https://'))) return 'Le lien de rendez-vous doit être une adresse https.';
  return null;
}

/** Proposition seulement : elle n'entre dans le champ que si la personne la reprend, et les passages à compléter bloquent l'enregistrement. */
export function texteArt14Propose(raisonSociale: string): string {
  const qui = raisonSociale.trim() === '' ? '[à compléter : votre raison sociale]' : raisonSociale.trim();
  return [
    `Pourquoi ce message : ${qui} vous écrit au titre de votre activité professionnelle, dans son intérêt légitime à se faire connaître des professionnels.`,
    'Vos données : nom, fonction, adresse e-mail professionnelle et organisation, trouvées via [à compléter : la source].',
    'Conservation : [à compléter : la durée].',
    'Vos droits : accès, rectification, effacement, limitation et opposition auprès de [à compléter : l’adresse de contact]. Vous pouvez vous opposer à tout moment par le lien de désinscription ci-dessous, et saisir la CNIL.',
  ].join('\n');
}
