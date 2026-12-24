/** Recette, suites 4 : plafond de sélection, réponses perdues, confirmation, connexion complète, encodage, poste partagé. Données FICTIVES (dépôt public). */
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { QueryClientProvider } from '@tanstack/react-query';
import { RouterProvider, createMemoryHistory, createRouter, type AnyRoute, type AnyRouter, type RouterHistory } from '@tanstack/react-router';

const notes = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }));
vi.mock('sonner', () => ({ toast: notes, Toaster: () => null }));

import { UserMenu } from '@/components/layout/UserMenu';
import { Modal } from '@/components/ui';
import { SiteDetailPage } from '@/features/collecte/sites/SiteDetailPage';
import { CompaniesListPage } from '@/features/companies/CompaniesListPage';
import { ImportContacts } from '@/features/contacts/import/ImportContacts';
import { DesinscriptionsPage } from '@/features/envoi/conformite/DesinscriptionsPage';
import { ListeManuelleDetailPage } from '@/features/listes/ListeManuelleDetailPage';
import { ProspectFichePage } from '@/features/prospects-apporteurs/ProspectFichePage';
import { ProspectsApporteursPage } from '@/features/prospects-apporteurs/ProspectsApporteursPage';
import { EffacementsDemandesPage } from '@/features/rgpd/EffacementsDemandesPage';
import { noterCompte, oublierListes, rechercheDeLaListe, retenirListe } from '@/hooks/useEtatListe';
import { api } from '@/lib/api';
import { memoriserArrivee, prendreRetour } from '@/lib/arrivee-console';
import { navigations, setLocation } from '../helpers/location';
import { createTestQueryClient, renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, getStatus, http, HttpResponse, postJson } from '../msw/handlers';
import { server } from '../msw/server';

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
  });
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

describe('connexion complète, arbre de routes réel', () => {
  let arbre: AnyRoute;
  beforeAll(async () => {
    Object.defineProperty(window.URL, 'createObjectURL', { writable: true, configurable: true, value: () => 'blob:bouchon-jsdom' });
    arbre = (await import('@/app/routeTree')).routeTree as AnyRoute;
  }, 60_000);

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
    server.use(...ENTREPRISES, postJson('/auth/login', { user: { id: 'compte-a' }, requires_2fa: true }),
      getJson('/auth/me', { user: { id: 'compte-a', totp_enabled_at: methode === 'totp' ? '2026-12-01' : null }, two_factor_method: methode, roles: ['owner'], permissions: PERMISSIONS }),
      http.get(apiUrl('/companies'), ({ request }) => { pages.push(new URL(request.url).searchParams.get('page')); return HttpResponse.json({ data: [], meta: { total: 150, last_page: 2 } }); }),
      http.post(apiUrl(chemin), async ({ request }) => { recus.push(await request.json()); return recus.length === 1 ? HttpResponse.json({ message: 'x' }, { status: 422 }) : HttpResponse.json({ ok: true }); }));
    const queryClient = createTestQueryClient();
    const router: AnyRouter = createRouter({ routeTree: arbre, history: createMemoryHistory({ initialEntries: ['/login'] }), context: { queryClient } });
    await router.load();
    render(<QueryClientProvider client={queryClient}><RouterProvider router={router} /></QueryClientProvider>);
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
  Object.defineProperty(liste, 'text', { value: () => Promise.resolve('zz@fictive.example.test\n') });
  await userEvent.upload(screen.getByLabelText(/Fichier de la liste/), liste);
  await userEvent.click(await screen.findByRole('button', { name: 'Simuler l’import' }));
  expect(await screen.findByRole('alert')).toHaveTextContent('Vous n’avez pas les droits pour cette action.');
});
