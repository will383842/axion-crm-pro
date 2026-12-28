/** Fenêtre « Connexions de … » : liste, vide, erreur. Données inventées. */
import { describe, expect, it } from 'vitest';
import { screen, within } from '@testing-library/react';
import { http, HttpResponse } from 'msw';

import { ConnexionsCompte } from '@/features/users/ConnexionsCompte';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson } from '../msw/handlers';

const monter = (handler: ReturnType<typeof getJson>) =>
  renderScreen(<ConnexionsCompte compte={{ id: 'u-autre', name: 'Autre Personne' }} onClose={() => undefined} />, { handlers: [handler] });
const fenetre = () => within(screen.getByRole('dialog', { name: 'Connexions de Autre Personne' }));

describe('connexions d’un compte', () => {
  it('liste l’appareil et la façon de se connecter', async () => {
    await monter(getJson('/users/u-autre/connexions', { data: [{ id: 1, le: '2026-01-01T10:00:00Z', methode: 'lien_magique', appareil: 'Firefox sur Windows' }] }));
    expect(await fenetre().findByText('Firefox sur Windows')).toBeVisible();
    expect(fenetre().getByText(/lien reçu par e-mail/)).toBeVisible();
  });

  it('dit qu’aucune connexion n’est enregistrée', async () => {
    await monter(getJson('/users/u-autre/connexions', { data: [] }));
    expect(await fenetre().findByText('Aucune connexion enregistrée.')).toBeVisible();
  });

  it('un échec de lecture se dit, sans passer pour une liste vide', async () => {
    await monter(http.get(apiUrl('/users/u-autre/connexions'), () => HttpResponse.json({}, { status: 500 })));
    expect(await fenetre().findByRole('alert')).toHaveTextContent('les connexions de ce compte');
    expect(fenetre().queryByText('Aucune connexion enregistrée.')).toBeNull();
  });
});
