/** A8 — plafonds en lecture, et ajout d'un prospect par la route existante. */
import { describe, expect, it } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { FileLinkedinPage } from './FileLinkedinPage';
import { renderScreen } from '../../../tests/helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse, recordPost } from '../../../tests/msw/handlers';
import type { HttpHandler } from '../../../tests/msw/handlers';

const FILE = {
  prospects: [], raison: null, arret: false, restants: { jour: 9, semaine: 40 },
  plafonds: { invitations_jour: 10, invitations_semaine: 40, messages_jour: 20, notes_mois: 3, jours_ouvres_seulement: true },
};
const monter = (handlers: HttpHandler[]) => renderScreen(<FileLinkedinPage />, { path: '/prospection-linkedin', handlers: [getJson('/prospection-linkedin/file', FILE), ...handlers] });
const remplir = async () => {
  await userEvent.click(await screen.findByRole('button', { name: 'Ajouter un prospect' }));
  await userEvent.type(screen.getByLabelText('Adresse du profil LinkedIn'), 'https://www.linkedin.com/in/exemple-test/');
  await userEvent.click(screen.getByRole('button', { name: 'Ajouter' }));
};

describe('A8 — file LinkedIn', () => {
  it('dit les plafonds, sans champ pour les changer', async () => {
    await monter([]);
    expect(await screen.findByText(/10 invitations par jour, 40 par semaine, 20 messages par jour, 3 notes par mois, jours ouvrés seulement/)).toBeVisible();
    expect(screen.queryByRole('spinbutton')).toBeNull();
  });

  it('seuls les champs saisis partent', async () => {
    const post = recordPost('/prospection-linkedin/prospects', { refus: null, cree: true, prospect_id: 'x' }, 201);
    await monter([post.handler]);
    await remplir();
    expect(await screen.findByText('Prospect ajouté.')).toBeVisible();
    expect(post.bodies).toEqual([{ profil: 'https://www.linkedin.com/in/exemple-test/', source: 'recherche' }]);
  });

  it('profil opposé : refus lisible, rien à forcer', async () => {
    await monter([http.post(apiUrl('/prospection-linkedin/prospects'), () => HttpResponse.json({ refus: 'oppose', cree: false, prospect_id: null }, { status: 409 }))]);
    await remplir();
    await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent('s’est opposée'));
    expect(screen.queryByRole('button', { name: /quand même|forcer/i })).toBeNull();
  });
});
