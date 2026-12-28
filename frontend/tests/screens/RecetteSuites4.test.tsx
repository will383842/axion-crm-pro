/** Recette, suites 4 : plafond de sélection, réponses perdues, confirmation, connexion complète, encodage, poste partagé. Données FICTIVES (dépôt public). */
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { QueryClientProvider } from '@tanstack/react-query';
import { RouterProvider, createMemoryHistory, createRouter, type AnyRoute, type AnyRouter, type RouterHistory } from '@tanstack/react-router';

const notes = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }));
vi.mock('sonner', () => ({ toast: notes, Toaster: () => null }));

import { UserMenu } from '@/components/layout/UserMenu';
import { Modal } from '@/components/ui';
import { PassagesPage } from '@/features/collecte/PassagesPage';
import { SiteDetailPage } from '@/features/collecte/sites/SiteDetailPage';
import { CompaniesListPage } from '@/features/companies/CompaniesListPage';
import { ImportContacts } from '@/features/contacts/import/ImportContacts';
import { DesinscriptionsPage } from '@/features/envoi/conformite/DesinscriptionsPage';
import { ListeManuelleDetailPage } from '@/features/listes/ListeManuelleDetailPage';
import { ProspectFichePage } from '@/features/prospects-apporteurs/ProspectFichePage';
import { ProspectsApporteursPage } from '@/features/prospects-apporteurs/ProspectsApporteursPage';
import { RgpdRequestsPage } from '@/features/rgpd/RgpdRequestsPage';
import { ComptePage } from '@/features/settings/ComptePage';
import { EffacementsDemandesPage } from '@/features/rgpd/EffacementsDemandesPage';
import { noterCompte, oublierListes, rechercheDeLaListe, retenirListe } from '@/hooks/useEtatListe';
import { api, reponsePerdue } from '@/lib/api';
import { remonterParFiche } from '@/lib/remontage';
import { memoriserArrivee, prendreRetour } from '@/lib/arrivee-console';
import { navigations, setLocation } from '../helpers/location';
import { ouiEtCompter } from '../helpers/questions';
import { createTestQueryClient, renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, getStatus, http, HttpResponse } from '../msw/handlers';
import { server } from '../msw/server';

// F1 : quitter une saisie pose la question ; ici on répond « OK, abandonner », comme le fait la personne.
ouiEtCompter({
  'demandes RGPD : après une réponse perdue sur A, la note de A n’est pas dans la demande B': 1,
  'demandes RGPD : la réponse de A ne ferme pas la fenêtre de B ; relecture échouée dite ; « Annuler » vide l’e-mail': 2,
  'réussite tardive : qui a quitté la fiche n’y est pas ramené': 1,
  '404 après réponse perdue tardive : qui a quitté la fiche n’y est pas ramené': 1,
});

beforeEach(() => { oublierListes(); });
afterEach(() => { notes.success.mockReset(); notes.error.mockReset(); });

const PERMISSIONS = ['companies.view', 'companies.update', 'data.export', 'scraping.run', 'workspaces.manage', 'users.manage', 'rgpd.handle', 'rgpd.view'];
const compte = (id: string) => getJson('/auth/me', { user: { id, totp_enabled_at: '2026-12-01' }, roles: ['owner'], permissions: PERMISSIONS });
const OWNER = compte('compte-a');
const ILLISIBLES = getStatus('/auth/me', 500);
const PERDUE = () => HttpResponse.error();
const REGISTRE = getJson('/envoi/opposition', { data: [], meta: { page: 1, par_page: 50, total: 0, pages: 0 }, resume: { total: 0, ce_mois: 0, ce_mois_par_lien: 0, domaines_entiers: 0, organisations: 0 } });
const ENTREPRISES = [getJson('/companies/stats', {}), getJson('/companies/pays', { data: [] }), getJson('/referentiels/geo', { regions: [], departments: [] }), getJson('/saved-views', { data: [] })];

it('entreprises : au-delà de 500 fiches, rien n’est ajouté ni perdu, et l’écran le dit', async () => {
  const page = (p: number) => Array.from({ length: p === 1 ? 499 : 2 }, (_, i) => ({ id: p * 1000 + i, siren: '1', denomination: `ZZ ${p}-${i}` }));
  await renderScreen(<CompaniesListPage />, {
    path: '/companies', landingRoutes: ['/companies/$companyId', '/coverage'],
    handlers: [OWNER, ...ENTREPRISES, http.get(apiUrl('/companies'), ({ request }) => HttpResponse.json({ data: page(Number(new URL(request.url).searchParams.get('page'))), meta: { total: 150, last_page: 2 } }))],
  });
  const tout = () => screen.findByLabelText('Sélectionner toutes les fiches affichées');
  await userEvent.click(await tout());
  expect(screen.getByText('499 sélectionnées')).toBeInTheDocument();
  await userEvent.click(screen.getByRole('button', { name: 'Page suivante' }));
  await waitFor(() => { expect(screen.getByLabelText('Sélectionner toutes les fiches affichées')).not.toBeChecked(); });
  await userEvent.click(await tout());
  expect(screen.getByRole('alert')).toHaveTextContent('500 fiches au plus à la fois : les 2 fiches de cette page n’ont pas été ajoutées. Vos 499 fiches déjà cochées sont gardées');
  expect(screen.getByText('499 sélectionnées')).toBeInTheDocument();
  // Décocher fait taire l'avertissement et ne retire que la page affichée.
  await userEvent.click(screen.getByRole('button', { name: 'Page précédente' }));
  await waitFor(() => { expect(screen.getByLabelText('Sélectionner toutes les fiches affichées')).toBeChecked(); });
  await userEvent.click(await tout());
  expect(screen.queryByRole('alert')).toBeNull();
  expect(screen.queryByText(/sélectionnées/)).toBeNull();
});

