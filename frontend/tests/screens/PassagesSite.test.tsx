/** V2-15b — pilotage des passages d'un site. Fixtures FICTIVES (dépôt public). */
import { describe, it, expect } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { PassagesPage, gestesPermis } from '@/features/collecte/PassagesPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse } from '../msw/handlers';

const SITE = '11111111-1111-4111-8111-111111111111';
const PASSAGE = '22222222-2222-4222-8222-222222222222';
const LISTE = { data: [{ id: PASSAGE, mode: 'reel', declencheur: 'ecran', debut_le: '2026-12-16 10:00', fin_le: null, issue: 'en_cours', motif_arret: null }] };
const moi = (roles: string[]) => getJson('/auth/me', { roles, permissions: ['scraping.run', 'companies.view'] });

describe('passages d’un site', () => {
  it('les gestes permis suivent l’état du passage', () => {
    expect(gestesPermis({ mode: 'reel', issue: 'en_cours' })).toEqual(['pause', 'arret']);
    expect(gestesPermis({ mode: 'reel', issue: 'pause' })).toEqual(['reprise', 'arret']);
    expect(gestesPermis({ mode: 'reel', issue: 'reussi' })).toEqual([]);
    expect(gestesPermis({ mode: 'essai', issue: 'en_cours' })).toEqual([]);
  });

  it('un opérateur voit « Lancer maintenant » grisé avec sa raison', async () => {
    await renderScreen(<PassagesPage siteId={SITE} reelOuvert />, { path: '/collecte/sites/x', handlers: [moi(['operator']), getJson(`/collecte/sites/${SITE}/passages`, LISTE)] });
    expect(await screen.findByTestId(`passage-${PASSAGE}`)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /Lancer maintenant/ })).toBeDisabled();
    expect(screen.getAllByText('Réservé au propriétaire').length).toBeGreaterThan(0);
  });

  it('le propriétaire lance ; un refus 409 affiche son motif', async () => {
    await renderScreen(<PassagesPage siteId={SITE} reelOuvert />, {
      path: '/collecte/sites/x',
      handlers: [
        moi(['owner']),
        getJson(`/collecte/sites/${SITE}/passages`, { data: [] }),
        http.post(apiUrl(`/collecte/sites/${SITE}/passages`), () => HttpResponse.json({ message: 'Passage refusé.', motif: 'l’essai de la recette (version 1) n’est pas validé' }, { status: 409 })),
      ],
    });
    const bouton = await screen.findByRole('button', { name: /Lancer maintenant/ });
    await waitFor(() => expect(bouton).toBeEnabled());
    await userEvent.click(bouton);
    await userEvent.click(await screen.findByRole('button', { name: 'Lancer le passage réel' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Passage refusé : l’essai de la recette (version 1) n’est pas validé.');
  });

  it('une panne n’est pas présentée comme une liste vide', async () => {
    await renderScreen(<PassagesPage siteId={SITE} reelOuvert />, {
      path: '/collecte/sites/x',
      handlers: [moi(['owner']), http.get(apiUrl(`/collecte/sites/${SITE}/passages`), () => HttpResponse.json({ message: 'panne' }, { status: 500 }))],
    });
    expect(await screen.findByText(/les passages de ce site/)).toBeInTheDocument();
    expect(screen.queryByText('Aucun passage')).not.toBeInTheDocument();
  });
});
