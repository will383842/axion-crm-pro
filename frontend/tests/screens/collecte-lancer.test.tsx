/**
 * V3-12 — lancer une collecte depuis la page d'un système : confirmation, états, refus, clavier. Données inventées.
 */
import { describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import type { ReactNode } from 'react';
import { server } from '../msw/server';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';

vi.mock('@tanstack/react-router', () => ({
  Link: ({ children, to }: { children?: ReactNode; to: string }) => <a href={to}>{children}</a>,
  useParams: () => ({ cle: 'presse' }),
}));

const { CollecteSystemePage } = await import('@/features/collecte/CollecteSystemePage');

const API = 'https://api.localhost/api/v1/collecte/systemes';

function passage(issue: string, motif: string | null = null) {
  return { id: 'p1', mode: 'reel', moteur: null, declencheur: 'ecran', debut_le: '2026-12-23T10:00:00+00:00', fin_le: null, issue, compteurs: { duree_max_s: 540 }, motif_arret: motif };
}

function servir({ refus = null as string | null, enCours = false, passages = [] as unknown[] } = {}) {
  server.use(
    http.get(API, () => HttpResponse.json({ data: [], menu: { systemes: 0, en_marche: 0, anomalies: 0, fermes: 0 } })),
    http.get(`${API}/presse/passages`, () =>
      HttpResponse.json({ data: passages, en_cours: enCours, lancements: [{ id: 'arcom', libelle: 'Radios de test', duree_max_s: 540, refus }] }),
    ),
  );
}

function afficher() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  render(<QueryClientProvider client={client}><CollecteSystemePage /></QueryClientProvider>);
}

describe('Collecte — lancer depuis l’écran', () => {
  it('au clavier : confirme, puis envoie UNE demande avec le seul identifiant', async () => {
    const corps: unknown[] = [];
    servir();
    server.use(http.post(`${API}/presse/lancer`, async ({ request }) => {
      corps.push(await request.json());
      return HttpResponse.json({ data: { id: 'p1', duree_max_s: 540 } }, { status: 202 });
    }));
    const user = userEvent.setup();
    afficher();

    const bouton = await screen.findByRole('button', { name: 'Lancer : Radios de test' });
    expect(screen.getByText(/Durée maximale : 9 minutes/)).toBeInTheDocument();
    bouton.focus();
    await user.keyboard('{Enter}');
    expect(screen.getByRole('dialog')).toHaveTextContent('Radios de test');
    expect(corps).toHaveLength(0);
    await user.click(screen.getByRole('button', { name: 'Confirmer le lancement' }));

    await vi.waitFor(() => expect(corps).toEqual([{ collecte: 'arcom' }]));
    expect(screen.queryByRole('dialog')).toBeNull();
  });

  it('en cours : le bouton est inactif et l’état est dit', async () => {
    servir({ enCours: true, passages: [passage('en_cours')] });
    afficher();
    expect(await screen.findByRole('button', { name: 'Lancer : Radios de test' })).toBeDisabled();
    expect(screen.getByRole('status')).toHaveTextContent('Passage en cours');
  });

  it.each([
    ['reussi', null, 'Dernier lancement terminé'],
    ['echec', 'duree_max_depassee', 'Échec du dernier lancement : durée maximale dépassée'],
  ])('dit le résultat %s', async (issue, motif, texte) => {
    servir({ passages: [passage(issue, motif)] });
    afficher();
    expect(await screen.findByRole('status')).toHaveTextContent(texte);
  });

  it('interrupteur coupé : bouton inactif avec son motif', async () => {
    servir({ refus: 'interrupteur_ferme' });
    afficher();
    expect(await screen.findByRole('button', { name: 'Lancer : Radios de test' })).toBeDisabled();
    expect(screen.getByText(/Éteinte par son interrupteur/)).toBeInTheDocument();
  });

  it('refus du serveur : le message est affiché', async () => {
    servir();
    server.use(http.post(`${API}/presse/lancer`, () => HttpResponse.json({ message: 'Un passage est déjà en cours pour ce système.' }, { status: 409 })));
    const user = userEvent.setup();
    afficher();
    await user.click(await screen.findByRole('button', { name: 'Lancer : Radios de test' }));
    await user.click(screen.getByRole('button', { name: 'Confirmer le lancement' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('déjà en cours');
  });
});
