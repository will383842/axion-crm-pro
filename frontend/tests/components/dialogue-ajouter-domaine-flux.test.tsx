/**
 * ENV-L1-FLUX — le flux saisi dans « Ajouter un domaine » PART vers l'API.
 * Avant : le dialogue n'envoyait que `nom` (l'API exige `flux` → 422 systématique).
 * Valeurs possibles : prospection (défaut), lettre, reseau — aucune autre.
 */
import { describe, expect, it } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { DialogueAjouterDomaine } from '@/features/envoi/infrastructure/composants/DialogueAjouterDomaine';
import { renderScreen } from '../helpers/renderScreen';
import { recordPost } from '../msw/handlers';

async function monter(bodies: { handler: ReturnType<typeof recordPost>['handler'] }) {
  await renderScreen(<DialogueAjouterDomaine ouvert fermer={() => undefined} />, { handlers: [bodies.handler] });
  await userEvent.type(await screen.findByLabelText('Nom du domaine'), 'flux-fictif.example');
}

describe('DialogueAjouterDomaine — flux', () => {
  it('propose exactement prospection, lettre et reseau', async () => {
    const r = recordPost('/envoi/domaines', { domaine: {}, dns: [] }, 201);
    await monter(r);
    const options = Array.from((await screen.findByLabelText<HTMLSelectElement>("Flux")).options).map((o) => o.value);
    expect(options).toEqual(['prospection', 'lettre', 'reseau']);
  });

  it('envoie le flux par défaut (prospection) avec le nom', async () => {
    const r = recordPost<{ nom: string; flux: string }>('/envoi/domaines', { domaine: {}, dns: [] }, 201);
    await monter(r);
    await userEvent.click(screen.getByRole('button', { name: 'Ajouter le domaine' }));
    await waitFor(() => expect(r.bodies).toHaveLength(1));
    expect(r.bodies[0]).toEqual({ nom: 'flux-fictif.example', flux: 'prospection' });
  });

  it('envoie le flux choisi (reseau)', async () => {
    const r = recordPost<{ nom: string; flux: string }>('/envoi/domaines', { domaine: {}, dns: [] }, 201);
    await monter(r);
    await userEvent.selectOptions(screen.getByLabelText('Flux'), 'reseau');
    await userEvent.click(screen.getByRole('button', { name: 'Ajouter le domaine' }));
    await waitFor(() => expect(r.bodies).toHaveLength(1));
    expect(r.bodies[0]).toEqual({ nom: 'flux-fictif.example', flux: 'reseau' });
  });
});
