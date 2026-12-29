/** R2-34, points 2 et 3 : sans proposition, l'écran le dit sans « 0 » ; la nouvelle fiche choisit son entreprise. Données FICTIVES. */
import { beforeEach, describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';

import { demoDb } from '@/demo/base';
import { handlers as reponses } from '@/demo/handlers/envoi/reponses.handlers';
import { api } from '@/demo/outils';
import { ReponsesARattacherPage } from '@/features/envoi/reponses/ReponsesARattacherPage';
import { renderScreen } from '../../helpers/renderScreen';
import { getJson } from '../../msw/handlers';

beforeEach(() => demoDb.reinitialiser());

const moi = getJson('/auth/me', { user: { id: 'u', totp_enabled_at: '2026-12-01' }, roles: [], permissions: ['companies.view', 'users.manage', 'workspaces.manage'] });
const page = (...handlers: ReturnType<typeof http.get>[]) => renderScreen(<ReponsesARattacherPage />, {
  path: '/envoi/reponses/a-rattacher', url: '/envoi/reponses/a-rattacher', handlers: [...handlers, ...reponses, moi],
});

describe('« À rattacher »', () => {
  it('sans proposition : « Aucune fiche proposée », sans « 0 »', async () => {
    await page(http.get(api('/envoi/reponses/:id'), ({ params }) => HttpResponse.json({ reponse: demoDb.reponses.trouver(String(params['id'])), fil: [], suggestions_rattachement: [] })));
    expect((await screen.findAllByRole('heading', { name: 'Aucune fiche proposée' })).length).toBeGreaterThan(0);
    expect(screen.queryByText(/0 fiche/)).toBeNull();
  });

  it('nouvelle fiche : l’entreprise se choisit dans la liste, et son identifiant part', async () => {
    let envoye: Record<string, unknown> | null = null;
    await page(
      getJson('/crm/entreprises/choix', { data: [{ id: 9, denomination: 'ZZ ATELIER', siren: null, siret: null, code_postal: null, ville: null }], indice: null }),
      http.post(api('/envoi/reponses/:id/creer-fiche'), async ({ request }) => {
        envoye = (await request.json()) as Record<string, unknown>;
        return HttpResponse.json({ error: 'validation', message: 'Refus d’essai.' }, { status: 422 });
      }),
    );
    const user = userEvent.setup();
    await user.click((await screen.findAllByRole('button', { name: 'Créer une nouvelle fiche dans le CRM' }))[0]!);
    const dialogue = await screen.findByRole('dialog');
    expect(within(dialogue).getByRole('group', { name: 'Entreprise de la fiche' })).toHaveAccessibleDescription(/L’entreprise doit déjà exister au CRM/);
    for (const [nom, valeur] of [['Prénom', 'Zoe'], ['Nom', 'Test']] as const) {
      await user.clear(within(dialogue).getByRole('textbox', { name: nom }));
      await user.type(within(dialogue).getByRole('textbox', { name: nom }), valeur);
    }
    const champ = within(dialogue).getByRole('combobox', { name: 'Organisation' });
    await user.clear(champ);
    await user.type(champ, 'ZZ atelier');
    await user.click(await within(dialogue).findByRole('option', { name: /ZZ ATELIER/ }));
    await user.click(within(dialogue).getByRole('button', { name: 'Créer la fiche' }));
    await waitFor(() => expect(envoye).not.toBeNull());
    expect(envoye).toMatchObject({ entreprise_id: 9, organisation: 'ZZ ATELIER' });
  });
});
