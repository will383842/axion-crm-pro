/**
 * V2-36f — arrivée depuis le bouton « Préparer une campagne dans le CRM Pro » de la console du site.
 *
 * Deux règles vivent ici, une seule fois :
 *  - l'adresse ne garde que des mots connus (liste FERMÉE) : un nom, un identifiant d'apporteur ou un montant n'y reste jamais ;
 *  - le retour après connexion est retenu dans l'onglet, jamais lu dans l'adresse, et ne peut mener qu'à une page de cette console.
 */
export const PAGE_ARRIVEE = '/envoi/campagnes/nouvelle';
const CLE = 'axion-crm:arrivee-console';
/** Toute autre page demandée quand la session s'est perdue. */
const CLE_PAGE = 'axion-crm:page-demandee';

/** Le chemin s'il est bien interne à la console (et n'est pas un écran de connexion), sinon `null`. Jamais une adresse extérieure. */
export function cheminInterne(brut: string | null): string | null {
  if (brut === null || !brut.startsWith('/')) return null;
  try {
    const u = new URL(brut, window.location.origin);
    // Relu APRÈS normalisation : « /.//exemple.test » devient « //exemple.test ».
    if (u.origin !== window.location.origin || u.pathname.startsWith('//') || brut.includes('\\')) return null;
    return /^\/(login|2fa|magic-link|password-reset)(\/|$)/.test(u.pathname) ? null : u.pathname + u.search;
  } catch {
    return null;
  }
}

/** Un brouillon créé depuis cette page : identifiant du serveur (UUID) ou de la démo. */
const BROUILLON = /^(?:[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}|bro-\d{1,6})$/i;

export interface RechercheArrivee {
  public?: 'apporteurs';
  origine?: 'console';
  brouillon?: string;
}

/** Vrai si l'adresse porte `public` ou `origine` : les autres liens du CRM vers cette page ne sont pas concernés. */
export function estArrivee(recherche: Record<string, unknown>): boolean {
  return 'public' in recherche || 'origine' in recherche;
}

export function rechercheNettoyee(recherche: Record<string, unknown>): RechercheArrivee {
  const { public: vise, origine, brouillon } = recherche;
  return {
    ...(vise === 'apporteurs' ? { public: vise } : {}),
    ...(origine === 'console' ? { origine } : {}),
    ...(typeof brouillon === 'string' && BROUILLON.test(brouillon) ? { brouillon } : {}),
  };
}

/** La recherche à mettre à la place, ou `null` s'il n'y a rien à retirer. */
export function adresseANettoyer(recherche: Record<string, unknown>): RechercheArrivee | null {
  if (!estArrivee(recherche)) return null;
  const propre = rechercheNettoyee(recherche);
  return Object.keys(propre).length === Object.keys(recherche).length ? null : propre;
}

function lireRecherche(texte: string): Record<string, unknown> {
  const p = new URLSearchParams(texte);
  // Un paramètre répété est ambigu : il reste une liste, donc refusé.
  return Object.fromEntries([...new Set(p.keys())].map((k) => [k, p.getAll(k).length === 1 ? p.get(k) : p.getAll(k)]));
}

/** Avant un renvoi vers la connexion : retient la page demandée ; sur la page d'arrivée, l'adresse nettoyée seulement. */
export function memoriserArrivee(): void {
  const recherche = lireRecherche(window.location.search);
  try {
    if (window.location.pathname !== PAGE_ARRIVEE || !estArrivee(recherche)) {
      const page = cheminInterne(window.location.pathname + window.location.search);
      if (page !== null) window.sessionStorage.setItem(CLE_PAGE, page);
      return;
    }
    window.sessionStorage.setItem(CLE, `${PAGE_ARRIVEE}?${new URLSearchParams({ ...rechercheNettoyee(recherche) }).toString()}`);
  } catch {
    /* stockage refusé : après connexion, on arrive à l'accueil */
  }
}

/** Un autre compte se connecte : il garde la page demandée, pas les filtres de la personne précédente. */
export function oublierFiltresPageDemandee(): void {
  try {
    const page = window.sessionStorage.getItem(CLE_PAGE);
    if (page !== null) window.sessionStorage.setItem(CLE_PAGE, page.replace(/[?#].*$/, ''));
  } catch {
    /* stockage refusé : rien n'a été retenu */
  }
}

/** Où aller une fois connecté : la page retenue (une seule fois), sinon l'accueil. */
export function prendreRetour(): { to: string; search?: never } | { href: string } {
  let retenu: string | null = null;
  let page: string | null = null;
  try {
    retenu = window.sessionStorage.getItem(CLE);
    window.sessionStorage.removeItem(CLE);
    page = cheminInterne(window.sessionStorage.getItem(CLE_PAGE));
    window.sessionStorage.removeItem(CLE_PAGE);
  } catch {
    /* stockage refusé */
  }
  // La valeur stockée n'est pas sûre : l'adresse est RECONSTRUITE, jamais suivie telle quelle.
  if (retenu === null || !retenu.startsWith(`${PAGE_ARRIVEE}?`)) return page === null || page === '/' ? { to: '/' } : { href: page };
  return { to: PAGE_ARRIVEE, search: rechercheNettoyee(lireRecherche(retenu.slice(PAGE_ARRIVEE.length + 1))) as never };
}
