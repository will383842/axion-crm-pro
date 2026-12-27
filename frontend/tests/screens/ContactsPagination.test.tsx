/** Écran Contacts : on change de page sans perdre les filtres, même quand le total est inconnu. Données inventées. */
import { afterEach, describe, expect, it, vi } from 'vitest';
import { act, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { ContactsListPage } from '@/features/contacts/ContactsListPage';
import { DELAI_RELECTURE_MS } from '@/lib/lecture';
import { renderScreen } from '../helpers/renderScreen';
import { dynamicGet } from '../msw/handlers';

const PAGES = 120;
const param = (url: string | undefined, nom: string) => new URL(url ?? 'http://vide.test').searchParams.get(nom);

async function monter(url = '/contacts', compte = true) {
  const serveur = dynamicGet('/contacts', (_appel, adresse) => {
    const page = Number(adresse.searchParams.get('page'));
    return {
      data: [{ id: page, last_name: `ZZ PAGE ${page}` }],
      meta: { total: compte ? PAGES * 50 : null, per_page: 50, current_page: page, last_page: compte ? PAGES : null, suite: page < PAGES, a_relire: !compte },
    };
  });
  const vue = await renderScreen(<ContactsListPage />, { path: '/contacts', url, handlers: [serveur.handler] });
  return { ...vue, urls: serveur.urls };
}

afterEach(() => vi.useRealTimers());

describe('Contacts : pagination', () => {
  it('au clavier : page suivante, filtres gardés, numéro dans l’adresse', async () => {
    const { urls, router } = await monter('/contacts?statut_email=valid&page=2');
    await screen.findByText('ZZ PAGE 2');
    screen.getByRole('button', { name: 'Page suivante' }).focus();
    await userEvent.keyboard('{Enter}');

    expect(await screen.findByText('ZZ PAGE 3')).toBeVisible();
    expect(param(urls.at(-1), 'filter[email_status]')).toBe('valid');
    expect(router.state.location.search).toEqual({ statut_email: 'valid', page: 3 });
    expect(screen.getByRole('navigation', { name: 'Pagination' })).toHaveTextContent('Page 3 / 120');
  });

  it('changer un filtre, ou chercher un nom, ramène à la page 1 ; le nom n’entre pas dans l’adresse', async () => {
    const { urls, router } = await monter('/contacts?page=4');
    await screen.findByText('ZZ PAGE 4');
    await userEvent.selectOptions(screen.getByLabelText('Joignabilité'), 'email_valide');
    expect(await screen.findByText('ZZ PAGE 1')).toBeVisible();
    expect(param(urls.at(-1), 'filter[joignabilite]')).toBe('email_valide');

    await userEvent.click(screen.getByRole('button', { name: 'Page suivante' }));
    await screen.findByText('ZZ PAGE 2');
    await userEvent.type(screen.getByLabelText('Rechercher un contact par nom de famille'), 'inv');
    await waitFor(() => expect(param(urls.at(-1), 'filter[last_name]')).toBe('inv'));
    expect(param(urls.at(-1), 'page')).toBe('1');
    await waitFor(() => expect(router.state.location.search).toEqual({ joignabilite: 'email_valide' }));
  });

  it('total inconnu : on avance quand même, sans nombre de pages ; après les relectures, « — » remplace « … »', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    await monter('/contacts?page=119', false);
    await screen.findByText('ZZ PAGE 119');
    await userEvent.setup({ advanceTimers: vi.advanceTimersByTime }).click(screen.getByRole('button', { name: 'Page suivante' }));
    await screen.findByText('ZZ PAGE 120');
    expect(screen.getByRole('button', { name: 'Page suivante' })).toBeDisabled();
    expect(screen.getByRole('navigation', { name: 'Pagination' })).not.toHaveTextContent('/');
    expect(screen.getByText('…')).toBeVisible();

    for (let i = 0; i < 17; i++) await act(() => vi.advanceTimersByTimeAsync(DELAI_RELECTURE_MS));
    expect(screen.queryByText('…')).toBeNull();
    expect(screen.getByRole('heading', { name: 'Contacts' }).parentElement).toHaveTextContent('— décideurs identifiés');
  });
});