describe('réponse perdue : ne rien affirmer, relire', () => {
  it.each([['coupure', PERDUE], ['relais 504', () => new HttpResponse(null, { status: 504 })]])('demande d’effacement, %s', async (_nom, reponse) => {
    let faite = false;
    await renderScreen(<EffacementsDemandesPage />, { path: '/rgpd/effacements', handlers: [OWNER,
      http.get(apiUrl('/rgpd/requests'), ({ request }) => HttpResponse.json({ data: faite && !request.url.includes('toutes') ? [] : [{ id: 1, type: 'erasure', status: faite ? 'done' : 'pending', requested_at: '2026-12-01T10:00:00Z' }], current_page: 1, last_page: 1 })),
      http.post(apiUrl('/rgpd/requests/1/process'), () => { faite = true; return reponse(); })] });
    await userEvent.click(await screen.findByRole('button', { name: /Marquer comme traité/ }));
    await userEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: /Marquer/ }));
    expect(await screen.findByRole('alert')).toHaveTextContent(/nous ne savons pas si la demande EFF-0001 a été traitée.*Vérifiez/);
    expect(notes.error).not.toHaveBeenCalled();
    expect(await screen.findByText('Aucune demande d’effacement ouverte')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Relire les demandes' }));
    expect(await screen.findByText('Traitée')).toBeInTheDocument();
  });

  const url = '/prospects-apporteurs/p1';
  const opposer = async (enregistree: boolean, relecture = true) => {
    let posee = false;
    await renderScreen(<ProspectFichePage />, { path: '/prospects-apporteurs/$prospectId', url, handlers: [OWNER,
      http.get(apiUrl(url), () => (posee && !relecture ? HttpResponse.error() : HttpResponse.json({ data: { id: 'p1', url: 'u', nom: 'ZZ', telephone: null, vu_sur_sites: 1, oppositions: posee && enregistree ? ['sms'] : [], updated_at: null, sources: [] } }))),
      http.post(apiUrl(`${url}/opposition`), () => { posee = true; return HttpResponse.error(); })] });
    await userEvent.click(await screen.findByLabelText('Poser l’opposition sms'));
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Confirmer l’opposition' }));
  };

  it('opposition enregistrée malgré tout : la fiche relue le dit', async () => {
    await opposer(true);
    expect(await screen.findByRole('status')).toHaveTextContent('Opposition enregistrée');
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(screen.getByTestId('canal-sms')).toHaveTextContent('Opposé');
  });

  it.each([['fiche relue, pas d’opposition', true], ['relecture perdue aussi', false]])('%s : la fenêtre reste, sans affirmer', async (_nom, relecture) => {
    await opposer(false, relecture);
    const alerte = await within(screen.getByRole('dialog')).findByRole('alert');
    expect(alerte).toHaveTextContent(/nous ne savons pas si l’opposition est enregistrée/);
    expect(alerte).not.toHaveTextContent(/pas encore enregistrée/);
    expect(screen.getByRole('button', { name: 'Confirmer l’opposition' })).toBeEnabled();
    await waitFor(() => { expect(screen.queryAllByText(/n’a pas pu être relue/)).toHaveLength(relecture ? 0 : 2); });
  });
});

