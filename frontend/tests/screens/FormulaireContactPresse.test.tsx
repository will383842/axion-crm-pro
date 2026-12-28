/** Fenêtre « Ajouter / Modifier un journaliste » : corps envoyé, erreur affichée, droit. Données inventées. */
import { describe, expect, it, vi } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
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
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Enregistrer' }));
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
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Enregistrer' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Ce profil LinkedIn est déjà sur une autre fiche.');
    expect(corps).toEqual({ last_name: 'Fictif' });
    expect(within(screen.getByRole('dialog')).queryByRole('button', { name: /Créer quand même|Enregistrer/ })).toBeNull();
  });

  it('liste les fiches ressemblantes, avec un lien qui ouvre la fiche à côté', async () => {
    await renderScreen(<FormulaireContactPresse />, {
      landingRoutes: ['/journalists/$journalistId'],
      handlers: [http.post(apiUrl('/journalists'), () => HttpResponse.json({ error: 'doublon_probable', message: 'Une ou plusieurs fiches ressemblent à celle-ci. Vérifiez avant de créer.', candidats: [{ id: 12, motif: 'meme_nom_et_media', first_name: 'Bob', last_name: 'Fictif', media: 'Média Inventé' }] }, { status: 409 }))],
    });
    await userEvent.click(screen.getByRole('button', { name: 'Ajouter' }));
    await userEvent.type(screen.getByLabelText('Nom'), 'Fictif');
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Enregistrer' }));
    const lien = await screen.findByRole('link', { name: 'Bob Fictif' });
    expect(lien).toHaveAttribute('href', '/journalists/12');
    expect(lien).toHaveAttribute('target', '_blank');
    expect(screen.getByRole('list', { name: 'Fiches ressemblantes' })).toHaveTextContent('Média Inventé · même nom, même média');
    expect(within(screen.getByRole('dialog')).getByRole('button', { name: 'Créer quand même' })).toBeVisible();
  });

  it.each([{ linkedin_slug: 'profil-invente' }, { linkedin_slug: null, linkedin_masque: true }])('en modification, dit qu’un profil LinkedIn existe déjà (%o)', async (profil) => {
    await renderScreen(<FormulaireContactPresse contact={{ id: 7, first_name: 'Bob', ...profil }} />);
    await userEvent.click(screen.getByRole('button', { name: 'Modifier' }));
    expect(screen.getByLabelText('Adresse du profil LinkedIn')).toHaveAccessibleDescription('Un profil LinkedIn est déjà enregistré. Laissez vide pour le garder.');
  });

  it('sans profil enregistré, ne le prétend pas', async () => {
    await renderScreen(<FormulaireContactPresse contact={{ id: 7, first_name: 'Bob', linkedin_slug: null }} />);
    await userEvent.click(screen.getByRole('button', { name: 'Modifier' }));
    expect(document.body.textContent).not.toContain('déjà enregistré');
  });

  it('n’offre pas le bouton sans le droit de créer', async () => {
    await renderScreen(<FormulaireContactPresse />, { handlers: [http.get(apiUrl('/auth/me'), () => HttpResponse.json({ roles: ['viewer'], permissions: [] }))] });
    await waitFor(() => expect(screen.queryByRole('button', { name: 'Ajouter' })).toBeNull());
  });
});
