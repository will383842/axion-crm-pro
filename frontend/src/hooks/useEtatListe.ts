/**
 * La page et les filtres d'une liste, gardés dans l'adresse : recharger, ou revenir d'une fiche, ramène à la même page.
 *
 * - L'adresse n'est jamais crue : une valeur inconnue est ignorée.
 * - `prives` : texte libre où l'on tape un nom. Il est gardé dans l'historique de l'onglet, JAMAIS dans l'adresse (journaux, liens partagés).
 * - Changer un filtre ramène à la page 1. L'adresse est remplacée : « Précédent » quitte la liste, il ne remonte pas page par page.
 * - `depart` : filtres posés seulement sur une adresse nue. La liste sans aucun filtre s'écrit alors `?tout=1`.
 */
import { useEffect, useRef, useState } from 'react';
import { useMatch, useNavigate, useRouterState } from '@tanstack/react-router';
import { oublierFiltresPageDemandee } from '@/lib/arrivee-console';

type Etat = Record<string, string>;

interface Options<T> {
  /** Valeurs acceptées ; un filtre absent d'ici est un texte libre et court. */
  permis?: Partial<Record<keyof T, readonly string[]>>;
  prives?: ReadonlyArray<keyof T & string>;
  /** Nom sous lequel retenir la liste pour les liens « retour » ; par défaut son adresse. Utile à une liste montée sous deux adresses. */
  sous?: string;
  /** Ce que l'adresse porte et que la liste ne gère pas (l'onglet) : retenu avec elle pour les liens « retour ». */
  avec?: object;
  /** La case ouverte d'office : appliquée si l'adresse ne porte aucun filtre ni `tout`, et qu'aucun texte privé n'est gardé. */
  depart?: Partial<T>;
}

/**
 * Dernière adresse de chaque liste, pour les liens « retour » des fiches. L'onglet la garde aussi : une fiche rechargée revient à la même
 * page. Seul ce que l'adresse porte déjà est gardé (jamais `prives`), et la liste revérifie chaque valeur.
 */
const dernieres = new Map<string, object>();
const CLE = 'axion-crm:liste:';
export const retenirListe = (chemin: string, recherche: object): void => {
  dernieres.set(chemin, recherche);
  try { window.sessionStorage.setItem(CLE + chemin, JSON.stringify(recherche)); } catch { /* stockage refusé : la mémoire suffit jusqu'au rechargement */ }
};
export function rechercheDeLaListe(chemin: string): never {
  let lue: unknown = dernieres.get(chemin);
  try { lue ??= JSON.parse(window.sessionStorage.getItem(CLE + chemin) ?? 'null'); } catch { /* illisible : première page */ }
  return (typeof lue === 'object' && lue !== null && !Array.isArray(lue) ? lue : {}) as never;
}

/**
 * À qui est l'état gardé dans l'onglet : l'identifiant du compte, jamais un nom ni une adresse. Poste partagé : la déconnexion vide tout ;
 * session expirée, tout est vidé si un AUTRE compte se connecte. Les noms cherchés restent dans l'historique du navigateur, qu'on ne
 * peut pas vider : ils portent le compte, et un autre compte ne les relit pas.
 */
const CLE_COMPTE = 'axion-crm:compte';
let compteEnMemoire: string | null = null;
const compteCourant = (): string | null => {
  try { return window.sessionStorage.getItem(CLE_COMPTE) ?? compteEnMemoire; } catch { return compteEnMemoire; }
};
export function oublierListes(): void {
  dernieres.clear();
  compteEnMemoire = null;
  oublierFiltresPageDemandee();
  try {
    for (const cle of Object.keys(window.sessionStorage)) if (cle === CLE_COMPTE || cle.startsWith(CLE) || cle.startsWith('axion-crm:derniere-page:')) window.sessionStorage.removeItem(cle);
  } catch { /* stockage refusé : rien n'y est gardé */ }
}
/** À chaque connexion et à chaque lecture de `/auth/me`. */
export function noterCompte(id: string | undefined): void {
  const avant = compteCourant();
  if (avant !== null && avant !== id) oublierListes();
  if (id === undefined) return;
  compteEnMemoire = id;
  try { window.sessionStorage.setItem(CLE_COMPTE, id); } catch { /* stockage refusé : la mémoire suffit */ }
}

export const pageLue = (brut: unknown): number => (/^[1-9]\d{0,5}$/.test(String(brut)) ? Number(brut) : 1);