it('demandes RGPD : après une réponse perdue sur A, la note de A n’est pas dans la demande B', async () => {
  const demande = (id: number) => ({ id, type: 'erasure', status: 'pending', subject_email: `zz${id}@example.test`, requested_at: '2026-12-01T10:00:00Z' });
  await renderScreen(<RgpdRequestsPage />, { path: '/rgpd/requests', handlers: [OWNER, getJson('/rgpd/requests', { data: [demande(1), demande(2)] }), http.post(apiUrl('/rgpd/requests/1/process'), PERDUE)] });
  await userEvent.click((await screen.findAllByRole('button', { name: 'Traiter' }))[0]!);
  const fenetre = () => within(screen.getByRole('dialog'));
  await userEvent.type(fenetre().getByRole('textbox'), 'Note de A');
  await userEvent.click(fenetre().getAllByRole('button').at(-1)!);
  await waitFor(() => { expect(screen.queryByRole('dialog')).toBeNull(); });
  expect(notes.error).toHaveBeenCalledWith(expect.stringMatching(/Vérifiez son statut/));
  await userEvent.click(screen.getAllByRole('button', { name: 'Traiter' })[1]!);
  expect(fenetre().getByRole('textbox')).toHaveValue('');
  await userEvent.type(fenetre().getByRole('textbox'), 'Brouillon{Escape}');
  await userEvent.click(screen.getAllByRole('button', { name: 'Traiter' })[0]!);
  expect(fenetre().getByRole('textbox')).toHaveValue('');
});

it('demandes RGPD : la réponse de A ne ferme pas la fenêtre de B ; relecture échouée dite ; « Annuler » vide l’e-mail', async () => {
  const demande = (id: number) => ({ id, type: 'erasure', status: 'pending', subject_email: `zz${id}@example.test`, requested_at: '2026-12-01T10:00:00Z' });
  let repondre = () => {};
  let panne = false;
  await renderScreen(<RgpdRequestsPage />, { path: '/rgpd/requests', handlers: [OWNER, http.get(apiUrl('/rgpd/requests'), () => (panne ? HttpResponse.error() : HttpResponse.json({ data: [demande(1), demande(2)] }))),
    http.post(apiUrl('/rgpd/requests/1/process'), async () => { await new Promise<void>((ok) => { repondre = ok; }); panne = true; return HttpResponse.error(); })] });
  await userEvent.click((await screen.findAllByRole('button', { name: 'Traiter' }))[0]!);
  await userEvent.click(screen.getByRole('button', { name: 'Marquer comme traitée' }));
  await userEvent.click(screen.getByRole('button', { name: 'Annuler' }));
  await userEvent.click(screen.getAllByRole('button', { name: 'Traiter' })[1]!);
  await userEvent.type(within(screen.getByRole('dialog')).getByRole('textbox'), 'Note de B');
  act(() => { repondre(); });
  expect(await screen.findByText(/La liste n’a pas pu être relue/)).toHaveAttribute('role', 'alert');
  expect(screen.getByRole('dialog')).toHaveAccessibleDescription(/zz2@/);
  expect(within(screen.getByRole('dialog')).getByRole('textbox')).toHaveValue('Note de B');
  await userEvent.click(screen.getByRole('button', { name: 'Annuler' }));
  await userEvent.click(screen.getByRole('button', { name: 'Nouvelle demande' }));
  await userEvent.type(screen.getByLabelText('Adresse e-mail de la personne'), 'zz3@example.test');
  await userEvent.click(screen.getByRole('button', { name: 'Annuler' }));
  await userEvent.click(screen.getByRole('button', { name: 'Nouvelle demande' }));
  expect(screen.getByLabelText('Adresse e-mail de la personne')).toHaveValue('');
});

it.each([[502, true], [504, true], [520, true], [524, true], [500, false], [503, false], [525, false]])('code %i : réponse perdue = %s', async (status, perdue) => {
  server.use(getStatus('/zz', status));
  expect(reponsePerdue(await api.get('/zz').catch((e: unknown) => e))).toBe(perdue);
});

it('prospect : croix expliquée pendant l’envoi, correction et rattachement perdus', async () => {
  const fiche = '/prospects-apporteurs/p1';
  let repondre = (_r: Response) => {};
  let rattachee = false;
  const { router } = await renderScreen(<ProspectFichePage />, { path: '/prospects-apporteurs/$prospectId', url: fiche, handlers: [OWNER,
    http.get(apiUrl('/prospects-apporteurs/:id'), ({ params }) => (rattachee && params['id'] === 'p1' ? new HttpResponse(null, { status: 404 }) : HttpResponse.json({ data: { id: params['id'], url: 'u', nom: `ZZ ${String(params['id'])}`, telephone: null, vu_sur_sites: 1, oppositions: [], updated_at: null, sources: [] } }))),
    http.get(apiUrl('/prospects-apporteurs'), () => HttpResponse.json({ data: [{ id: 'p2', site_id: 's', url: 'u', nom: 'ZZ p2', telephone: null, code_postal: null, departement: null, region: null }], sites: [], page: 1, limite: 9, total: 1 })),
    http.put(apiUrl(fiche), PERDUE), http.post(apiUrl(`${fiche}/rattacher`), () => { rattachee = true; return HttpResponse.error(); }),
    http.post(apiUrl(`${fiche}/opposition`), () => new Promise<Response>((r) => { repondre = r; }))] });
  await userEvent.click(await screen.findByLabelText('Poser l’opposition sms'));
  await userEvent.click(screen.getByRole('button', { name: 'Confirmer l’opposition' }));
  await waitFor(() => { expect(screen.getByRole('button', { name: 'Annuler' })).toBeDisabled(); });
  await userEvent.click(screen.getByRole('button', { name: 'Fermer' }));
  expect(within(screen.getByRole('dialog')).getByRole('status')).toHaveTextContent('Enregistrement en cours');
  act(() => { repondre(HttpResponse.json({})); });
  await waitFor(() => { expect(screen.queryByRole('dialog')).toBeNull(); });
  await userEvent.type(screen.getByLabelText('Nom'), 'X');
  await userEvent.click(screen.getByRole('button', { name: 'Enregistrer la correction' }));
  expect(await screen.findByRole('alert')).toHaveTextContent('nous ne savons pas si c’est enregistré');
  await userEvent.type(screen.getByLabelText('Nom de l’autre fiche'), 'ZZ p2');
  await userEvent.click(await screen.findByRole('button', { name: /^ZZ p2/ }));
  await userEvent.click(screen.getByRole('button', { name: 'Rattacher' }));
  await waitFor(() => { expect(router.state.location.pathname).toBe('/prospects-apporteurs/p2'); });
  await screen.findByRole('heading', { name: 'ZZ p2' });
  expect(screen.queryByRole('alert')).toBeNull();
});

