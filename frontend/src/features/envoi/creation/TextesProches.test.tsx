/** Lot P-C : l'alerte « textes trop proches » s'affiche à l'étape 4 avec les autres contrôles, et ne ferme jamais « Continuer ». */
import { expect, it, vi } from 'vitest';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { EtapeControles } from './EtapeControles';

const DETAIL = 'Votre texte ressemble beaucoup à celui de « Salons du printemps » (92 % en commun, autre domaine d’envoi). Cela n’empêche pas l’envoi.';

vi.mock('./api', () => ({
  useControles: () => ({
    data: { controles: [{ code: 'textes_proches', libelle: 'Texte différent de vos autres campagnes', etat: 'attention', detail: DETAIL }], bloquants: 0 },
    isError: false,
    refetch: vi.fn(),
  }),
}));

it('dit quelle campagne a presque le même texte, « À surveiller », et laisse continuer', async () => {
  const suite = vi.fn();
  const onBloquants = vi.fn();
  render(<EtapeControles brouillonId="bro-1" empreinte="1" suite={suite} retour={vi.fn()} onBloquants={onBloquants} />);
  const ligne = within(screen.getByRole('list', { name: 'Contrôles avant lancement' })).getByRole('listitem');
  expect(ligne).toHaveTextContent('Texte différent de vos autres campagnes');
  expect(ligne).toHaveTextContent('« Salons du printemps »');
  expect(ligne).toHaveTextContent('À surveiller');
  expect(screen.getByText('Rien ne bloque · 1 point à surveiller')).toBeVisible();
  expect(onBloquants).toHaveBeenLastCalledWith(0);
  await userEvent.setup().click(screen.getByRole('button', { name: 'Continuer : lancement' }));
  expect(suite).toHaveBeenCalledOnce();
});
