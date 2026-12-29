/** Recette, suites 2 : page dans l'adresse, sélection, droits, confirmations. Données FICTIVES (dépôt public). */
import { afterEach, describe, expect, it, vi } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { RouterHistory } from '@tanstack/react-router';

const notes = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }));
vi.mock('sonner', () => ({ toast: notes, Toaster: () => null }));

import { ApporteurFichePage } from '@/features/apporteurs/ApporteurFichePage';
import { ApporteursPage } from '@/features/apporteurs/ApporteursPage';
import { PassagesPage } from '@/features/collecte/PassagesPage';
import { SiteDetailPage } from '@/features/collecte/sites/SiteDetailPage';
import { CompaniesListPage } from '@/features/companies/CompaniesListPage';
import { CorbeilleContacts } from '@/features/contacts/corbeille/CorbeilleContacts';
import { CandidatesPage } from '@/features/crm-console/CandidatesPage';
import { ProspectFichePage } from '@/features/prospects-apporteurs/ProspectFichePage';
import { ProspectsApporteursPage } from '@/features/prospects-apporteurs/ProspectsApporteursPage';
import { EffacementsDemandesPage } from '@/features/rgpd/EffacementsDemandesPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse } from '../msw/handlers';

afterEach(() => { notes.success.mockReset(); notes.error.mockReset(); });

const OWNER = getJson('/auth/me', { roles: ['owner'], permissions: ['companies.view', 'companies.update', 'companies.delete', 'data.export', 'scraping.run', 'workspaces.manage', 'users.manage', 'rgpd.handle', 'rgpd.view'] });
const LECTEUR = getJson('/auth/me', { roles: ['viewer'], permissions: ['companies.view'] });
const ADMIN = getJson('/auth/me', { roles: ['admin'], permissions: ['companies.view', 'data.export', 'users.manage', 'scraping.run'] });
const DROITS_ILLISIBLES = http.get(apiUrl('/auth/me'), () => new HttpResponse(null, { status: 500 }));
const demandes = (chemin: string, rendre: (p: URLSearchParams) => object) => {
  const vues: string[] = [];
  return { vues, handler: http.get(apiUrl(chemin), ({ request }) => { const p = new URL(request.url).searchParams; vues.push(p.toString()); return HttpResponse.json(rendre(p)); }) };
};

