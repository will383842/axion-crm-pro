/** V2-59 — palette ⌘K étendue : prospects apporteurs et apporteurs sous contrat. Données inventées. */
import { describe, expect, it } from 'vitest';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { GlobalSearch } from '@/components/ui/GlobalSearch';
import { renderScreen } from '../helpers/renderScreen';
import { getJson } from '../msw/handlers';

const LECTEUR = ['companies.view', 'llm.view_usage', 'rgpd.view'];
const moi = (permissions: string[]) => getJson('/auth/me', { user: { id: 'u-1', name: 'Test', email: 'u@example.invalid', current_workspace_id: 'ws-1' }, roles: [], permissions });

const CHARGE = {
  companies: [],
  contacts: [],
  tags: [],
  prospects_apporteurs: [{ id: 'p1', nom: 'Zorglub Agent', url: 'https://exemple.test/agent/1', telephone: '+33612345678' }],
  apporteurs: [{ id: 'a1', reference_externe: 'zz-ref-0001', statut: 'actif' }],
  indice_entreprises: null,
};

async function chercher(terme: string, permissions: string[] = LECTEUR) {
  const vue = await renderScreen(<GlobalSearch />, { consoleFeatures: 'open', handlers: [moi(permissions), getJson('/search', CHARGE)] });
  await vue.queryClient.fetchQuery({ queryKey: ['auth', 'me'], queryFn: () => Promise.resolve({ permissions }) });
  await userEvent.click(screen.getByRole('button', { name: 'Recherche globale' }));
  await userEvent.type(screen.getByRole('combobox'), terme);
}

describe('GlobalSearch — recherche étendue (V2-59)', () => {
  it('affiche les prospects apporteurs et les apporteurs sous contrat', async () => {
    await chercher('zorglub');
    expect(await screen.findByText('Zorglub Agent')).toBeVisible();
    expect(screen.getByText('zz-ref-0001')).toBeVisible();
    expect(screen.queryByText(/Aucun résultat/)).not.toBeInTheDocument();
  });

  it('sans contacts.view_pii : aucun téléphone affiché, même si le serveur en envoie un', async () => {
    await chercher('zorglub');
    await screen.findByText('Zorglub Agent');
    expect(screen.queryByText(/612345678/)).not.toBeInTheDocument();
  });

  it('avec contacts.view_pii : le téléphone est affiché', async () => {
    await chercher('zorglub', [...LECTEUR, 'contacts.view_pii']);
    expect(await screen.findByText('+33612345678')).toBeVisible();
  });

  it('TÉMOIN : charge sans les nouvelles familles, la palette ne casse pas', async () => {
    await renderScreen(<GlobalSearch />, { handlers: [getJson('/search', { companies: [], contacts: [], tags: [] })] });
    await userEvent.click(screen.getByRole('button', { name: 'Recherche globale' }));
    await userEvent.type(screen.getByRole('combobox'), 'zzzz');
    expect(await screen.findByText(/Aucun résultat pour « zzzz »/)).toBeVisible();
  });
});
