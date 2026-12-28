/**
 * V1-29 — LES PAGES DANS Ctrl+K, générées du registre du menu (`navigationRegistre.ts`).
 *
 * Aucune liste de pages n'est écrite ici : une page existe dans la recherche si et seulement si son entrée
 * existe dans le menu, avec les MÊMES drapeaux et les MÊMES permissions (`construireMenu`). Une page que le
 * menu cache (drapeau fermé, droit manquant) n'est donc jamais proposée : aucun résultat ne mène à un 403.
 */
import { construireMenu, type DrapeauxMenu } from './navigationRegistre';
import { rubriqueDeLaPage } from './navigationDeuxNiveaux';
import { sectionsEnvoi } from './navigationEnvoi';
import type { ConsoleFeatures } from '@/features/crm-console/useConsoleFeatures';

export interface PageRecherche {
  /** Identifiant stable pour la liste (l'adresse). */
  id: string;
  /** « Aller à Entreprises ». */
  libelle: string;
  to: string;
  section: string;
  /** Section + synonymes : les mots qui trouvent la page sans être dans son nom. */
  motsCles: string[];
  frequente: boolean;
}

export function pagesDeRecherche(drapeaux: DrapeauxMenu, permissions?: ReadonlySet<string>): PageRecherche[] {
  return construireMenu(drapeaux, undefined, undefined, permissions, true).flatMap((s) =>
    s.items.map((e) => ({
      id: e.to,
      libelle: `Aller à ${e.label}`,
      to: e.to,
      // La rubrique du menu affiché ; l'ancien nom de section reste un mot-clé.
      section: rubriqueDeLaPage(e.to) ?? s.title,
      motsCles: [s.title, rubriqueDeLaPage(e.to) ?? '', ...(e.synonymes ?? [])],
      frequente: e.frequente === true,
    })),
  );
}

/** Offre sans CRM : les pages de la barre d'Envoi (réglages communs compris), et elles seules. */
export function pagesEnvoi(features: ConsoleFeatures, permissions?: ReadonlySet<string>): PageRecherche[] {
  return sectionsEnvoi(features, permissions).flatMap((s) =>
    s.items.map((e) => ({
      id: e.to,
      libelle: `Aller à ${e.label}`,
      to: e.to,
      section: s.title,
      motsCles: [s.title],
      frequente: e.to === '/envoi/campagnes' || e.to === '/envoi/reponses',
    })),
  );
}

/** Minuscules, sans accents ni apostrophes typographiques : « Où », « d’où » et « d'ou » se valent. */
export function normaliser(texte: string): string {
  return texte
    .normalize('NFD')
    .replace(/\p{Diacritic}/gu, '')
    .replace(/[’']/g, ' ')
    .toLowerCase()
    .trim();
}

/** Chaque mot tapé doit se retrouver dans le libellé, la section ou un synonyme (début de mot ou milieu). */
export function filtrerPages(pages: PageRecherche[], saisie: string): PageRecherche[] {
  const mots = normaliser(saisie).split(/\s+/).filter(Boolean);
  if (mots.length === 0) return [];
  return pages.filter((p) => {
    const meule = normaliser([p.libelle, ...p.motsCles].join(' '));
    // « doublons » trouve aussi « doublon ».
    return mots.every((m) => meule.includes(m) || (m.length > 3 && m.endsWith('s') && meule.includes(m.slice(0, -1))));
  });
}

export function pagesFrequentes(pages: PageRecherche[]): PageRecherche[] {
  return pages.filter((p) => p.frequente);
}