it.each([['réponse perdue', PERDUE, /nous ne savons pas si c’est fait.*Vérifiez/], ['refus', () => HttpResponse.json({ message: 'Passage refusé.', motif: 'la collecte réelle (COLLECTE_SITES_REEL_ENABLED) est fermée' }, { status: 409 }), /^Passage refusé : la collecte réelle est fermée\.$/]])('lancement réel, %s : phrase juste et simple', async (_nom, reponse, phrase) => {
  await renderScreen(<PassagesPage siteId="s1" reelOuvert />, { path: '/collecte/sites/x', handlers: [OWNER, getJson('/collecte/sites/s1/passages', { data: [] }), http.post(apiUrl('/collecte/sites/s1/passages'), reponse)] });
  await userEvent.click(await screen.findByRole('button', { name: 'Lancer maintenant' }));
  await userEvent.click(screen.getByRole('button', { name: 'Lancer le passage réel' }));
  expect((await screen.findByRole('alert')).textContent).toMatch(phrase);
});

it('passages : lancement perdu et liste non relue, les deux sont dits', async () => {
  let perdu = false;
  await renderScreen(<PassagesPage siteId="s1" reelOuvert />, { path: '/collecte/sites/x', handlers: [OWNER, http.get(apiUrl('/collecte/sites/s1/passages'), () => (perdu ? HttpResponse.error() : HttpResponse.json({ data: [] }))), http.post(apiUrl('/collecte/sites/s1/passages'), () => { perdu = true; return HttpResponse.error(); })] });
  await screen.findByText('Aucun passage');
  await userEvent.click(screen.getByRole('button', { name: 'Lancer maintenant' }));
  await userEvent.click(screen.getByRole('button', { name: 'Lancer le passage réel' }));
  expect(await screen.findByText(/un passage déjà lancé peut y manquer/)).toHaveAttribute('role', 'alert');
  expect(screen.getByText(/nous ne savons pas si c’est fait/)).toBeInTheDocument();
  perdu = false;
  await userEvent.click(screen.getByRole('button', { name: 'Relire les passages' }));
  await waitFor(() => { expect(screen.queryByText(/peut y manquer/)).toBeNull(); });
});

it('mon compte : la méthode « e-mail » du vrai serveur ouvre les appareils de confiance', async () => {
  await renderScreen(<ComptePage />, { path: '/compte', handlers: [getJson('/auth/me', { user: { id: 'compte-a' }, two_factor_method: 'email', roles: ['owner'], permissions: PERMISSIONS }), http.get(apiUrl('/auth/*'), () => HttpResponse.json({ data: [] }))] });
  expect(await screen.findByText(/vos appareils de confiance et vos codes de secours/)).toBeInTheDocument();
});

it('« Lancer en réel » : rien ne part sans confirmation ; Échap annule, un double clic ne lance qu’une fois', async () => {
  let lances = 0;
  const P = '/collecte/sites/s1/passages';
  await renderScreen(<SiteDetailPage />, { path: '/collecte/sites/$siteId', url: '/collecte/sites/s1', handlers: [OWNER, getJson(P, { data: [] }),
    getJson('/collecte/sites/s1', { data: { id: 's1', domaine: 'exemple.test', nom: null, statut: 'actif', plage_horaire: '09:00-19:00', reel_ouvert: true } }),
    http.post(apiUrl(P), () => { lances += 1; return HttpResponse.json({ data: { id: 'p1' } }); })] });
  const lancer = await screen.findByRole('button', { name: 'Lancer en réel' });
  await userEvent.click(lancer);
  expect(screen.getByRole('dialog', { name: 'Lancer un passage réel ?' })).toHaveAccessibleDescription(/vont vraiment être lues.*Personne n’est contacté/);
  await userEvent.keyboard('{Escape}');
  expect(screen.queryByRole('dialog')).toBeNull();
  expect(lancer).toHaveFocus();
  expect(lances).toBe(0);
  await userEvent.click(lancer);
  await userEvent.dblClick(screen.getByRole('button', { name: 'Lancer le passage réel' }));
  expect(await screen.findByText('Passage lancé.')).toBeInTheDocument();
  expect(lances).toBe(1);
});