describe('page gardée dans l’adresse', () => {
  const apporteurs = () => demandes('/crm/reseau-apporteurs', (p) => ({ data: [{ id: 'a1', reference_externe: `zz-page-${p.get('page')}`, nom: `zz-page-${p.get('page')}`, type: 'societe', statut: 'actif', contrat_signe_le: null, contrat_fin_le: null, derniere_synchro_le: null }], meta: { total: 120 } }));

  it('rechargement : la page et le filtre de l’adresse sont repris ; changer de filtre ramène à la page 1', async () => {
    const { vues, handler } = apporteurs();
    const { router } = await renderScreen(<ApporteursPage />, { path: '/apporteurs', url: '/apporteurs?page=2&etape=actif', handlers: [handler] });
    expect(await screen.findByText('zz-page-2')).toBeInTheDocument();
    expect(vues).toEqual(['per_page=50&page=2&etape=actif']);
    await userEvent.click(screen.getByRole('button', { name: 'Suspendu' }));
    await waitFor(() => expect(router.state.location.href).toBe('/apporteurs?etape=suspendu'));
  });

  it('retour depuis une fiche, par le lien ou par « Précédent » : même page ; le menu, lui, ouvre la première', async () => {
    const { handler } = apporteurs();
    const { router } = await renderScreen(<ApporteursPage />, {
      path: '/apporteurs', handlers: [handler, getJson('/crm/reseau-apporteurs/a1', { data: { id: 'a1', reference_externe: 'zz-fiche', type: 'societe', statut: 'actif' } })],
      landingRoutes: [{ path: '/apporteurs/$apporteurId', element: <ApporteurFichePage /> }],
    });
    await userEvent.click(await screen.findByRole('button', { name: 'Page suivante' }));
    await userEvent.click(await screen.findByRole('link', { name: 'zz-page-2' }));
    await userEvent.click(await screen.findByRole('link', { name: /Tous les apporteurs/ }));
    expect(await screen.findByText('zz-page-2')).toBeInTheDocument();
    (router.history as RouterHistory).go(-2);
    expect(await screen.findByText('zz-page-2')).toBeInTheDocument();
    await router.navigate({ to: '/apporteurs', search: {} });
    expect(await screen.findByText('zz-page-1')).toBeInTheDocument();
    (router.history as RouterHistory).back();
    expect(await screen.findByText('zz-page-2')).toBeInTheDocument();
  });

  it('une page qui n’existe pas ramène à la dernière, une valeur inconnue est ignorée', async () => {
    const { vues, handler } = apporteurs();
    await renderScreen(<ApporteursPage />, { path: '/apporteurs', url: '/apporteurs?page=99&etape=%3Cscript%3E', handlers: [handler] });
    expect(await screen.findByText('zz-page-3')).toBeInTheDocument();
    expect(vues.join()).not.toContain('etape');
  });

  it('un nom cherché ne va jamais dans l’adresse, mais il est retrouvé avec la page', async () => {
    const { vues, handler } = demandes('/prospects-apporteurs', (p) => ({ data: [{ id: 'p1', site_id: 's', url: 'u', nom: `ZZ ${p.get('q') ?? ''} ${p.get('page')}` }], sites: [], page: 1, limite: 50, total: 120 }));
    const { router } = await renderScreen(<ProspectsApporteursPage />, { path: '/prospects-apporteurs', handlers: [handler], landingRoutes: ['/prospects-apporteurs/$prospectId', '/prospects-apporteurs/a-verifier'] });
    await userEvent.type(await screen.findByLabelText('Recherche'), 'Dupont');
    await screen.findByText('ZZ Dupont 1');
    await userEvent.click(screen.getByRole('button', { name: 'Page suivante' }));
    await waitFor(() => expect(router.state.location.href).toBe('/prospects-apporteurs?page=2'));
    await userEvent.click(await screen.findByRole('link', { name: 'ZZ Dupont 2' }));
    await screen.findByTestId('landing');
    (router.history as RouterHistory).back();
    expect(await screen.findByLabelText('Recherche')).toHaveValue('Dupont');
    expect(vues.at(-1)).toContain('q=Dupont&page=2');
  });
});

it('vivier : la suite s’affiche, et un rechargement ramène aussi loin', async () => {
  const candidat = (id: number) => ({ id, first_name: 'ZZ', last_name: `Candidat${id}`, relation_type: 'candidat_video', lifecycle_stage: 'nouveau', person_key: null, consent_vivier_at: null, derniere_interaction_at: null, cv_ref: null, opt_out: false, tags: [] });
  const { handler } = demandes('/crm/candidates', (p) => { const n = Number(p.get('cursor') ?? '1'); return { data: [candidat(n)], meta: { per_page: 50, next_cursor: n < 3 ? String(n + 1) : null, prev_cursor: null, has_more: n < 3 } }; });
  const { router } = await renderScreen(<CandidatesPage />, { path: '/console/vivier', url: '/console/vivier?page=2', consoleFeatures: 'vivier', handlers: [handler, getJson('/crm/candidates/counts', { total: 3, by_relation_type: {}, by_lifecycle_stage: {} })] });
  expect(await screen.findByText(/Candidat2/)).toBeInTheDocument();
  expect(screen.queryByText(/Candidat3/)).toBeNull();
  await userEvent.click(screen.getByRole('button', { name: 'Afficher la suite' }));
  expect(await screen.findByText(/Candidat3/)).toBeInTheDocument();
  expect(screen.getByText('3 fiches affichées')).toBeInTheDocument();
  await waitFor(() => expect(router.state.location.href).toBe('/console/vivier?page=3'));
});

