/**
 * Recette « saisie fausse » — administration.
 *  A. Vider le budget IA ne doit pas l'enregistrer à 0 (`Number('') === 0` couperait l'IA).
 *  B. Une invitation refusée (422) dit POURQUOI, avec la phrase du serveur.
 */
import { describe, expect, it, vi } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { toast } from 'sonner';

import { SettingsPage } from '@/features/settings/SettingsPage';
import { UsersPage } from '@/features/users/UsersPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl } from '../msw/handlers';

describe('Recette administration — saisies', () => {
  it('budget IA vidé : rien n’est envoyé au serveur', async () => {
    const envois: unknown[] = [];
    await renderScreen(<SettingsPage />, {
      path: '/settings',
      handlers: [
        http.get(apiUrl('/workspace'), () =>
          HttpResponse.json({ id: 'e1', name: 'Exemple', slug: 'exemple', cost_cap_eur: 1000, settings: {} }),
        ),
        http.put(apiUrl('/workspace'), async ({ request }) => {
          envois.push(await request.json());
          return HttpResponse.json({ data: {} });
        }),
      ],
    });

    const budget = await screen.findByRole('spinbutton', { name: /Budget IA/ });
    await userEvent.clear(budget);
    await userEvent.click(screen.getByRole('button', { name: 'Enregistrer' }));

    expect(budget).toBeRequired();
    expect(envois).toEqual([]);
  });

  it('invitation refusée en 422 : la raison du serveur est affichée', async () => {
    const erreur = vi.spyOn(toast, 'error');
    await renderScreen(<UsersPage />, {
      path: '/users',
      handlers: [
        http.get(apiUrl('/auth/me'), () => HttpResponse.json({ user: { id: 'u1', name: 'Moi', email: 'moi@exemple.test' } })),
        http.get(apiUrl('/users'), () => HttpResponse.json({ data: [] })),
        http.post(apiUrl('/users'), () =>
          HttpResponse.json({ message: 'Cette adresse est déjà utilisée par un compte.' }, { status: 422 }),
        ),
      ],
    });

    await userEvent.click(await screen.findByRole('button', { name: 'Inviter un utilisateur' }));
    await userEvent.type(screen.getByRole('textbox', { name: 'Adresse e-mail' }), 'deja@exemple.test');
    await userEvent.type(screen.getByRole('textbox', { name: 'Nom' }), 'Deja Pris');
    await userEvent.click(screen.getByRole('button', { name: 'Créer le compte' }));

    await waitFor(() => expect(erreur).toHaveBeenCalledWith('Cette adresse est déjà utilisée par un compte.'));
  });
});