it('Modal : la description est lue avec le titre ; sans description, rien n’est annoncé', () => {
  const { rerender } = render(<Modal open onClose={() => undefined} title="Titre" description="Sans retour arrière." />);
  expect(screen.getByRole('dialog', { name: 'Titre' })).toHaveAccessibleDescription('Sans retour arrière.');
  rerender(<Modal open onClose={() => undefined} title="Titre" />);
  expect(screen.getByRole('dialog')).not.toHaveAttribute('aria-describedby');
});

describe('arbre de routes réel : connexion complète, passage d’une fiche à l’autre', () => {
  let arbre: AnyRoute;
  beforeAll(async () => {
    Object.defineProperty(window.URL, 'createObjectURL', { writable: true, configurable: true, value: () => 'blob:bouchon-jsdom' });
    arbre = (await import('@/app/routeTree')).routeTree as AnyRoute;
  }, 60_000);

  const monter = async (url: string) => {
    const queryClient = createTestQueryClient();
    const router: AnyRouter = createRouter({ routeTree: arbre, history: createMemoryHistory({ initialEntries: [url] }), context: { queryClient }, defaultRemountDeps: remonterParFiche });
    await router.load();
    render(<QueryClientProvider client={queryClient}><RouterProvider router={router} /></QueryClientProvider>);
    return router;
  };

  /** Rattache A à B ; `repondre` libère la réponse retenue du serveur. */
  const rattacher = async (reponse: () => Response) => {
    let repondre = () => {};
    let fait = false;
    server.use(OWNER, http.get(apiUrl('/prospects-apporteurs/:id'), ({ params }) => (fait && params['id'] === 'a' ? new HttpResponse(null, { status: 404 }) : HttpResponse.json({ data: { id: params['id'], url: 'u', nom: `ZZ ${String(params['id'])}`, telephone: `+3319900000${params['id'] === 'a' ? 1 : 2}`, vu_sur_sites: 1, oppositions: [], updated_at: null, sources: [] } }))),
      http.get(apiUrl('/prospects-apporteurs'), () => HttpResponse.json({ data: [{ id: 'b', site_id: 's', url: 'u', nom: 'ZZ b', telephone: null, code_postal: null, departement: null, region: null }], sites: [], page: 1, limite: 9, total: 1 })),
      http.post(apiUrl('/prospects-apporteurs/a/rattacher'), async () => { await new Promise<void>((ok) => { repondre = ok; }); fait = true; return reponse(); }));
    const router = await monter('/prospects-apporteurs/a');
    for (const [champ, texte] of [['Nom', ' saisi sur A'], ['Téléphone', '9'], ['Nom de l’autre fiche', 'ZZ b']] as const) await userEvent.type(await screen.findByLabelText(champ), texte);
    await userEvent.click(await screen.findByRole('button', { name: /^ZZ b/ }));
    await userEvent.click(screen.getByRole('button', { name: 'Rattacher' }));
    await waitFor(() => { expect(screen.getByRole('button', { name: 'Rattacher' })).toBeDisabled(); });
    return { router, repondre: () => { act(() => { repondre(); }); } };
  };

  it.each([['réussi', () => HttpResponse.json({})], ['réponse perdue, puis 404', PERDUE]])('rattachement %s : la fiche B n’hérite d’aucune saisie de A, la cible est celle du clic', async (_nom, reponse) => {
    const { router, repondre } = await rattacher(reponse);
    await userEvent.type(screen.getByLabelText('Nom de l’autre fiche'), 'changé après');
    repondre();
    await waitFor(() => { expect(router.state.location.pathname).toBe('/prospects-apporteurs/b'); });
    await screen.findByRole('heading', { level: 1, name: 'ZZ b' });
    expect(screen.getByLabelText('Nom')).toHaveValue('ZZ b');
    expect(screen.getByLabelText('Téléphone')).toHaveValue('+33199000002');
    expect(screen.getByLabelText('Nom de l’autre fiche')).toHaveValue('');
    expect(screen.getByRole('button', { name: 'Enregistrer la correction' })).toBeDisabled();
  });

  it.each([['réussite', () => HttpResponse.json({})], ['404 après réponse perdue', PERDUE]])('%s tardive : qui a quitté la fiche n’y est pas ramené', async (_nom, reponse) => {
    const { router, repondre } = await rattacher(reponse);
    await act(() => router.navigate({ to: '/prospects-apporteurs/$prospectId', params: { prospectId: 'c' } }));
    await screen.findByRole('heading', { level: 1, name: 'ZZ c' });
    repondre();
    await new Promise((r) => { setTimeout(r, 200); });
    expect(router.state.location.pathname).toBe('/prospects-apporteurs/c');
  });

  it.each([
    ['application', 'totp', '/auth/2fa/verify', 'Vérifier', { code: '120127' }],
    ['e-mail', 'email', '/auth/code-email/verifier', 'Vérifier le code', { code: '120127', appareil_confiance: false }],
  ])('session perdue, mot de passe, code par %s (un refus d’abord) : retour à la page demandée', async (_nom, methode, chemin, bouton, corps) => {
    setLocation('http://localhost:3000/companies?page=2');
    server.use(getStatus('/companies', 401));
    await expect(api.get('/companies')).rejects.toBeTruthy();
    expect(navigations()).toEqual(['/login']);

    const recus: unknown[] = [];
    const pages: (string | null)[] = [];
    // Session perdue : « /auth/me » refuse jusqu'au mot de passe, sinon « /login » renvoie à l'accueil.
    let connecte = false;
    server.use(...ENTREPRISES, http.post(apiUrl('/auth/login'), () => { connecte = true; return HttpResponse.json({ user: { id: 'compte-a' }, requires_2fa: true }); }),
      http.get(apiUrl('/auth/me'), () => (connecte ? HttpResponse.json({ user: { id: 'compte-a', totp_enabled_at: methode === 'totp' ? '2026-12-01' : null }, two_factor_method: methode, roles: ['owner'], permissions: PERMISSIONS }) : new HttpResponse(null, { status: 401 }))),
      http.get(apiUrl('/companies'), ({ request }) => { pages.push(new URL(request.url).searchParams.get('page')); return HttpResponse.json({ data: [], meta: { total: 150, last_page: 2 } }); }),
      http.post(apiUrl(chemin), async ({ request }) => { recus.push(await request.json()); return recus.length === 1 ? HttpResponse.json({ message: 'x' }, { status: 422 }) : HttpResponse.json({ ok: true }); }));
    const router = await monter('/login');
    await userEvent.type(await screen.findByLabelText('Adresse e-mail'), 'demo@example.test');
    await userEvent.type(screen.getByLabelText('Mot de passe'), 'demo');
    await userEvent.click(screen.getByRole('button', { name: 'Se connecter' }));
    const code = await screen.findByLabelText('Code à 6 chiffres');
    expect(router.state.location.pathname).toBe('/2fa');
    await userEvent.type(code, '120127');
    await userEvent.click(screen.getByRole('button', { name: bouton }));
    await waitFor(() => { expect(recus).toHaveLength(1); });
    await waitFor(() => { expect(screen.getByRole('button', { name: bouton })).toBeEnabled(); });
    expect(router.state.location.pathname).toBe('/2fa');
    await userEvent.click(screen.getByRole('button', { name: bouton }));
    await waitFor(() => { expect(router.state.location.href).toBe('/companies?page=2'); });
    expect(await screen.findByRole('heading', { level: 1, name: 'Entreprises' })).toBeInTheDocument();
    await waitFor(() => { expect(new Set(pages)).toEqual(new Set(['2'])); });
    expect(recus).toEqual([corps, corps]);
  });
});

