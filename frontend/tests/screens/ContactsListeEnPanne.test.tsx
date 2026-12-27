/** Une liste de contacts que le serveur n'a pas pu lire (`degraded`) est une panne, jamais « Aucun contact ». */
import { describe, expect, it } from 'vitest';
import { screen } from '@testing-library/react';

import { ContactsListPage } from '@/features/contacts/ContactsListPage';
import { renderScreen } from '../helpers/renderScreen';
import { getJson } from '../msw/handlers';

describe('Liste des contacts : réponse dégradée', () => {
  it('dit que la liste n’a pas pu être chargée et propose de réessayer', async () => {
    await renderScreen(<ContactsListPage />, {
      path: '/contacts',
      handlers: [getJson('/contacts', { data: [], meta: { total: 0, per_page: 50, current_page: 1, last_page: 1, degraded: true } })],
    });

    expect(await screen.findByRole('button', { name: /réessayer/i })).toBeVisible();
    expect(screen.queryByText('Aucun contact')).toBeNull();
    expect(screen.queryByText('0')).toBeNull();
  });
});
