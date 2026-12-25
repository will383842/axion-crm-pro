/** Événements, onglet « Organisateurs » : le lien « Voir » vers le site. Données fictives. */
import { expect, it } from 'vitest';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { EvenementsPage } from '@/features/evenements/EvenementsPage';
import { renderScreen } from '../helpers/renderScreen';
import { getJson } from '../msw/handlers';

const orga = (id: number, website: string | null) => ({ id, denomination: `ZZ Organisateur ${id}`, city: null, entity_nature: null, email_generic: null, website });

it('« Voir » ouvre le site dans un nouvel onglet, même écrit sans « https:// » ; sans site sûr, pas de lien', async () => {
  const sites = ['zz-orga.example.test', 'http://zz-ancien.example.test/salon', 'javascript:alert(1)', null];
  await renderScreen(<EvenementsPage />, {
    path: '/evenements',
    handlers: [getJson('/evenements', { data: [], meta: { total: 0, page: 1, per_page: 50 } }), getJson('/companies', { data: sites.map((s, i) => orga(i + 1, s)) })],
  });
  await userEvent.click(await screen.findByRole('tab', { name: 'Organisateurs' }));

  const ligne = async (id: number) => within((await screen.findByText(`ZZ Organisateur ${id}`)).closest('tr') as HTMLElement);
  for (const [id, adresse] of [[1, 'https://zz-orga.example.test'], [2, 'http://zz-ancien.example.test/salon']] as const) {
    const lien = (await ligne(id)).getByRole('link', { name: 'Voir' });
    expect(lien).toHaveAttribute('href', adresse);
    expect(lien).toHaveAttribute('target', '_blank');
    expect(lien.getAttribute('rel')).toContain('noopener');
  }
  expect((await ligne(3)).queryByText('Voir')).not.toBeInTheDocument();
  expect((await ligne(4)).queryByText('Voir')).not.toBeInTheDocument();
});
