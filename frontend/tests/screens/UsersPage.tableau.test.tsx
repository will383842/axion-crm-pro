/** Le tableau des utilisateurs s'expose comme un tableau : lignes, en-têtes et cellules, pour les lecteurs d'écran. */
import { describe, it, expect } from 'vitest';
import { screen, within } from '@testing-library/react';
import { http, HttpResponse } from 'msw';

import { UsersPage } from '@/features/users/UsersPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl } from '../msw/handlers';

const MOI = { id: 'u-moi', name: 'Moi Fictif', email: 'moi@exemple.test', roles: ['owner'] };
const AUTRE = { id: 'u-autre', name: 'Autre Fictif', email: 'autre@exemple.test', roles: ['viewer'] };

describe('écran Utilisateurs — tableau accessible', () => {
  it('expose une ligne d’en-têtes et une ligne par personne, cellule par cellule', async () => {
    await renderScreen(<UsersPage />, {
      path: '/users',
      handlers: [
        http.get(apiUrl('/auth/me'), () => HttpResponse.json({ user: MOI })),
        http.get(apiUrl('/users'), () => HttpResponse.json({ data: [MOI, AUTRE] })),
      ],
    });
    await screen.findByText(AUTRE.name);

    const tableau = within(screen.getByRole('group', { name: 'Utilisateurs' })).getByRole('table');
    const [entetes, ...lignes] = within(tableau).getAllByRole('row');
    const colonnes = within(entetes!).getAllByRole('columnheader');
    expect(colonnes.map((c) => c.textContent)).toEqual(expect.arrayContaining(['Utilisateur', 'Adresse e-mail', 'Actions']));
    expect(lignes).toHaveLength(2);
    for (const ligne of lignes) expect(within(ligne).getAllByRole('cell')).toHaveLength(colonnes.length);
    expect(within(lignes[1]!).getAllByRole('cell')[1]).toHaveTextContent(AUTRE.email);
  });
});