describe('fichiers : même lecture, même avertissement', () => {
  const ABIME = new File([new TextEncoder().encode('\uFEFFNom;E-mail\nLef'), new Uint8Array([0xff]), 'vre;zz@example.test\n'], 'abime.csv');

  it('import de contacts : caractère illisible annoncé, sans bloquer ; un fichier sain fait taire l’avertissement', async () => {
    await renderScreen(<ImportContacts open onClose={() => undefined} />, { path: '/console/contacts', handlers: [OWNER] });
    const champ = await screen.findByLabelText(/Fichier à importer/);
    await userEvent.upload(champ, ABIME);
    expect(await screen.findByRole('status')).toHaveTextContent('Certains caractères de ce fichier sont illisibles');
    expect(screen.getByRole('button', { name: 'Contrôler le fichier' })).toBeEnabled();
    // Choix annulé : le fichier abîmé reste, l'avertissement aussi.
    fireEvent.change(champ, { target: { files: [] } });
    expect(screen.getByRole('status')).toHaveTextContent('illisibles');
    await userEvent.upload(champ, new File(['Nom;E-mail\nLefèvre;zz@example.test\n'], 'sain.csv'));
    expect(await screen.findByText('sain.csv')).toBeInTheDocument();
    expect(screen.queryByText(/illisibles/)).toBeNull();
  });

  it('liste manuelle : Windows-1252 lu avec ses accents, fichier abîmé annoncé', async () => {
    const recus: string[] = [];
    await renderScreen(<ListeManuelleDetailPage />, { path: '/listes/$listeId', url: '/listes/7', landingRoutes: ['/companies'], handlers: [OWNER,
      getJson('/listes-manuelles/7', { data: { id: 7, nom: 'ZZ', description: null, organisations: 0, personnes: 0 } }), getJson('/listes-manuelles/7/membres', { data: [], meta: { total: 0 } }),
      http.post(apiUrl('/listes-manuelles/7/import'), async ({ request }) => { recus.push(((await request.json()) as { contenu: string }).contenu); return HttpResponse.json({ message: 'x' }, { status: 422 }); })] });
    const analyser = async (f: File) => { const n = recus.length; await userEvent.upload(await screen.findByLabelText('Fichier à importer'), f); await userEvent.click(screen.getByRole('button', { name: /Analyser/ })); await waitFor(() => { expect(recus).toHaveLength(n + 1); }); };
    await analyser(new File([new Uint8Array([0x5a, 0x6f, 0xe9])], 'excel.csv'));
    expect(recus).toEqual(['Zoé']);
    expect(screen.queryByText(/illisibles/)).toBeNull();
    await analyser(ABIME);
    expect(await screen.findByText(/illisibles/)).toHaveAttribute('role', 'status');
  });
});

