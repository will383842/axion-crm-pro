/** `useEtatListe` — la case de départ ne s'applique qu'à une adresse nue ; « tout » s'écrit `?tout=1`. */
import { act, screen, waitFor } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import { useEtatListe } from '@/hooks/useEtatListe';
import { renderScreen } from '../helpers/renderScreen';

type Actions = ReturnType<typeof useEtatListe<{ statut: string; q: string }>>;
let actions: Actions;

function Liste({ avecDepart }: { avecDepart: boolean }) {
  actions = useEtatListe({ statut: '', q: '' }, { prives: ['q'], ...(avecDepart ? { depart: { statut: 'pret' } } : {}) });
  return <p data-testid="etat">{`${actions.etat.statut}|${actions.etat.q}|${actions.page}`}</p>;
}

const monter = (url: string, avecDepart = true) => renderScreen(<Liste avecDepart={avecDepart} />, { path: '/liste', url });
type Vue = Awaited<ReturnType<typeof monter>>;
const etat = () => screen.getByTestId('etat').textContent;
const adresse = (v: Vue) => v.router.state.location.search as Record<string, unknown>;

describe('useEtatListe — option `depart`', () => {
  it('adresse nue : la case de départ est appliquée et écrite dans l’adresse', async () => {
    const v = await monter('/liste');
    expect(etat()).toBe('pret||1');
    await waitFor(() => expect(adresse(v)).toEqual({ statut: 'pret' }));
  });

  it('`?tout=1` : aucun filtre, et l’adresse ne change pas', async () => {
    const v = await monter('/liste?tout=1');
    expect(etat()).toBe('||1');
    expect(adresse(v)).toEqual({ tout: 1 });
  });

  it('lien partiel : la case de départ ne s’ajoute pas en cachette', async () => {
    const v = await monter('/liste?q=exemple');
    expect(etat()).toBe('|exemple|1');
    expect(adresse(v)).toEqual({ q: 'exemple' });
  });

  it('la page seule n’est pas un filtre', async () => {
    const v = await monter('/liste?page=2');
    expect(etat()).toBe('pret||2');
    await waitFor(() => expect(adresse(v)).toEqual({ statut: 'pret', page: 2 }));
  });

  it('retirer le dernier filtre écrit `tout=1` ; en reposer un le retire', async () => {
    const v = await monter('/liste');
    await waitFor(() => expect(adresse(v)).toEqual({ statut: 'pret' }));
    act(() => { actions.filtrer({ statut: '' }); });
    await waitFor(() => expect(adresse(v)).toEqual({ tout: 1 }));
    act(() => { actions.filtrer({ statut: 'autre' }); });
    await waitFor(() => expect(adresse(v)).toEqual({ statut: 'autre' }));
  });

  it('un texte privé seul : `tout=1` est écrit, le texte jamais', async () => {
    const v = await monter('/liste?tout=1');
    act(() => { actions.filtrer({ q: 'exemple' }); });
    await waitFor(() => expect(v.router.state.location.state).toMatchObject({ liste: { prives: { q: 'exemple' } } }));
    expect(adresse(v)).toEqual({ tout: 1 });
  });

  it('retour à l’adresse nue (lien du menu, « Précédent ») : la case de départ revient', async () => {
    const v = await monter('/liste?tout=1');
    await act(async () => { await v.router.navigate({ to: '.', search: {} as never }); });
    await waitFor(() => expect(etat()).toBe('pret||1'));
    await waitFor(() => expect(adresse(v)).toEqual({ statut: 'pret' }));
  });

  it('sans `depart` : rien n’est écrit, ni à l’ouverture ni en retirant les filtres', async () => {
    const v = await monter('/liste', false);
    expect(etat()).toBe('||1');
    expect(adresse(v)).toEqual({});
    act(() => { actions.filtrer({ statut: 'pret' }); });
    await waitFor(() => expect(adresse(v)).toEqual({ statut: 'pret' }));
    act(() => { actions.filtrer({ statut: '' }); });
    await waitFor(() => expect(adresse(v)).toEqual({}));
  });
});
