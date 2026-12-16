/**
 * V1-29 — « Traiter » et « Nouvelle requête » (droit rgpd.handle, propriétaire seul) restent VISIBLES
 * pour les autres comptes, mais grisés, avec la raison « Réservé au propriétaire ». Fixtures fictives.
 */
import { describe, it, expect } from 'vitest';
import { screen, waitFor } from '@testing-library/react';

import { RgpdRequestsPage } from '@/features/rgpd/RgpdRequestsPage';
import { renderScreen } from '../helpers/renderScreen';
import { getJson, ME_FIXTURE } from '../msw/handlers';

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