describe('poste partagé : l’état des listes ne passe pas d’un compte à l’autre', () => {
  it('déconnexion : tout est vidé', async () => {
    const { router } = await renderScreen(<UserMenu />, { path: '/companies', landingRoutes: ['/login'], handlers: [OWNER, http.post(apiUrl('/auth/logout'), () => new HttpResponse(null, { status: 204 }))] });
    retenirListe('/media', { page: 3 });
    window.sessionStorage.setItem('axion-crm:derniere-page:crm', '/companies?q=zz');
    await userEvent.click(await screen.findByRole('button', { name: /Menu utilisateur/ }));
    await userEvent.click(await screen.findByText('Déconnexion'));
    await waitFor(() => { expect(router.state.location.pathname).toBe('/login'); });
    expect(rechercheDeLaListe('/media')).toEqual({});
    expect({ ...window.sessionStorage }).toEqual({});
  });

  it('session expirée : le même compte retrouve ses listes, un autre non (ni les filtres de la page demandée)', () => {
    const expirer = () => { noterCompte('compte-a'); retenirListe('/media', { page: 3 }); setLocation('http://localhost:3000/companies?q=zz&page=4'); memoriserArrivee(); };
    expirer();
    noterCompte('compte-a');
    expect(rechercheDeLaListe('/media')).toEqual({ page: 3 });
    expect(prendreRetour()).toEqual({ href: '/companies?q=zz&page=4' });
    expirer();
    noterCompte('compte-b');
    expect(rechercheDeLaListe('/media')).toEqual({});
    expect(prendreRetour()).toEqual({ href: '/companies' });
  });

  it('« Précédent » ne rend pas à un autre compte le nom cherché', async () => {
    noterCompte('compte-a');
    const { router } = await renderScreen(<ProspectsApporteursPage />, { path: '/prospects-apporteurs', landingRoutes: ['/login', '/prospects-apporteurs/$prospectId', '/prospects-apporteurs/a-verifier'],
      handlers: [OWNER, getJson('/prospects-apporteurs', { data: [], sites: [], page: 1, limite: 50, total: 0 })] });
    await userEvent.type(await screen.findByLabelText('Recherche'), 'Zztest');
    await waitFor(() => { expect(JSON.stringify(router.state.location.state)).toContain('Zztest'); });
    const quitterEtRevenir = async () => { await router.navigate({ to: '/login' }); await screen.findByTestId('landing'); (router.history as RouterHistory).back(); return screen.findByLabelText('Recherche'); };
    expect(await quitterEtRevenir()).toHaveValue('Zztest');
    await router.navigate({ to: '/login' });
    noterCompte('compte-b');
    act(() => { (router.history as RouterHistory).back(); });
    expect(await screen.findByLabelText('Recherche')).toHaveValue('');
  });
});

it('registre : pendant l’inscription, la croix et Échap disent pourquoi la fenêtre reste ouverte', async () => {
  let repondre = (_r: Response) => {};
  await renderScreen(<DesinscriptionsPage />, { path: '/envoi/desinscriptions', handlers: [OWNER, REGISTRE, http.post(apiUrl('/envoi/opposition'), () => new Promise<Response>((r) => { repondre = r; }))] });
  await userEvent.click(await screen.findByRole('button', { name: 'Ajouter au registre' }));
  const fenetre = within(await screen.findByRole('dialog'));
  await userEvent.type(fenetre.getByLabelText(/Adresse ou domaine/), 'refus@fictive.example.test');
  await userEvent.click(fenetre.getByRole('button', { name: 'Inscrire' }));
  await waitFor(() => { expect(fenetre.getByRole('button', { name: 'Annuler' })).toBeDisabled(); });
  expect(fenetre.queryByRole('status')).toBeNull();
  await userEvent.click(fenetre.getByRole('button', { name: 'Fermer' }));
  expect(await fenetre.findByRole('status')).toHaveTextContent('Inscription en cours : cette fenêtre reste ouverte jusqu’à la réponse du serveur');
  act(() => { repondre(HttpResponse.json({ message: 'Server Error' }, { status: 500 })); });
  expect(await fenetre.findByRole('alert')).toHaveTextContent('L’inscription a échoué');
  expect(fenetre.queryByRole('status')).toBeNull();
  await userEvent.click(fenetre.getByRole('button', { name: 'Fermer' }));
  expect(screen.queryByRole('dialog')).toBeNull();
});

