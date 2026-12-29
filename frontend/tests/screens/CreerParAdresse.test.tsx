/** Menu « Créer » : le lien ouvre directement le formulaire de création, par l'adresse. Données fictives. */
import { describe, expect, it } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { MesTachesPage } from '@/features/crm/taches/MesTachesPage';
import { AffairesPage } from '@/features/crm/affaires/AffairesPage';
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
