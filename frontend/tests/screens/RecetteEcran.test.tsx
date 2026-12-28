/**
 * Recette par l'écran (26/12).
 * D1 : après connexion, l'écran de connexion est REMPLACÉ dans l'historique (« Précédent » n'y revient pas).
 * D3 : l'adresse est contrôlée à l'écran avant l'invitation.
 */
import { describe, it, expect, vi } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';

import { LoginPage } from '@/features/auth/LoginPage';
import { CodeEmailPage } from '@/features/auth/CodeEmailPage';
import { UsersPage } from '@/features/users/UsersPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, postJson } from '../msw/handlers';

describe('D1 — historique après connexion', () => {
  it.each([
    [false, '/'],
    [true, '/2fa'],
  ])('mot de passe accepté (second facteur : %s) : la page suivante remplace /login', async (requires_2fa, arrivee) => {
    const user = userEvent.setup();
    const view = await renderScreen(<LoginPage />, {
      path: '/login', outsideLayout: true, landingRoutes: ['/', '/2fa'],
      handlers: [postJson('/auth/login', { requires_2fa })],
    });
    const avant: number = (view.router.history as { length: number }).length;
    await user.type(screen.getByLabelText('Adresse e-mail'), 'jean@exemple.test');
    await user.type(screen.getByLabelText('Mot de passe'), 'motdepasse-42');
    await user.click(screen.getByRole('button', { name: 'Se connecter' }));
    await waitFor(() => expect(view.router.state.location.pathname).toBe(arrivee));
    expect((view.router.history as { length: number }).length).toBe(avant);
  });

  it('code accepté : l’accueil remplace l’écran du code', async () => {
    const user = userEvent.setup();
    const view = await renderScreen(<CodeEmailPage />, {
      path: '/2fa', outsideLayout: true, landingRoutes: ['/'],
      handlers: [postJson('/auth/code-email/verifier', {})],
    });
    const avant: number = (view.router.history as { length: number }).length;
    await user.type(screen.getByLabelText('Code à 6 chiffres'), '123456');
    await user.click(screen.getByRole('button', { name: 'Vérifier le code' }));
    await waitFor(() => expect(view.router.state.location.pathname).toBe('/'));
    expect((view.router.history as { length: number }).length).toBe(avant);
  });
});

describe('D3 — invitation', () => {
  it('refuse à l’écran une adresse mal formée, en français, sans rien envoyer', async () => {
    const user = userEvent.setup();
    const envois = vi.fn();
    await renderScreen(<UsersPage />, {
      path: '/users',
      handlers: [
        http.get(apiUrl('/auth/me'), () => HttpResponse.json({ user: { id: 'u-moi', name: 'Moi', email: 'moi@exemple.test' } })),
        http.get(apiUrl('/users'), () => HttpResponse.json({ data: [{ id: 'u-moi', name: 'Moi', email: 'moi@exemple.test', roles: ['owner'] }] })),
        http.post(apiUrl('/users'), () => { envois(); return HttpResponse.json({ data: {}, invitation_envoyee: false }, { status: 201 }); }),
      ],
    });
    await user.click(await screen.findByRole('button', { name: 'Inviter un utilisateur' }));
    await user.type(screen.getByRole('textbox', { name: 'Adresse e-mail' }), 'pasunmail');
    await user.type(screen.getByRole('textbox', { name: 'Nom' }), 'Personne Fictive');
    await user.click(screen.getByRole('button', { name: 'Créer le compte' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Saisissez une adresse e-mail complète');
    expect(envois).not.toHaveBeenCalled();

    await user.clear(screen.getByRole('textbox', { name: 'Adresse e-mail' }));
    await user.type(screen.getByRole('textbox', { name: 'Adresse e-mail' }), 'personne@exemple.test');
    expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Créer le compte' }));
    await waitFor(() => expect(envois).toHaveBeenCalledTimes(1));
  });
});
