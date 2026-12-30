/** « Dupliquer » demande : la même campagne pour les nouveaux, ou une autre campagne. */
import { beforeEach, describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http } from 'msw';
import { CampagnesPage } from '@/features/envoi/campagnes/CampagnesPage';
import { handlers } from '@/demo/handlers/envoi/campagnes.handlers';
import { demoDb } from '@/demo/base';
import { renderScreen } from '../../helpers/renderScreen';

const MEME = 'La même campagne, pour les nouveaux';
const AUTRE = 'Une autre campagne';

beforeEach(() => { demoDb.reinitialiser(); });

async function dupliquer(avant: (dialogue: HTMLElement, user: ReturnType<typeof userEvent.setup>) => void | Promise<void>) {
  const user = userEvent.setup();
  let corps: Record<string, unknown> | null = null;
  const espion = http.post('*/envoi/campagnes/:id/dupliquer', async ({ request }) => { corps = (await request.clone().json()) as Record<string, unknown>; });
  await renderScreen(<CampagnesPage />, { path: '/envoi/campagnes', url: '/envoi/campagnes', handlers: [espion, ...handlers], landingRoutes: ['/envoi/campagnes/$campagneId'] });
  const ligne = await screen.findByRole('row', { name: /Clubs d’entreprises Savoie/ });
  await user.click(within(ligne).getByRole('button', { name: /^Dupliquer/ }));
  const dialogue = await screen.findByRole('dialog');
  await avant(dialogue, user);
  await user.click(within(dialogue).getByRole('button', { name: /Créer la copie/ }));
  await waitFor(() => { expect(corps).not.toBeNull(); });
  return corps!;
}

describe('dupliquer : quelle campagne ?', () => {
  it('la cible gardée : « la même campagne » est cochée, et le dit au serveur', async () => {
    const corps = await dupliquer((dialogue) => {
      expect(within(dialogue).getByRole('radio', { name: MEME })).toBeChecked();
      expect(dialogue).toHaveTextContent('ne la recevront pas une seconde fois');
    });
    expect(corps).toMatchObject({ meme_campagne: true, garder_cible: true });
  });

  it('cible non gardée : « une autre campagne » est proposée ; le choix du pilote l’emporte', async () => {
    const corps = await dupliquer(async (dialogue, user) => {
      await user.click(within(dialogue).getByRole('checkbox', { name: 'Garder la même cible (recalculée)' }));
      expect(within(dialogue).getByRole('radio', { name: AUTRE })).toBeChecked();
      await user.click(within(dialogue).getByRole('radio', { name: MEME }));
    });
    expect(corps).toMatchObject({ meme_campagne: true, garder_cible: false });
  });

  it('« une autre campagne » avec la même cible', async () => {
    const corps = await dupliquer(async (dialogue, user) => {
      await user.click(within(dialogue).getByRole('radio', { name: AUTRE }));
      expect(dialogue).toHaveTextContent('une fois passé le délai entre deux campagnes');
    });
    expect(corps).toMatchObject({ meme_campagne: false, garder_cible: true });
  });
});