export function useEtatListe<T extends Etat>(defauts: T, { permis = {}, prives = [], sous, avec, depart }: Options<T> = {}) {
  const navigate = useNavigate();
  const { pathname, search } = useMatch({ strict: false });
  const garde = useRouterState({ select: (s) => (s.location.state as { liste?: { id: number; prives: Etat; compte?: string | null } }).liste });

  const lire = (): { lu: T & { page: string }; aEcrire: boolean } => {
    const gardes: Etat = (garde?.compte ?? null) === compteCourant() ? (garde?.prives ?? {}) : {};
    const brut: Record<string, unknown> = { ...search, ...gardes };
    const nue = depart !== undefined && !['tout', ...Object.keys(defauts)].some((cle) => cle in search)
      && !prives.some((cle) => gardes[cle] !== undefined && gardes[cle] !== defauts[cle]);
    const lu: Etat = { ...defauts, ...(nue ? (depart as Etat) : {}), page: String(pageLue(brut['page'])) };
    for (const cle of Object.keys(defauts)) {
      const v = typeof brut[cle] === 'number' ? String(brut[cle]) : brut[cle];
      if (typeof v === 'string' && v.length <= 120 && (permis[cle]?.includes(v) ?? true)) lu[cle] = v;
    }
    return { lu: lu as T & { page: string }, aEcrire: nue };
  };
  const [initial] = useState(lire);
  const [etat, setEtat] = useState(initial.lu);
  // `null` : la case de départ vient d'être posée, l'adresse reste à écrire.
  const ecrit = useRef(initial.aEcrire ? null : etat);
  const enVol = useRef(new Set<number>());

  // Adresse changée d'ailleurs (lien du menu, « Précédent ») : elle fait foi. Nos propres écritures sont reconnues à leur numéro.
  const adresse = `${pathname} ${JSON.stringify(search)} ${garde?.id ?? ''}`;
  const lue = useRef(adresse);
  useEffect(() => {
    if (lue.current === adresse) return;
    lue.current = adresse;
    if (garde !== undefined && enVol.current.delete(garde.id)) return;
    const { lu, aEcrire } = lire();
    ecrit.current = aEcrire ? null : lu;
    setEtat(lu);
    // eslint-disable-next-line react-hooks/exhaustive-deps -- seulement quand l’adresse change
  }, [adresse]);

  useEffect(() => {
    const garder: Record<string, string | number> = Object.fromEntries(
      Object.entries(etat).filter(([cle, v]) => !prives.includes(cle) && v !== (cle === 'page' ? '1' : defauts[cle])).map(([cle, v]) => [cle, cle === 'page' ? Number(v) : v]),
    );
    // Aucun filtre dans l'adresse (la page n'en est pas un) : sans `tout`, le prochain chargement reposerait la case de départ.
    if (depart !== undefined && Object.keys(garder).every((cle) => cle === 'page')) garder['tout'] = 1;
    retenirListe(sous ?? pathname, { ...avec, ...garder });
    if (ecrit.current === etat) return undefined;
    const ecrire = () => {
      ecrit.current = etat;
      const id = Math.random();
      enVol.current.add(id);
      void navigate({
        to: '.',
        replace: true,
        search: ((avant: object) => ({ ...Object.fromEntries(Object.entries(avant).filter(([cle]) => !(cle in etat) && cle !== 'tout')), ...garder })) as never,
        state: ((avant: object) => ({ ...avant, liste: { id, compte: compteCourant(), prives: Object.fromEntries(prives.map((cle) => [cle, etat[cle]])) } })) as never,
      });
    };
    // Pendant la frappe, pas une écriture par lettre.
    const avantFrappe = ecrit.current;
    const frappe = avantFrappe !== null && Object.keys(defauts).some((cle) => permis[cle] === undefined && etat[cle] !== avantFrappe[cle]);
    if (!frappe) return ecrire();
    const minuterie = setTimeout(ecrire, 300);
    return () => { clearTimeout(minuterie); };
    // eslint-disable-next-line react-hooks/exhaustive-deps -- seulement quand l’état change ; le reste est fixe pour un écran
  }, [etat]);

  return {
    etat,
    page: Number(etat.page),
    /** Change un filtre (retour page 1). */
    filtrer: (plus: Partial<T>) => { setEtat((e) => ({ ...e, ...plus, page: '1' })); },
    allerPage: (cible: number) => { setEtat((e) => ({ ...e, page: String(Math.max(1, cible)) })); },
  };
}

/** Une page qui n'existe pas (ou plus) ramène à la dernière : jamais « aucune fiche » alors qu'il y en a. `undefined` : pas encore connu. */
export function usePageBornee(page: number, derniere: number | undefined, allerPage: (cible: number) => void): void {
  useEffect(() => {
    if (derniere !== undefined && page > Math.max(1, derniere)) allerPage(Math.max(1, derniere));
    // eslint-disable-next-line react-hooks/exhaustive-deps -- `allerPage` change à chaque rendu
  }, [page, derniere]);
}