it('« Importer une liste de refus » : visible quand les droits sont illisibles, le refus du serveur est dit', async () => {
  await renderScreen(<DesinscriptionsPage />, { path: '/envoi/desinscriptions', handlers: [ILLISIBLES, REGISTRE, http.post(apiUrl('/envoi/opposition/import'), () => HttpResponse.json({ message: 'This action is unauthorized.' }, { status: 403 }))] });
  await userEvent.click(await screen.findByRole('button', { name: 'Importer une liste de refus' }));
  const liste = new File(['zz@fictive.example.test\n'], 'refus.csv');
  await userEvent.upload(screen.getByLabelText(/Fichier de la liste/), liste);
  await userEvent.click(await screen.findByRole('button', { name: 'Simuler l’import' }));
  expect(await screen.findByRole('alert')).toHaveTextContent('Vous n’avez pas les droits pour cette action.');
});

it('liste de refus : UTF-16 lu, caractère illisible annoncé, réponse perdue sans rien affirmer', async () => {
  const recus: { etape: string; contenu: string }[] = [];
  let repondre = () => {};
  await renderScreen(<DesinscriptionsPage />, { path: '/envoi/desinscriptions', handlers: [OWNER, REGISTRE, http.post(apiUrl('/envoi/opposition/import'), async ({ request }) => {
    recus.push((await request.json()) as { etape: string; contenu: string });
    if (recus.length > 1) await new Promise<void>((ok) => { repondre = ok; });
    return recus.length === 1 ? HttpResponse.json({ etape: 'simulation', valides: 1, deja_presentes: 0, refusees: [], jeton: 'j' }) : HttpResponse.error();
  })] });
  await userEvent.click(await screen.findByRole('button', { name: 'Importer une liste de refus' }));
  const champ = screen.getByLabelText(/Fichier de la liste/);
  await userEvent.upload(champ, new File([new Uint8Array([0xef, 0xbb, 0xbf, 0x61, 0xff])], 'abime.csv'));
  expect(await screen.findByText(/illisibles/)).toHaveAttribute('role', 'status');
  const texte = 'zz@fictive.example.test';
  await userEvent.upload(champ, new File([new Uint8Array([0xff, 0xfe, ...[...texte].flatMap((c) => [c.charCodeAt(0), 0])])], 'excel.txt'));
  await waitFor(() => { expect(screen.queryByText(/illisibles/)).toBeNull(); });
  await userEvent.click(await screen.findByRole('button', { name: 'Simuler l’import' }));
  await userEvent.click(await screen.findByRole('button', { name: 'Confirmer l’import' }));
  for (const nom of ['Fermer', 'Annuler']) await userEvent.click(screen.getByRole('button', { name: nom }));
  expect(await screen.findByText(/Inscription en cours : cette fenêtre reste ouverte/)).toHaveAttribute('role', 'status');
  await waitFor(() => { expect(recus).toHaveLength(2); });
  act(() => { repondre(); });
  expect(await screen.findByRole('alert')).toHaveTextContent('nous ne savons pas si la liste est inscrite');
  expect(recus.map((c) => c.contenu)).toEqual([texte, texte]);
});
it('registre : inscription et relecture perdues, rien n’est affirmé', async () => {
  let perdu = false;
  await renderScreen(<DesinscriptionsPage />, { path: '/envoi/desinscriptions', handlers: [OWNER, http.get(apiUrl('/envoi/opposition'), () => (perdu ? HttpResponse.error() : undefined)), REGISTRE, http.post(apiUrl('/envoi/opposition'), () => { perdu = true; return HttpResponse.error(); })] });
  await screen.findByText('Rien à afficher pour le moment');
  await userEvent.click(await screen.findByRole('button', { name: 'Ajouter au registre' }));
  await userEvent.type(screen.getByLabelText(/Adresse ou domaine à inscrire/), 'refus@fictive.example.test');
  await userEvent.click(screen.getByRole('button', { name: 'Inscrire' }));
  expect(await screen.findByText(/nous ne savons pas si l’opposition est inscrite/)).toHaveAttribute('role', 'alert');
  expect(await screen.findByText(/Le registre n’a pas pu être relu/)).toBeInTheDocument();
});
