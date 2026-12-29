/**
 * DM0-COQ — LE SÉLECTEUR DE PRODUIT (ADR-14, maquettes M2 validées).
 *
 * Ce que la garde tient :
 *  1. un seul produit (le cas d'Axion en production tant qu'Envoi est absent) :
 *     AUCUN sélecteur — la barre reste le menu de Will ;
 *  2. les deux produits actifs : le sélecteur est là, en haut de la barre ;
 *  3. passer à Envoi montre les 10 entrées des maquettes validées, et la
 *     coquille prend l'identité d'Envoi (sa pastille, son bandeau) ;
 *  4. revenir au CRM rend la DERNIÈRE page ouverte du CRM, pas l'accueil.
 */
import { beforeEach, describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

import { renderScreen } from '../helpers/renderScreen';
import { FEATURES_ENVOI_SEUL, FEATURES_LES_DEUX_PRODUITS, getJson, handlersEnvoi } from '../msw/handlers';

/**
 * Les entrées d'Envoi dans le menu à deux niveaux (rubrique « E-mails », structure validée le 20/12), dans l'ordre.
 *
 * Filet modifié : pourquoi — le nouveau menu fait foi (décision du responsable du projet). Il ne montre plus les
 * 10 entrées plates d'avant : Boîtes, Domaines, Serveurs, Chauffe et Alertes ne sont plus des entrées du menu
 * (elles s'ouvrent depuis Santé des envois et les réglages d'Envoi). Les 5 autres restent, et « Séquences » (« Relances auto » jusqu'au 24/12/2026),
 * « Messages types » et « Résultats » s'ajoutent. Même garantie : passer à Envoi montre EXACTEMENT les entrées
 * d'Envoi attendues dans l'ordre, et rien du CRM dans le panneau ouvert.
 */
const ENTREES_ENVOI: ReadonlyArray<readonly [string, string]> = [
  ['/envoi/campagnes', 'Campagnes'],
  ['/envoi/sequences', 'Séquences'],
  ['/envoi/campagnes/messages', 'Messages types'],
  ['/envoi/reponses', 'Réponses'],
  ['/envoi/campagnes/resultats', 'Résultats'],
  ['/envoi/sante', 'Santé des envois'],
  ['/envoi/desinscriptions', 'Désinscriptions'],
];

const ATTERRISSAGES = ['/', '/companies', '/envoi/campagnes', '/envoi/campagnes/messages'];

function racineDeLaCoquille(): HTMLElement {
  const racine = document.querySelector<HTMLElement>('[data-coquille]');
  expect(racine, 'La coquille doit porter `data-coquille` (RootLayout).').not.toBeNull();
  return racine as HTMLElement;
}

async function monter(chemin: string, features: unknown) {
  const vue = await renderScreen(<p>Contenu de la page</p>, {
    path: chemin,
    withLayout: true,
    handlers: [getJson('/config/features', features), ...handlersEnvoi()],
    landingRoutes: ATTERRISSAGES,
  });
  await waitFor(() => expect(vue.queryClient.getQueryState(['crm', 'features'])?.status).toBe('success'));
  return vue;
}

beforeEach(() => {
  window.sessionStorage.clear();
});

describe('Sélecteur de produit', () => {
  it('est CACHÉ avec un seul produit (défaut : Envoi absent)', async () => {
    const vue = await renderScreen(<p>Contenu de la page</p>, { path: '/companies', withLayout: true });
    await waitFor(() => expect(vue.queryClient.getQueryState(['crm', 'features'])?.status).toBe('success'));
    expect(screen.queryByRole('navigation', { name: 'Choisir le produit' })).toBeNull();
  });

  it('est CACHÉ avec Envoi seul', async () => {
    await monter('/envoi/campagnes', FEATURES_ENVOI_SEUL);
    expect(screen.queryByRole('navigation', { name: 'Choisir le produit' })).toBeNull();
  });

  it('est VISIBLE avec les deux produits, avec une pastille carrée par produit', async () => {
    await monter('/companies', FEATURES_LES_DEUX_PRODUITS);
    const selecteur = await screen.findByRole('navigation', { name: 'Choisir le produit' });
    const crm = within(selecteur).getByRole('link', { name: /CRM Pro/ });
    const envoi = within(selecteur).getByRole('link', { name: /Envoi/ });
    // Le produit courant est marqué (`aria-current`), l'autre non.
    expect(crm).toHaveAttribute('aria-current');
    expect(crm).toHaveAttribute('data-actif');
    expect(envoi).not.toHaveAttribute('aria-current');
    expect(envoi).not.toHaveAttribute('data-actif');
    // Pastille d'identité : son PROPRE `data-produit`, couleur par jeton.
    const pastilleE = envoi.querySelector('[data-pastille-produit]');
    expect(pastilleE).toHaveAttribute('data-produit', 'envoi');
    expect(pastilleE?.className).toContain('bg-produit');
    expect(pastilleE?.textContent).toBe('E');
    expect(crm.querySelector('[data-pastille-produit]')?.textContent).toBe('C');
  });

  it('passer à Envoi montre les entrées d’Envoi (rubrique E-mails) et l’identité d’Envoi', async () => {
    const vue = await monter('/companies', FEATURES_LES_DEUX_PRODUITS);
    expect(racineDeLaCoquille()).toHaveAttribute('data-produit', 'crm');

    const selecteur = await screen.findByRole('navigation', { name: 'Choisir le produit' });
    await userEvent.click(within(selecteur).getByRole('link', { name: /Envoi/ }));

    await waitFor(() => expect(vue.router.state.location.pathname).toBe('/envoi/campagnes'));
    await waitFor(() => expect(racineDeLaCoquille()).toHaveAttribute('data-produit', 'envoi'));

    // La rubrique « E-mails » s'ouvre seule selon l'URL : son panneau porte exactement les entrées d'Envoi.
    const panneau = await screen.findByRole('navigation', { name: 'E-mails' });
    const liens = within(panneau).getAllByRole('link');
    // Le bloc d'état des envois (pied du panneau) est un lien de plus, vers Santé des envois : on le met de côté.
    const entrees = liens.filter((a) => !a.closest('[data-testid="bloc-etat-envois"]'));
    expect(entrees.map((a) => a.getAttribute('href'))).toEqual(ENTREES_ENVOI.map(([to]) => to));
    for (const [, libelle] of ENTREES_ENVOI) {
      expect(within(panneau).getByText(libelle)).toBeInTheDocument();
    }
    // Aucun reste du menu du CRM dans le panneau ouvert.
    expect(within(panneau).queryByText('Entreprises')).toBeNull();

    // La teinte d'Envoi est bien celle des maquettes validées.
    const css = readFileSync(
      path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../src/styles/index.css'),
      'utf8',
    );
    const bloc = /\[data-produit=["']envoi["']\]\s*\{([^}]*)\}/.exec(css)?.[1] ?? '';
    expect(bloc).toMatch(/--color-produit:\s*#b23f16/i);
  });

  it('revenir au CRM rend la dernière page ouverte du CRM', async () => {
    const vue = await monter('/companies', FEATURES_LES_DEUX_PRODUITS);
    const selecteur = await screen.findByRole('navigation', { name: 'Choisir le produit' });

    await userEvent.click(within(selecteur).getByRole('link', { name: /Envoi/ }));
    await waitFor(() => expect(vue.router.state.location.pathname).toBe('/envoi/campagnes'));

    // Dans Envoi, on ouvre une autre page : elle sera rendue au retour.
    // Filet modifié : pourquoi — « Domaines » n'est plus une entrée du menu ; « Messages types » joue le même rôle
    // (une autre page d'Envoi que celle d'arrivée, qui doit être rendue au retour).
    const panneau = await screen.findByRole('navigation', { name: 'E-mails' });
    await userEvent.click(within(panneau).getByRole('link', { name: /Messages types/ }));
    await waitFor(() => expect(vue.router.state.location.pathname).toBe('/envoi/campagnes/messages'));

    const selecteurEnvoi = screen.getByRole('navigation', { name: 'Choisir le produit' });
    await userEvent.click(within(selecteurEnvoi).getByRole('link', { name: /CRM Pro/ }));
    await waitFor(() => expect(vue.router.state.location.pathname).toBe('/companies'));
    await waitFor(() => expect(racineDeLaCoquille()).toHaveAttribute('data-produit', 'crm'));

    // Et l'aller suivant vers Envoi rend la dernière page d'Envoi.
    const selecteurCrm = screen.getByRole('navigation', { name: 'Choisir le produit' });
    await userEvent.click(within(selecteurCrm).getByRole('link', { name: /Envoi/ }));
    await waitFor(() => expect(vue.router.state.location.pathname).toBe('/envoi/campagnes/messages'));
  });
});
