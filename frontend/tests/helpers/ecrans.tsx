/**
 * Ouvrir n'importe quel écran du VRAI arbre de routes, le serveur étant dans un état choisi (muet, en panne, dégradé).
 * Sert aux gardes qui balaient tous les écrans : une route neuve y entre toute seule.
 */
import { QueryClientProvider } from '@tanstack/react-query';
import { RouterProvider, createMemoryHistory, createRouter } from '@tanstack/react-router';
import { act, render, waitFor } from '@testing-library/react';
import { delay, http, HttpResponse, type HttpHandler } from 'msw';
import { expect } from 'vitest';

import { routeTree } from '@/app/routeTree';
import { createTestQueryClient } from './renderScreen';
import { API_BASE, CONSOLE_FEATURES_OPEN, ME_FIXTURE, PRODUITS_LES_DEUX, getJson } from '../msw/handlers';
import { server } from '../msw/server';

export const FICHE = '00000000-0000-4000-8000-000000000001';

/** Les adresses du routeur, paramètres remplis. Les pages sans lecture (connexion, redirections) n'ont rien à prouver. */
const HORS_SUJET = /^\/(login|2fa|magic-link|password-reset|pas-encore-livre|cold-email|linkedin|international|crm$|analytics|campaigns|scraper-runs|reseau)/;
export function adressesDesEcrans(): string[] {
  const vues = new Set<string>();
  const visiter = (route: { fullPath?: string; options?: { path?: string }; children?: unknown }): void => {
    const chemin = route.options?.path;
    if (typeof chemin === 'string') vues.add(chemin.startsWith('/') ? chemin : `/${chemin}`);
    const enfants = route.children;
    if (Array.isArray(enfants)) enfants.forEach((e) => { visiter(e as never); });
    else if (enfants !== null && typeof enfants === 'object') Object.values(enfants).forEach((e) => { visiter(e as never); });
  };
  visiter(routeTree as never);
  return [...vues]
    .filter((c) => !HORS_SUJET.test(c))
    .map((c) => c.replace('$cle', 'federations').replace(/\$(companyId|eventId|mediaId|journalistId|listeId|audienceId|collecteId)/, '1').replace(/\$[A-Za-z]+/, FICHE))
    .sort();
}

export async function ouvrirEcran(adresse: string, reste: HttpHandler): Promise<{ adresse: () => string }> {
  server.use(
    getJson('/auth/me', ME_FIXTURE),
    getJson('/config/features', { ...CONSOLE_FEATURES_OPEN, universes: { business: true, vivier: true }, produits: PRODUITS_LES_DEUX }),
    reste,
  );
  const queryClient = createTestQueryClient();
  const router = createRouter({ routeTree, context: { queryClient }, history: createMemoryHistory({ initialEntries: [adresse] }) });
  render(<QueryClientProvider client={queryClient}><RouterProvider router={router as never} /></QueryClientProvider>);
  await waitFor(() => { expect(document.querySelector('#main')?.childElementCount ?? 0).toBeGreaterThan(0); }, { timeout: 5000 });
  // Laisse les réponses de la coquille (et les pannes) atteindre l'écran.
  await act(async () => { await new Promise((r) => { setTimeout(r, 60); }); });
  // L'adresse finale : une ancienne adresse redirige.
  return { adresse: () => router.state.location.pathname };
}

const horsCoquille = (url: string): boolean => /\/(auth\/me|config\/features)$/.test(new URL(url).pathname);
export const EN_ATTENTE = http.all(`${API_BASE}/*`, async ({ request }) => {
  if (horsCoquille(request.url)) return undefined;
  await delay('infinite');
  return undefined;
});
export const EN_PANNE = http.all(`${API_BASE}/*`, ({ request }) => (horsCoquille(request.url) ? undefined : HttpResponse.json({ message: 'Server Error' }, { status: 500 })));

/** 200 avec une liste vide et `degraded: true` : le serveur dit qu'il n'a PAS pu lire. */
export const DEGRADE = http.all(`${API_BASE}/*`, ({ request }) =>
  (horsCoquille(request.url) ? undefined : HttpResponse.json({ data: [], cells: [], meta: { total: 0, last_page: 1 }, degraded: true })));
