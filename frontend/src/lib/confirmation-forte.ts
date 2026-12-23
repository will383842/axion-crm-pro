/**
 * ENV-L4B — confirmation forte. Le serveur répond 403 `confirmation_requise` (ou `confirmation_refusee`) à un geste sensible d'envoi :
 * l'intercepteur de `api.ts` demande un code à la personne, puis rejoue LA MÊME requête avec ce code en en-tête.
 */
export const ENTETE_CONFIRMATION = 'X-Code-Confirmation';

export interface DemandeConfirmation {
  message: string;
  methode: 'totp' | 'email';
}

/** Rend le code saisi, ou `null` si la personne renonce. */
type Demandeur = (demande: DemandeConfirmation) => Promise<string | null>;

let demandeur: Demandeur | null = null;

/** Branche la fenêtre de saisie (montée une fois à la racine) ; rend de quoi la débrancher. */
export function brancherConfirmation(d: Demandeur): () => void {
  demandeur = d;
  return () => {
    if (demandeur === d) demandeur = null;
  };
}

/** `null` : rien à demander, fenêtre absente, ou geste abandonné. */
export async function demanderConfirmation(corps: { error?: string; message?: string; methode?: string } | undefined): Promise<string | null> {
  if (demandeur === null || (corps?.error !== 'confirmation_requise' && corps?.error !== 'confirmation_refusee')) return null;
  return demandeur({
    message: corps.message ?? 'Confirmez ce geste avec un code de double authentification.',
    methode: corps.methode === 'email' ? 'email' : 'totp',
  });
}
