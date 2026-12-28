/**
 * V1-29 — « Traiter » et « Nouvelle requête » (droit rgpd.handle, propriétaire seul) restent VISIBLES
 * pour les autres comptes, mais grisés, avec la raison « Réservé au propriétaire ». Fixtures fictives.
 */
import { describe, it, expect } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { Toaster } from 'sonner';
import { RgpdRequestsPage } from '@/features/rgpd/RgpdRequestsPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse, ME_FIXTURE } from '../msw/handlers';

const EN_ATTENTE = {
  data: [{ id: 5, type: 'erasure', status: 'pending', subject_email: 'zz.attente@zz-rgpd.example.invalid', requested_at: '2026-09-29T08:00:00+02:00', processed_at: null, metadata: {} }],
};

async function monter(permissions: string[]) {
  await renderScreen(<RgpdRequestsPage />, {
    path: '/rgpd/requests',
    handlers: [getJson('/auth/me', { ...ME_FIXTURE, roles: [], permissions }), getJson('/rgpd/requests', EN_ATTENTE)],
  });
  await screen.findByText('zz.attente@zz-rgpd.example.invalid');
}

describe('Demandes RGPD — gestes réservés au propriétaire', () => {
  it('sans rgpd.handle : boutons grisés, visibles, avec « Réservé au propriétaire »', async () => {
    await monter(['rgpd.view', 'contacts.view_pii']);
    const traiter = screen.getByRole('button', { name: 'Traiter' });
    expect(traiter).toBeDisabled();
    expect(screen.getByRole('button', { name: 'Nouvelle requête' })).toBeDisabled();
    expect(screen.getAllByText('Réservé au propriétaire').length).toBeGreaterThanOrEqual(2);
  });

  it('avec rgpd.handle : boutons actifs, aucune mention', async () => {
    await monter(['rgpd.view', 'rgpd.handle']);
    await waitFor(() => expect(screen.getByRole('button', { name: 'Traiter' })).toBeEnabled());
    expect(screen.getByRole('button', { name: 'Nouvelle requête' })).toBeEnabled();
    expect(screen.queryByText('Réservé au propriétaire')).toBeNull();
  });
});

describe('Demandes RGPD — apporteurs qui partagent une adresse', () => {
  it('la demande reste ouverte et dit quoi faire', async () => {
    await renderScreen(<RgpdRequestsPage />, {
      path: '/rgpd/requests',
      handlers: [
        getJson('/auth/me', { ...ME_FIXTURE, roles: [], permissions: ['rgpd.view', 'rgpd.handle'] }),
        getJson('/rgpd/requests', { data: [{ ...EN_ATTENTE.data[0], metadata: { apporteurs_a_verifier_le: '2026-12-28T10:00:00Z' } }] }),
      ],
    });
    expect(await screen.findByText('Prospection arrêtée. Apporteurs à vérifier, puis à traiter avec une note.')).toBeVisible();
    await waitFor(() => expect(screen.getByRole('button', { name: 'Traiter' })).toBeEnabled());
  });
});

describe('Demandes RGPD — effacement du dernier propriétaire', () => {
  it('dit que la prospection est arrêtée et que l’effacement attend un autre propriétaire ; la demande reste à traiter', async () => {
    let refuse = false;
    const message = 'La prospection est arrêtée pour cette personne. L’effacement, lui, reste à faire. Cet espace n’aurait plus aucun propriétaire.';
    await renderScreen(<><RgpdRequestsPage /><Toaster /></>, {
      path: '/rgpd/requests',
      handlers: [
        getJson('/auth/me', { ...ME_FIXTURE, roles: [], permissions: ['rgpd.view', 'rgpd.handle'] }),
        http.get(apiUrl('/rgpd/requests'), () => HttpResponse.json({ data: [{ ...EN_ATTENTE.data[0], metadata: refuse ? { prospection_arretee_le: '2026-12-25T01:00:00Z' } : {} }] })),
        http.post(apiUrl('/rgpd/requests/5/process'), () => { refuse = true; return HttpResponse.json({ message, prospection_arretee: true }, { status: 422 }); }),
      ],
    });
    const traiter = await screen.findByRole('button', { name: 'Traiter' });
    await waitFor(() => expect(traiter).toBeEnabled());
    expect(screen.queryByText(/Prospection arrêtée/)).toBeNull();
    await userEvent.click(traiter);
    await userEvent.click(screen.getByRole('button', { name: 'Marquer comme traitée' }));

    expect(await screen.findByText(message)).toBeInTheDocument();
    expect(await screen.findByText('Prospection arrêtée. L’effacement attend un autre propriétaire.')).toBeVisible();
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    expect(screen.getByText('En attente')).toBeVisible();
    expect(screen.getByRole('button', { name: 'Traiter' })).toBeEnabled();
  });
});
