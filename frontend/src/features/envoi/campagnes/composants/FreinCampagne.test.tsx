/** Frein par campagne : le suivi et la fenêtre « Reprendre » disent pourquoi la campagne est en pause. */
import { describe, expect, it } from 'vitest';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { handlers as handlersCampagnes } from '@/demo/handlers/envoi/campagnes.handlers';
import { CampagneSuiviPage } from '../CampagneSuiviPage';
import { renderScreen } from '../../../../../tests/helpers/renderScreen';

const MESSAGE = 'Mise en pause par le frein : 3 adresses mortes sur 62 personnes. Vérifiez la liste avant de reprendre.';
const CHEMIN = '/envoi/campagnes/$campagneId';

const ouvrir = (id: string) => renderScreen(<CampagneSuiviPage />, { path: CHEMIN, url: `/envoi/campagnes/${id}`, handlers: handlersCampagnes });

describe('Frein par campagne', () => {
  it('affiche le motif sur le suivi, puis dans la fenêtre « Reprendre » avec le nombre de pauses', async () => {
    await ouvrir('cmp-frein');
    expect(await screen.findByTestId('bandeau-frein')).toHaveTextContent(MESSAGE);
    await userEvent.click(screen.getByRole('button', { name: 'Reprendre' }));
    const fenetre = await screen.findByRole('dialog');
    expect(fenetre).toHaveTextContent(MESSAGE);
    expect(fenetre).toHaveTextContent('Déjà mise en pause 2 fois par le frein.');
    expect(within(fenetre).getByRole('button', { name: 'Reprendre la campagne' })).toBeEnabled();
  });

  it('ne dit rien d’une campagne que le frein n’a jamais touchée', async () => {
    await ouvrir('cmp-blq-sequence_en_pause');
    await screen.findByTestId('bandeau-blocage');
    expect(screen.queryByTestId('bandeau-frein')).toBeNull();
    expect(screen.queryByText(/par le frein/)).toBeNull();
  });
});
