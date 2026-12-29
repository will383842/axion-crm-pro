/** Menu « Créer » : le lien ouvre directement le formulaire de création, par l'adresse. Données fictives. */
import { afterEach, describe, expect, it } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { MesTachesPage } from '@/features/crm/taches/MesTachesPage';
import { AffairesPage } from '@/features/crm/affaires/AffairesPage';
import { ContactsHubPage } from '@/features/crm-console/ContactsHubPage';
import { resetLocation, setLocation } from '../helpers/location';
import { renderScreen } from '../helpers/renderScreen';
import { getJson, ME_FIXTURE } from '../msw/handlers';

const cas = [
  { nom: 'tâche', ecran: <MesTachesPage />, chemin: '/taches', titre: 'Ajouter une tâche' },
  { nom: 'affaire', ecran: <AffairesPage />, chemin: '/affaires', titre: 'Créer une affaire' },
];
const compte = (permissions: string[]) => getJson('/auth/me', { ...ME_FIXTURE, roles: [], permissions });

describe.each(cas)('créer par l’adresse : $nom', (c) => {
  it('ouvre le formulaire, puis retire le paramètre : « Annuler » ne le rouvre pas', async () => {
    const view = await renderScreen(c.ecran, { path: c.chemin, url: `${c.chemin}?creer=1`, handlers: [compte(['companies.view', 'companies.update'])] });
    expect(await screen.findByRole('dialog', { name: c.titre })).toBeVisible();
    await waitFor(() => expect(view.router.state.location.search).toEqual({}));
    await userEvent.click(screen.getByRole('button', { name: 'Annuler' }));
    expect(screen.queryByRole('dialog')).toBeNull();
  });

  it('en lecture seule : aucun formulaire', async () => {
    const view = await renderScreen(c.ecran, { path: c.chemin, url: `${c.chemin}?creer=1`, handlers: [compte(['companies.view'])] });
    await waitFor(() => expect(view.router.state.location.search).toEqual({}));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
  });
});

describe('créer par l’adresse : contact', () => {
  afterEach(() => resetLocation());
  /** Cet écran lit l'adresse du navigateur, pas celle du routeur. */
  async function ouvrir(geste: 'ajouter' | 'importer', permissions: string[]) {
    setLocation(`http://localhost:3000/console/contacts?${geste}=1`);
    await renderScreen(<ContactsHubPage />, { path: '/console/contacts', consoleFeatures: 'open', landingRoutes: [{ path: '/console/personnes/$personKey' }], handlers: [compte(permissions),
      getJson('/crm/contacts-hub/counts', { total: 0, by_relation_type: {}, by_lifecycle_stage: {}, gestes_fiches: true }),
      getJson('/crm/contacts-hub', { data: [], meta: { per_page: 50, next_cursor: null, prev_cursor: null, has_more: false } })] });
    // Le bouton « Corbeille » n'apparaît qu'une fois les gestes annoncés par le serveur.
    expect(await screen.findByText('Corbeille')).toBeInTheDocument();
  }

  it.each(['ajouter', 'importer'] as const)('« %s » avec le droit : la fenêtre s’ouvre', async (geste) => {
    await ouvrir(geste, ['companies.view', 'companies.create']);
    expect(await screen.findByRole('dialog')).toBeVisible();
  });

  it.each(['ajouter', 'importer'] as const)('« %s » en lecture seule : aucune fenêtre', async (geste) => {
    await ouvrir(geste, ['companies.view']);
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
  });
});