it('entreprises : changer de page garde la sélection, changer un filtre la vide et le dit', async () => {
  const { handler } = demandes('/companies', (p) => ({ data: [{ id: Number(p.get('page')), siren: '1', denomination: `ZZ ${p.get('page')}` }], meta: { total: 150, last_page: 2 } }));
  const { router } = await renderScreen(<CompaniesListPage />, {
    path: '/companies', landingRoutes: ['/companies/$companyId', '/coverage'],
    handlers: [handler, OWNER, getJson('/companies/stats', {}), getJson('/companies/pays', { data: [] }), getJson('/referentiels/geo', { regions: [], departments: [] }), getJson('/saved-views', { data: [] })],
  });
  const tout = async () => userEvent.click(await screen.findByLabelText('Sélectionner toutes les fiches affichées'));
  await tout();
  await userEvent.click(screen.getByRole('button', { name: 'Page suivante' }));
  await waitFor(() => expect(router.state.location.href).toBe('/companies?page=2'));
  await waitFor(() => expect(screen.getByLabelText('Sélectionner toutes les fiches affichées')).not.toBeChecked());
  await tout();
  expect(screen.getByText('2 sélectionnées')).toBeInTheDocument();
  // Deux clics sans attendre : le dernier compte.
  screen.getByRole('button', { name: 'Page précédente' }).click();
  await Promise.resolve();
  screen.getByRole('button', { name: 'Page suivante' }).click();
  await waitFor(() => expect(router.state.location.href).toBe('/companies?page=2'));
  await userEvent.click(screen.getByRole('button', { name: 'Prospectables' }));
  expect(await screen.findByText('Filtres changés : la sélection (2 fiches) a été vidée.')).toHaveAttribute('role', 'status');
  expect(screen.queryByText(/sélectionnées/)).toBeNull();
});

describe('collecte d’un site', () => {
  const P = '/collecte/sites/s1/passages';
  const passages = getJson(P, { data: [{ id: 'p1', mode: 'reel', issue: 'pause', motif_arret: null, debut_le: '2026-12-20T10:00:00Z' }] });
  const site = (reel_ouvert?: boolean) => getJson('/collecte/sites/s1', { data: { id: 's1', domaine: 'exemple.test', nom: null, statut: 'actif', plage_horaire: '09:00-19:00', reel_ouvert } });
  const ouvrir = (...handlers: Parameters<typeof renderScreen>[1] extends infer O ? NonNullable<O extends { handlers?: infer H } ? H : never> : never) =>
    renderScreen(<SiteDetailPage />, { path: '/collecte/sites/$siteId', url: '/collecte/sites/s1', handlers: [passages, ...handlers] });

  it.each([[false], [undefined]])('collecte éteinte (%s) : dite, « Lancer en réel » et « Reprendre » fermés, « Arrêter » ouvert', async (etat) => {
    await ouvrir(OWNER, site(etat));
    expect(await screen.findByRole('button', { name: 'Lancer en réel' })).toBeDisabled();
    await userEvent.click(screen.getByRole('tab', { name: 'Passages' }));
    expect(await screen.findByRole('button', { name: /^Reprendre/ })).toBeDisabled();
    expect(screen.getByRole('button', { name: /^Arrêter/ })).toBeEnabled();
    expect(screen.getAllByText(/collecte réelle est éteinte/)).toHaveLength(2);
    expect(document.body).not.toHaveTextContent('COLLECTE_SITES_REEL_ENABLED');
  });

  it('collecte ouverte : le propriétaire lance ; un refus dit son motif', async () => {
    await ouvrir(OWNER, site(true), http.post(apiUrl(P), () => HttpResponse.json({ message: 'Passage refusé.', motif: 'le site n’est pas actif' }, { status: 409 })));
    await userEvent.click(await screen.findByRole('button', { name: 'Lancer en réel' }));
    await userEvent.click(await screen.findByRole('button', { name: 'Lancer le passage réel' }));
    expect(await screen.findByText('Passage refusé : le site n’est pas actif.')).toHaveAttribute('role', 'alert');
  });

  it.each([['administrateur', ADMIN, 2, true], ['lecteur', LECTEUR, 0, true], ['droits illisibles', DROITS_ILLISIBLES, 2, false]] as const)('gestes selon les droits du serveur : %s', async (_nom, moi, gestes, ferme) => {
    await renderScreen(<PassagesPage siteId="s1" reelOuvert />, { path: '/collecte/sites/x', handlers: [passages, moi] });
    await screen.findByTestId('passage-p1');
    await waitFor(() => expect(screen.queryAllByRole('button', { name: /^(Reprendre|Arrêter)/ })).toHaveLength(gestes));
    await waitFor(() => { if (ferme) expect(screen.getByRole('button', { name: 'Lancer maintenant' })).toBeDisabled(); else expect(screen.getByRole('button', { name: 'Lancer maintenant' })).toBeEnabled(); });
    if (gestes > 0) expect(screen.getByRole<HTMLButtonElement>('button', { name: /^Reprendre/ }).disabled).toBe(ferme);
  });
});

