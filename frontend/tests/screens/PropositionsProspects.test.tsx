/** V2-04 — « Informations à vérifier » : deux valeurs côte à côte avec leur origine, et la personne décide. Fixtures FICTIVES (dépôt public). */
import { describe, expect, it } from 'vitest';
import { act, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { PropositionsProspectsPage, type FicheProposee, type PropositionProspect } from '@/features/prospects-apporteurs/PropositionsProspectsPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, http, HttpResponse } from '../msw/handlers';

const vue = (valeur: string, plus = {}) => ({ valeur, origine: 'collecte' as const, site: 'site.exemple.test', url: 'https://site.exemple.test/a', passage_id: null, passage_le: null, vu_le: '2026-11-03T09:00:00Z', revu_le: '2026-11-03T09:00:00Z', ...plus });
const fiche = (id: string, champs: Partial<FicheProposee['champs']>): FicheProposee => ({ id, site: 'site.exemple.test', url: 'https://site.exemple.test/a', premiere_vue_le: '2026-11-03T09:00:00Z', champs: { nom: null, telephone: null, code_postal: null, ...champs }, oppositions: [] });
const CONFLIT: PropositionProspect = {
  id: 7, type: 'conflit', champ: 'code_postal', motif: null, recue_le: '2026-12-20T09:00:00Z', reporte_le: null, empreinte: 'emp-7', decidable: true,
  fiches: [fiche('f-1', { nom: vue('Agent Test'), code_postal: vue('38000') })],
  proposee: vue('69001', { site: 'autre.exemple.test', vu_le: '2026-12-20T09:00:00Z', revu_le: '2026-12-20T09:00:00Z', passage_id: 'p', passage_le: '2026-12-20T08:00:00Z' }),
};
const FUSION: PropositionProspect = {
  id: 8, type: 'fusion', champ: null, motif: 'meme_telephone', recue_le: '2026-12-20T09:00:00Z', reporte_le: null, empreinte: 'emp-8', decidable: true,
  fiches: [fiche('f-1', { nom: vue('Agent Test') }), fiche('f-2', { telephone: vue('+33102030405', { origine: 'manuelle', url: null, site: null }) })],
};

/** Monte l'écran sur un petit serveur qui retire la question une fois tranchée. */
async function ecran(lignes: PropositionProspect[], refus?: { status: number; message: string }) {
  const envois: unknown[] = [];
  let reste = lignes;
  await renderScreen(<PropositionsProspectsPage />, {
    path: '/prospects-apporteurs/a-verifier',
    handlers: [
      http.get(apiUrl('/prospects-apporteurs/propositions'), ({ request }) => {
        const tard = new URL(request.url).searchParams.get('vue') === 'plus_tard';
        return HttpResponse.json({ data: tard ? [] : reste, totaux: { a_decider: reste.length, plus_tard: 0 }, page: 1, pages: 1 });
      }),
      http.post(apiUrl('/prospects-apporteurs/propositions/:id/decision'), async ({ request, params }) => {
        envois.push({ id: params['id'], ...(await request.json() as object) });
        if (refus) return HttpResponse.json({ message: refus.message }, { status: refus.status });
        reste = reste.filter((p) => String(p.id) !== params['id']);
        return HttpResponse.json({ data: {} });
      }),
    ],
  });
  return envois;
}

describe('informations à vérifier', () => {
  it('montre les deux valeurs, leur origine et leur date', async () => {
    await ecran([CONFLIT]);
    const gauche = within(await screen.findByRole('region', { name: 'Sur la fiche' }));
    const droite = within(screen.getByRole('region', { name: 'Trouvé par la collecte' }));
    expect(gauche.getByText('38000')).toBeInTheDocument();
    expect(gauche.getByRole('link', { name: 'site.exemple.test' })).toHaveAttribute('href', 'https://site.exemple.test/a');
    expect(droite.getByText('69001')).toBeInTheDocument();
    expect(droite.getByText(/autre\.exemple\.test/).closest('p')?.textContent).toMatch(/Vue sur autre\.exemple\.test le .*2026.*passage de collecte du/);
  });

  it('remplacer au clavier envoie ce qui était affiché, puis annonce le résultat et y place le focus', async () => {
    const envois = await ecran([CONFLIT]);
    (await screen.findByRole('button', { name: 'Remplacer : Code postal de Agent Test' })).focus();
    await userEvent.keyboard('{Enter}');
    expect(await screen.findByText(/la fiche a été mise à jour/)).toHaveFocus();
    expect(envois).toEqual([{ id: '7', choix: 'remplacer', empreinte: 'emp-7' }]);
    expect(await screen.findByText('Rien à vérifier')).toBeInTheDocument();
  });

  it('un double clic n’envoie qu’une décision', async () => {
    const envois = await ecran([CONFLIT]);
    await userEvent.dblClick(await screen.findByRole('button', { name: 'Garder : Code postal de Agent Test' }));
    await screen.findByText('Rien à vérifier');
    expect(envois).toHaveLength(1);
  });

  it('deux clics avant tout nouvel affichage : un seul envoi, et le message reste celui de la réussite', async () => {
    const envois = await ecran([CONFLIT]);
    const b = await screen.findByRole('button', { name: /^Remplacer/ });
    act(() => { b.click(); b.click(); });
    expect(await screen.findByText(/la fiche a été mise à jour/)).toBeInTheDocument();
    await screen.findByText('Rien à vérifier');
    expect(envois).toHaveLength(1);
  });

  it('les oppositions de chaque fiche se lisent sur les cartes', async () => {
    const [a, b] = FUSION.fiches as [FicheProposee, FicheProposee];
    await ecran([{ ...CONFLIT, champ: 'telephone', fiches: [{ ...a, oppositions: ['email'] }] }, { ...FUSION, fiches: [a, { ...b, oppositions: ['appel', 'sms'] }] }]);
    const cote = async (nom: string) => within(await screen.findByRole('region', { name: nom }));
    expect((await cote('Sur la fiche')).getByText('Opposition : e-mail')).toBeInTheDocument();
    expect((await cote('Fiche A')).queryByText(/Opposition/)).not.toBeInTheDocument();
    expect((await cote('Fiche B')).getByText('Opposition : appel et SMS')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Même personne : garder la fiche A' }));
    expect(screen.getByRole('group', { name: 'Confirmer la fusion' })).toHaveTextContent('Ce qui est fermé sur l’autre fiche (appel et SMS) sera aussi fermé sur celle-ci.');
  });

  it('au clavier, demander la fusion place le focus sur la confirmation ; annuler le rend au bouton d’origine', async () => {
    const envois = await ecran([FUSION]);
    (await screen.findByRole('button', { name: 'Même personne : garder la fiche B' })).focus();
    await userEvent.keyboard('{Enter}');
    expect(screen.getByRole('group', { name: 'Confirmer la fusion' })).toHaveFocus();
    await userEvent.tab();
    expect(screen.getByRole('button', { name: 'Confirmer' })).toHaveFocus();
    await userEvent.tab();
    await userEvent.keyboard('{Enter}');
    expect(screen.getByRole('button', { name: 'Même personne : garder la fiche B' })).toHaveFocus();
    expect(envois).toEqual([]);
  });

  it('un refus du serveur est affiché en clair et la question reste', async () => {
    await ecran([CONFLIT], { status: 409, message: 'La fiche a changé depuis l’affichage : relisez-la, puis décidez.' });
    await userEvent.click(await screen.findByRole('button', { name: /^Remplacer/ }));
    expect(await screen.findByRole('alert')).toHaveTextContent('La fiche a changé');
    expect(screen.getByTestId('proposition-7')).toBeInTheDocument();
  });

  it('une fusion demande une confirmation, prévient pour le numéro, et envoie la fiche gardée', async () => {
    const envois = await ecran([FUSION]);
    await userEvent.click(await screen.findByRole('button', { name: 'Même personne : garder la fiche A' }));
    expect(envois).toEqual([]);
    expect(screen.getByRole('group', { name: 'Confirmer la fusion' })).toHaveTextContent('le numéro de l’autre fiche ne passe pas');
    await userEvent.click(screen.getByRole('button', { name: 'Annuler' }));
    await userEvent.click(screen.getByRole('button', { name: 'Même personne : garder la fiche B' }));
    await userEvent.click(screen.getByRole('button', { name: 'Confirmer' }));
    await waitFor(() => expect(envois).toEqual([{ id: '8', choix: 'fusionner', empreinte: 'emp-8', principale: 'f-2' }]));
  });

  it('sans voir les numéros, on ne peut que remettre à plus tard', async () => {
    await ecran([{ ...CONFLIT, champ: 'telephone', decidable: false }]);
    expect(await screen.findByRole('button', { name: /^Plus tard/ })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^(Garder|Remplacer)/ })).not.toBeInTheDocument();
  });

  it('une panne n’est pas présentée comme une liste vide', async () => {
    await renderScreen(<PropositionsProspectsPage />, { path: '/prospects-apporteurs/a-verifier',
      handlers: [http.get(apiUrl('/prospects-apporteurs/propositions'), () => HttpResponse.json({ message: 'panne' }, { status: 500 }))] });
    expect(await screen.findByText(/les informations à vérifier/)).toBeInTheDocument();
    expect(screen.queryByText('Rien à vérifier')).not.toBeInTheDocument();
  });
});
