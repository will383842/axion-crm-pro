/**
 * CRM2-01 (correctif de relecture) — le menu branché (`MenuLateral`) garde l'espace de travail et le sélecteur de
 * produit ; « Tout arrêter » reste dans l'en-tête de l'espace Envoi, sur toute page ; le tiroir mobile suit la largeur.
 */
import { beforeEach, describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { renderScreen } from '../helpers/renderScreen';
import { FEATURES_ENVOI_SEUL, FEATURES_LES_DEUX_PRODUITS, ME_FIXTURE, getJson, handlersEnvoi } from '../msw/handlers';

const ATTERRISSAGES = ['/', '/companies', '/envoi/campagnes', '/envoi/reponses', '/envoi/domaines'];

async function monter(chemin: string, features: unknown, enPlus: ReturnType<typeof getJson>[] = []) {
  const vue = await renderScreen(<p>Contenu de la page</p>, {
    path: chemin,
    withLayout: true,
    handlers: [
      ...enPlus,
      getJson('/auth/me', { ...ME_FIXTURE, workspace: { id: 'ws-1', name: 'Axion-IA' } }),
      getJson('/config/features', features),
      ...handlersEnvoi(),
    ],
    landingRoutes: ATTERRISSAGES,
  });
  await waitFor(() => expect(vue.queryClient.getQueryState(['crm', 'features'])?.status).toBe('success'));
  return vue;
}

beforeEach(() => {
  window.sessionStorage.clear();
});

describe('MenuLateral — espace de travail et sélecteur de produit', () => {
  it('montre l’espace de travail courant dans le menu', async () => {
    await monter('/companies', FEATURES_LES_DEUX_PRODUITS);
    const nav = screen.getByRole('navigation', { name: 'Navigation principale' });
    expect(await within(nav).findByTestId('espace-courant')).toHaveAttribute('title', 'Axion-IA');
  });

  it('avec les deux produits : le sélecteur est dans le menu et mène d’un produit à l’autre', async () => {
    const vue = await monter('/companies', FEATURES_LES_DEUX_PRODUITS);
    const nav = screen.getByRole('navigation', { name: 'Navigation principale' });
    const selecteur = within(nav).getByRole('navigation', { name: 'Choisir le produit' });
    expect(within(selecteur).getByRole('link', { name: /CRM Pro/ })).toHaveAttribute('data-actif');

    await userEvent.click(within(selecteur).getByRole('link', { name: /Envoi/ }));
    await waitFor(() => expect(vue.router.state.location.pathname).toBe('/envoi/campagnes'));
  });

  it('avec Envoi seul : pas de sélecteur de produit, mais l’espace de travail reste', async () => {
    await monter('/envoi/campagnes', FEATURES_ENVOI_SEUL);
    const nav = screen.getByRole('navigation', { name: 'Navigation principale' });
    expect(within(nav).queryByRole('navigation', { name: 'Choisir le produit' })).toBeNull();
    expect(within(nav).getByTestId('espace-courant')).toBeInTheDocument();
  });
});

describe('« Tout arrêter » — toujours dans l’en-tête d’Envoi', () => {
  it.each(['/envoi/campagnes', '/envoi/domaines', '/envoi/reponses'])('visible sur %s, panneau E-mails ou non', async (chemin) => {
    await monter(chemin, FEATURES_LES_DEUX_PRODUITS);
    const entete = screen.getByRole('banner');
    expect(await within(entete).findByRole('button', { name: /^tout arrêter$/i })).toBeInTheDocument();
    // Un seul exemplaire : le panneau du menu ne le double pas.
    expect(screen.getAllByRole('button', { name: /^tout arrêter$/i })).toHaveLength(1);
  });
});

describe('MenuLateral — les compteurs et l’état des envois viennent du serveur', () => {
  it('Réponses, Santé des envois et le point de feu dit en toutes lettres', async () => {
    await monter('/envoi/campagnes', FEATURES_LES_DEUX_PRODUITS, [
      getJson('/envoi/compteurs', { reponses_a_traiter: 7, alertes_ouvertes: 2 }),
      getJson('/envoi/etat', { etat: 'actif', feu: 'vert', depuis: '2027-01-12T08:00:00+01:00', par: null, motif: null }),
    ]);
    const panneau = await screen.findByRole('navigation', { name: 'E-mails' });
    expect(await within(panneau).findByRole('img', { name: '7 réponses à traiter' })).toBeInTheDocument();
    expect(within(panneau).getByRole('img', { name: '2 alertes d’envoi ouvertes' })).toBeInTheDocument();
    expect(await within(panneau).findByRole('img', { name: 'État des envois : normaux' })).toBeInTheDocument();
  });
});