describe('oppositions', () => {
  const url = '/prospects-apporteurs/p1';
  const fiche = (statut: () => number) => renderScreen(<ProspectFichePage />, {
    path: '/prospects-apporteurs/$prospectId', url,
    handlers: [OWNER, getJson(url, { data: { id: 'p1', url: 'u', nom: 'ZZ', telephone: null, vu_sur_sites: 1, oppositions: [], updated_at: null, sources: [] } }), http.post(apiUrl(`${url}/opposition`), () => HttpResponse.json({}, { status: statut() }))],
  });

  it('prospect : confirmation claire ; une panne laisse la fenêtre ouverte, un second essai passe', async () => {
    let statut = 500;
    await fiche(() => statut);
    await userEvent.click(await screen.findByLabelText('Poser l’opposition appel'));
    const fenetre = screen.getByRole('dialog', { name: 'Poser une opposition définitive ?' });
    expect(fenetre).toHaveTextContent(/Appel \(fixe et automatisé\).*Personne ne pourra retirer/);
    await userEvent.click(within(fenetre).getByRole('button', { name: 'Confirmer l’opposition' }));
    expect(await within(fenetre).findByRole('alert')).toHaveTextContent('n’est pas encore enregistrée');
    statut = 200;
    await userEvent.click(within(fenetre).getByRole('button', { name: 'Confirmer l’opposition' }));
    expect(await screen.findByRole('status')).toHaveTextContent('Opposition enregistrée');
    expect(screen.queryByRole('dialog')).toBeNull();
  });

  it('prospect : Échap n’enregistre rien, et le dit', async () => {
    await fiche(() => 200);
    await userEvent.click(await screen.findByLabelText('Poser l’opposition sms'));
    await userEvent.keyboard('{Escape}');
    expect(await screen.findByText('Aucune opposition n’a été enregistrée.')).toBeInTheDocument();
  });
});

it.each([['lecteur', LECTEUR, /Seuls le propriétaire et l’administrateur peuvent les restaurer/], ['propriétaire', OWNER, /Vous pouvez les restaurer/]] as const)('corbeille des contacts, %s : dit qui peut restaurer', async (_nom, moi, phrase) => {
  await renderScreen(<CorbeilleContacts open onClose={() => undefined} />, { path: '/console/contacts', handlers: [moi, getJson('/crm/contacts/corbeille', { data: [] })] });
  expect(await screen.findByText(phrase)).toBeInTheDocument();
});

it.each([[500, /n’a pas pu traiter.*reste ouverte/], [409, /déjà traitée/], [403, /réservée au propriétaire/]])('demande d’effacement, %i : la vraie raison', async (status, phrase) => {
  await renderScreen(<EffacementsDemandesPage />, { path: '/rgpd/effacements', handlers: [OWNER,
    getJson('/rgpd/requests', { data: [{ id: 1, type: 'erasure', status: 'pending', requested_at: '2026-12-01T10:00:00Z' }], current_page: 1, last_page: 1 }),
    http.post(apiUrl('/rgpd/requests/1/process'), () => HttpResponse.json({ error: 'x' }, { status }))] });
  await userEvent.click(await screen.findByRole('button', { name: /Marquer comme traité/ }));
  await userEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: /Marquer|Confirmer/ }));
  await waitFor(() => expect(notes.error).toHaveBeenCalledWith(expect.stringMatching(phrase)));
});
