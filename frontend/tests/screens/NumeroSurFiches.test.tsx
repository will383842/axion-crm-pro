/** Après un effacement ou une opposition : les fiches entreprise qui portent encore un numéro de la personne. Données inventées. */
import { describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { EffacementsDemandesPage } from '@/features/rgpd/EffacementsDemandesPage';
import { NumeroSurFiches } from '@/features/rgpd/NumeroSurFiches';
import { RgpdRequestsPage } from '@/features/rgpd/RgpdRequestsPage';
import { renderScreen } from '../helpers/renderScreen';
import { getJson, recordPost } from '../msw/handlers';

const OPTIONS = { path: '/rgpd/requests', landingRoutes: ['/companies/$companyId'] };
const DROITS = getJson('/auth/me', { roles: ['owner'], permissions: ['rgpd.handle', 'rgpd.view_pii', 'companies.view'] });
const demande = (plus: object = {}) => ({ id: 5, type: 'erasure', status: 'pending', subject_email: 'camille@example.test', requested_at: '2026-12-20T09:00:00Z', processed_at: null, metadata: {}, ...plus });
const bilan = { fiches_entreprise: { total: 2, lignes: [{ id: 41, nom: 'Exemple SAS' }, { id: 42, nom: null }] } };

describe('Fiches entreprise qui portent encore un numéro de la personne', () => {
  it.each([
    ['Demandes RGPD, effacement', 'erasure', <RgpdRequestsPage key="a" />, 'Marquer comme traitée'],
    ['Demandes RGPD, opposition', 'opposition', <RgpdRequestsPage key="b" />, 'Marquer comme traitée'],
    ['Demandes des personnes', 'erasure', <EffacementsDemandesPage key="c" />, 'Marquer comme traité (mise à l’écart faite)'],
  ])('%s : la liste s’affiche, dit que le numéro est gardé, et mène à la fiche', async (_titre, type, ecran, geste) => {
    const vue = await renderScreen(ecran, { ...OPTIONS, handlers: [DROITS, getJson('/rgpd/requests', { data: [demande({ type })] }), recordPost('/rgpd/requests/5/process', { request: demande({ type, status: 'done' }), result: bilan }).handler] });
    const ouvrir = await screen.findByRole('button', { name: geste === 'Marquer comme traitée' ? 'Traiter' : /Marquer comme traité/ });
    await waitFor(() => { expect(ouvrir).toBeEnabled(); });
    await userEvent.click(ouvrir);
    await userEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: geste }));
    expect(await screen.findByText('2 fiches entreprise portent encore un numéro de cette personne')).toBeInTheDocument();
    expect(screen.getByText(/Le numéro est gardé : c’est à vous de décider de le retirer/)).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Fiche n° 42' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /retirer|supprimer/i })).toBeNull();
    await userEvent.click(screen.getByRole('link', { name: 'Exemple SAS' }));
    await waitFor(() => { expect(vue.router.state.location.pathname).toBe('/companies/41'); });
  });

  it('demande déjà traitée : les liens restent dans la liste, datés du traitement', async () => {
    await renderScreen(<RgpdRequestsPage />, { ...OPTIONS, handlers: [DROITS, getJson('/rgpd/requests', { data: [demande({ status: 'done', metadata: { result: bilan } })] })] });
    expect(await screen.findByRole('link', { name: 'Exemple SAS' })).toBeInTheDocument();
    expect(screen.getByText(/Numéro présent au traitement sur/)).toBeInTheDocument();
  });

  const NON_FAITE = 'Fiches entreprise qui portent son numéro : recherche non faite, à vérifier à la main.';

  it.each([
    ['demande traitée', 200, { request: demande({ status: 'done' }), result: { fiches_entreprise: null } }],
    ['dernier propriétaire : l’effacement attend, la prospection est arrêtée', 422, { message: 'La prospection est arrêtée.', prospection_arretee: true, fiches_entreprise: null }],
  ])('recherche en échec, %s : l’écran le dit, jamais « aucune »', async (_titre, status, corps) => {
    await renderScreen(<RgpdRequestsPage />, { ...OPTIONS, handlers: [DROITS, getJson('/rgpd/requests', { data: [demande()] }), recordPost('/rgpd/requests/5/process', corps, status).handler] });
    const ouvrir = await screen.findByRole('button', { name: 'Traiter' });
    await waitFor(() => { expect(ouvrir).toBeEnabled(); });
    await userEvent.click(ouvrir);
    await userEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Marquer comme traitée' }));
    expect(await screen.findByText(NON_FAITE)).toBeInTheDocument();
  });

  it('demande déjà traitée, recherche en échec : la liste le dit aussi ; une demande d’avant cette recherche ne dit rien', async () => {
    await renderScreen(<RgpdRequestsPage />, { ...OPTIONS, handlers: [DROITS, getJson('/rgpd/requests', { data: [demande({ status: 'done', metadata: { result: { fiches_entreprise: null } } }), demande({ id: 6, status: 'done', metadata: { result: {} } })] })] });
    expect(await screen.findAllByText(NON_FAITE)).toHaveLength(1);
  });

  it('liste coupée : dit qu’il y en a d’autres ; liste vide : rien', async () => {
    await renderScreen(<><NumeroSurFiches total={1} coupee lignes={[{ id: 41, nom: 'Exemple SAS' }]} /><NumeroSurFiches total={0} lignes={[]} /></>, OPTIONS);
    expect(await screen.findByText(/Il y en a d’autres, non listées ici/)).toBeInTheDocument();
    expect(screen.getAllByRole('note')).toHaveLength(1);
  });
});
