/** Au téléphone (moins de 640 px), Contacts et Médias s'affichent en cartes et non en tableau. Données fictives. */
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { screen, within } from '@testing-library/react';

import { ContactsListPage } from '@/features/contacts/ContactsListPage';
import { MediaListPage } from '@/features/media/MediaListPage';
import { TableContacts } from '@/features/contacts/TableContacts';
import type { HubCompany } from '@/features/crm-console/types';
import { renderScreen } from '../helpers/renderScreen';
import { getJson } from '../msw/handlers';

const reel = window.matchMedia;
function fenetre(telephone: boolean) {
  window.matchMedia = ((requete: string) => ({
    matches: telephone && requete === '(max-width: 639px)',
    media: requete,
    addEventListener: () => {},
    removeEventListener: () => {},
  })) as unknown as typeof window.matchMedia;
}
beforeEach(() => fenetre(true));
afterEach(() => { window.matchMedia = reel; });

const contacts = getJson('/contacts', {
  data: [{ id: 1, first_name: 'Zoé', last_name: 'Fictive', email: 'zz.1@example.invalid', phone: '01 99 00 00 71', etat_telephone: 'oppose', opposition: { opposee: false, motifs: [] } }],
  meta: { total: 1 },
});
const medias = [
  getJson('/media', { data: [{ id: 7, name: 'La Gazette Exemple', media_type: 'blog', city: 'Ville-Test', email: 'redac@example.invalid', email_confidence: 'B', phone: '01 99 00 00 72' }], meta: { total: 1, last_page: 1 } }),
  getJson('/media/stats', { total: 1, avec_site_fiable: 0, avec_email: 1, top_type: null }),
];

describe('Cartes au téléphone', () => {
  it('Contacts : une carte par personne, avec ses coordonnées, sa case et le refus d’appel', async () => {
    await renderScreen(<ContactsListPage />, { path: '/contacts', handlers: [contacts] });
    const carte = within(await screen.findByRole('list', { name: 'Contacts' })).getByRole('listitem');
    expect(within(carte).getByRole('checkbox', { name: 'Cocher Zoé Fictive' })).toBeVisible();
    expect(within(carte).getByRole('link', { name: 'zz.1@example.invalid' })).toBeVisible();
    expect(within(carte).getByText('Ne pas appeler : refus enregistré')).toBeVisible();
    expect(screen.queryByRole('row')).toBeNull();
  });

  it('Contacts : au-dessus de 640 px, le tableau reste', async () => {
    fenetre(false);
    await renderScreen(<ContactsListPage />, { path: '/contacts', handlers: [contacts] });
    expect((await screen.findAllByRole('row')).length).toBe(2);
    expect(screen.queryByRole('list', { name: 'Contacts' })).toBeNull();
  });

  it('Contacts de la console : une carte par organisation', async () => {
    const org: HubCompany = {
      id: 1, siren: null, denomination: 'Menuiserie Exemple', relation_type: 'prospect', lifecycle_stage: 'qualifie', legal_basis: null,
      city_name: 'Ville-Test', department_code: null, size_category: null, email_generic: null, updated_at: '2026-12-11T10:00:00Z', tags: [],
      contacts: [{ id: 2, first_name: 'Zoé', last_name: 'Fictive', email: null, phone: null, person_key: null }],
    };
    const rien = () => {};
    await renderScreen(
      <TableContacts lignes={[org]} orgsCochees={new Set()} personnesCochees={new Set()} onBasculerOrg={rien} onBasculerPersonne={rien} />,
      { path: '/contacts', handlers: [] },
    );
    const carte = within(screen.getByRole('list', { name: 'Contacts' })).getAllByRole('listitem')[0]!;
    expect(within(carte).getByRole('checkbox', { name: 'Cocher l’organisation Menuiserie Exemple' })).toBeVisible();
    expect(within(carte).getByRole('checkbox', { name: 'Cocher Zoé Fictive' })).toBeVisible();
    expect(screen.queryByRole('table')).toBeNull();
  });

  it('Médias : une carte par média', async () => {
    await renderScreen(<MediaListPage />, { path: '/medias', handlers: medias });
    const carte = within(await screen.findByRole('list', { name: 'Médias' })).getByRole('listitem');
    expect(within(carte).getByRole('link', { name: 'La Gazette Exemple' })).toBeVisible();
    expect(within(carte).getByText('redac@example.invalid')).toBeVisible();
    expect(within(carte).getByText(/^Fiabilité de l’e-mail/)).toHaveTextContent('Fiabilité de l’e-mail : B');
    expect(within(carte).getByText(/01 99 00 00 72/)).toBeVisible();
    expect(screen.queryByRole('table')).toBeNull();
  });
});
