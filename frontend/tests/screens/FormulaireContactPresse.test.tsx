/** Fenêtre « Ajouter / Modifier un journaliste » : corps envoyé, erreur affichée, droit. Données inventées. */
import { describe, expect, it, vi } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';

import { FormulaireContactPresse } from '@/features/media/FormulaireContactPresse';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl } from '../msw/handlers';

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));

describe('contact presse saisi à la main', () => {
  it('n’envoie que les champs changés, avec la version lue à l’ouverture', async () => {
    let corps: unknown;
    await renderScreen(<FormulaireContactPresse contact={{ id: 7, first_name: 'Bob', last_name: 'Fictif', updated_at: '2026-01-01T10:00:00.000000Z' }} />, {
      handlers: [http.patch(apiUrl('/journalists/7'), async ({ request }) => { corps = await request.json(); return HttpResponse.json({ data: {} }); })],
    });
    await userEvent.click(screen.getByRole('button', { name: 'Modifier' }));
    await userEvent.type(screen.getByLabelText('Rubrique'), 'Climat');
    await userEvent.click(screen.getByRole('button', { name: 'Enregistrer' }));
    await waitFor(() => expect(corps).toEqual({ beat: 'Climat', updated_at: '2026-01-01T10:00:00.000000Z' }));
  });

  it('dit que le profil LinkedIn est pris, sans « Créer quand même »', async () => {
    let corps: unknown;
    await renderScreen(<FormulaireContactPresse />, {
      handlers: [http.post(apiUrl('/journalists'), async ({ request }) => {
        corps = await request.json();
        return HttpResponse.json({ error: 'doublon_probable', candidats: [{ motif: 'meme_profil_linkedin' }] }, { status: 409 });
      })],
    });
    await userEvent.click(screen.getByRole('button', { name: 'Ajouter' }));
    await userEvent.type(screen.getByLabelText('Nom'), 'Fictif');
    await userEvent.click(screen.getByRole('button', { name: 'Enregistrer' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Ce profil LinkedIn est déjà sur une autre fiche.');
    expect(corps).toEqual({ last_name: 'Fictif' });
    expect(screen.queryByRole('button', { name: /Créer quand même|Enregistrer/ })).toBeNull();
  });

  it('n’offre pas le bouton sans le droit de créer', async () => {
    await renderScreen(<FormulaireContactPresse />, { handlers: [http.get(apiUrl('/auth/me'), () => HttpResponse.json({ roles: ['viewer'], permissions: [] }))] });
    await waitFor(() => expect(screen.queryByRole('button', { name: 'Ajouter' })).toBeNull());
  });
});
