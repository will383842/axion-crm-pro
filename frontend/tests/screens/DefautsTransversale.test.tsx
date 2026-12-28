/**
 * Défauts de la recette transversale (V4-24, `docs/recettes/RECETTE-TRANSVERSALE.md`). Côté serveur :
 * `backend/tests/Feature/DefautsTransversaleTest.php`. Données fictives.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { HttpHandler } from 'msw';

import { UserMenu } from '@/components/layout/UserMenu';
import { filtrerPages } from '@/components/layout/recherchePages';
import { Avatar, Tabs } from '@/components/ui';
import { CompanyDetailPage } from '@/features/companies/CompanyDetailPage';
import { AjoutRapideContact } from '@/features/contacts/ajout-rapide/AjoutRapideContact';
import { NoteFiche } from '@/features/crm-console/fiche/NoteFiche';
import { PersonTimelinePage } from '@/features/crm-console/PersonTimelinePage';
import { ScraperRunsPage } from '@/features/scraping/ScraperRunsPage';
import { UsersPage } from '@/features/users/UsersPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse } from '../msw/handlers';

const toasts = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn(), warning: vi.fn() }));
vi.mock('sonner', () => ({ toast: toasts }));
beforeEach(() => { vi.clearAllMocks(); });
afterEach(() => { vi.restoreAllMocks(); });

const MOI = getJson('/auth/me', { user: { id: 'u-moi', name: 'Moi' }, roles: ['owner'], permissions: ['companies.view', 'companies.update', 'companies.delete', 'users.manage', 'contacts.view_pii'] });
const CONFLIT = () => HttpResponse.json({ error: 'version_conflict', message: 'x' }, { status: 409 });
const MODIFIEE = /Cette fiche a été modifiée par quelqu’un d’autre/;

describe('t1 — Utilisateurs dit le vrai rôle et la vraie double authentification', () => {
  it('forme du serveur : rôles et `two_factor_enabled` ; sans rôle, jamais « Lecteur »', async () => {
    // La colonne « 2FA » n'existe que sur une fenêtre large.
    vi.spyOn(window, 'matchMedia').mockReturnValue({ matches: true, addEventListener: vi.fn(), removeEventListener: vi.fn() } as unknown as MediaQueryList);
    await renderScreen(<UsersPage />, { path: '/users', handlers: [MOI, getJson('/users', { data: [
      { id: 'u-a', name: 'Ada', email: 'ada@example.test', roles: ['admin'], two_factor_enabled: true },
      { id: 'u-b', name: 'Bob', email: 'bob@example.test', roles: [], two_factor_enabled: false },
    ] })] });
    expect(await screen.findByLabelText('Rôle de Ada')).toHaveValue('admin');
    expect(screen.getByLabelText('Rôle de Bob')).toHaveValue('');
    expect(screen.getByText('Administrateur', { ignore: 'option' })).toBeInTheDocument();
    expect(screen.getAllByText('Activé')).toHaveLength(1);
    expect(screen.getAllByText('Non activé')).toHaveLength(1);
  });
});

const CLE = 'a'.repeat(64);
const NEUVE = 'b'.repeat(64);
const fiche = (plus: object = {}) => ({
  person_key: CLE, data: [], universes: { business: { accessible: true, exists: true }, vivier: { accessible: false, exists: false } },
  subjects: [{ universe: 'business', type: 'contact', id: 7, first_name: 'Alice', last_name: 'Durandal', email: 'alice@example.test' }],
  fiche: {
    contact_id: 7, version: '"v1"', first_name: 'Alice', last_name: 'Durandal', email: 'alice@example.test', fonction: 'Acheteuse', organisation: 'ZZ',
    etape: 'nouveau', provenance: 'site', retire_le: null, droit_ecrire: { verdict: 'prudence', raison: 'x' }, envois: [], rappel_le: null, rappel_note: null, ...plus,
  },
});
const ouvrirPersonne = (handlers: HttpHandler[]) =>
  renderScreen(<PersonTimelinePage />, { path: '/console/personnes/$personKey', url: `/console/personnes/${CLE}`, consoleFeatures: 'open', handlers: [MOI, ...handlers] });

describe('t3 — deux personnes modifient la même fiche', () => {
  it('personne : la version lue à l’OUVERTURE part ; au 409 la saisie reste, puis « Recharger » relit', async () => {
    const user = userEvent.setup();
    const versions: (string | null)[] = [];
    let servie = fiche();
    const { queryClient } = await ouvrirPersonne([
      http.get(apiUrl(`/crm/persons/${CLE}/timeline`), () => HttpResponse.json(servie)),
      http.patch(apiUrl('/crm/contacts/7'), ({ request }) => {
        versions.push(request.headers.get('If-Match'));
        return versions.length === 1 ? CONFLIT() : HttpResponse.json({ data: { person_key: CLE } });
      }),
    ]);
    await user.click(await screen.findByRole('button', { name: 'Modifier' }));
    // Une relecture pendant la saisie ne doit pas rajeunir la version : la saisie, elle, date d'avant.
    servie = fiche({ version: '"v2"', fonction: 'Directrice' });
    await queryClient.invalidateQueries({ queryKey: ['crm'] });
    await screen.findByText('Directrice');
    const fenetre = screen.getByRole('dialog');
    await user.clear(within(fenetre).getByLabelText('Prénom'));
    await user.type(within(fenetre).getByLabelText('Prénom'), 'Alicia');
    await user.click(within(fenetre).getByRole('button', { name: 'Enregistrer' }));

    expect(await within(fenetre).findByText(MODIFIEE)).toBeInTheDocument();
    expect(versions).toEqual(['"v1"']);
    expect(within(fenetre).getByLabelText('Prénom')).toHaveValue('Alicia');
    expect(toasts.success).not.toHaveBeenCalled();

    await user.click(within(fenetre).getByRole('button', { name: 'Recharger la fiche' }));
    await waitFor(() => expect(within(fenetre).getByLabelText('Fonction')).toHaveValue('Directrice'));
    expect(within(fenetre).queryByText(MODIFIEE)).not.toBeInTheDocument();
    await user.click(within(fenetre).getByRole('button', { name: 'Enregistrer' }));
    await waitFor(() => expect(versions).toEqual(['"v1"', '"v2"']));
  });

  it('entreprise : même règle pour « Type et étape »', async () => {
    const user = userEvent.setup();
    const versions: (string | null)[] = [];
    let servie = { ...ENTREPRISE, version: '"v1"' };
    const { queryClient } = await ouvrirEntreprise([
      http.get(apiUrl('/companies/42'), () => HttpResponse.json(servie)),
      http.put(apiUrl('/companies/42/relation'), ({ request }) => { versions.push(request.headers.get('If-Match')); return CONFLIT(); }),
    ]);
    await user.selectOptions(await screen.findByLabelText('Étape'), 'opportunite');
    servie = { ...servie, version: '"v2"', lifecycle_stage: 'client' };
    await queryClient.invalidateQueries({ queryKey: ['company'] });
    expect(screen.getByLabelText('Étape')).toHaveValue('opportunite');
    await user.click(screen.getByRole('button', { name: 'Enregistrer' }));
    expect(await screen.findByText(MODIFIEE)).toBeInTheDocument();
    expect(versions).toEqual(['"v1"']);
    expect(screen.getByLabelText('Étape')).toHaveValue('opportunite');
    await user.click(screen.getByRole('button', { name: 'Recharger la fiche' }));
    await waitFor(() => expect(screen.getByLabelText('Étape')).toHaveValue('client'));
  });
});

const ENTREPRISE = {
  id: 42, siren: '900000842', denomination: 'ZZ FICTIVE', relation_type: 'prospect', lifecycle_stage: 'nouveau', created_at: '2026-01-02T00:00:00Z',
  contacts: [{ id: 7, first_name: 'Alice', last_name: 'Durandal', person_key: CLE }],
};
const ouvrirEntreprise = (handlers: HttpHandler[] = []) =>
  renderScreen(<CompanyDetailPage />, {
    path: '/companies/$companyId', url: '/companies/42', consoleFeatures: 'open',
    landingRoutes: [{ path: '/companies' }, { path: '/affaires' }, { path: '/console/personnes/$personKey' }], handlers: [MOI, ...handlers, getJson('/companies/42', ENTREPRISE)],
  });

describe('fiche entreprise', () => {
  it('t2 : « Créer une affaire » envoie l’affaire, une seule fois au double clic', async () => {
    const user = userEvent.setup();
    const recus: unknown[] = [];
    await ouvrirEntreprise([http.post(apiUrl('/crm/affaires'), async ({ request }) => { recus.push(await request.json()); return HttpResponse.json({ id: '1' }, { status: 201 }); })]);
    await user.click(await screen.findByRole('button', { name: 'Créer une affaire' }));
    const fenetre = await screen.findByRole('dialog');
    await user.type(within(fenetre).getByLabelText('Intitulé'), 'Site vitrine');
    await user.type(within(fenetre).getByLabelText('Montant estimé (€)'), '1500');
    await user.dblClick(within(fenetre).getByRole('button', { name: 'Créer l’affaire' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    expect(recus).toEqual([{ entreprise_id: 42, titre: 'Site vitrine', montant: 1500, chance: null, signature_prevue: null }]);
    expect(screen.getByRole('link', { name: 'Voir les affaires' })).toHaveAttribute('href', '/affaires');
  });

  it('t2 : un refus garde la saisie et dit pourquoi', async () => {
    const user = userEvent.setup();
    await ouvrirEntreprise([http.post(apiUrl('/crm/affaires'), () => HttpResponse.json({ message: 'Le champ montant est trop grand.' }, { status: 422 }))]);
    await user.click(await screen.findByRole('button', { name: 'Créer une affaire' }));
    const fenetre = await screen.findByRole('dialog');
    await user.type(within(fenetre).getByLabelText('Intitulé'), 'Site vitrine');
    await user.click(within(fenetre).getByRole('button', { name: 'Créer l’affaire' }));
    expect(await within(fenetre).findByRole('alert')).toHaveTextContent('Le champ montant est trop grand.');
    expect(within(fenetre).getByLabelText('Intitulé')).toHaveValue('Site vitrine');
  });

  it('t7, t9, t19 : aucun bouton mort, un lien vers la personne, une date qui dit ce qu’elle est', async () => {
    await ouvrirEntreprise();
    expect(await screen.findByRole('link', { name: 'Alice Durandal' })).toHaveAttribute('href', `/console/personnes/${CLE}`);
    expect(screen.queryByRole('button', { name: /vCard|obsolète/ })).not.toBeInTheDocument();
    expect(screen.queryByText('Date création')).not.toBeInTheDocument();
    expect(screen.getByText('Ajoutée au CRM le')).toBeInTheDocument();
  });
});

describe('autres défauts', () => {
  it('t4 : déconnexion en panne : on reste, et c’est dit', async () => {
    const user = userEvent.setup();
    const { router } = await renderScreen(<UserMenu />, { path: '/', landingRoutes: [{ path: '/login' }], handlers: [MOI, http.post(apiUrl('/auth/logout'), () => HttpResponse.json({}, { status: 500 }))] });
    await user.click(await screen.findByRole('button', { name: /Menu utilisateur/ }));
    await user.click(screen.getByRole('menuitem', { name: 'Déconnexion' }));
    await waitFor(() => expect(toasts.error).toHaveBeenCalledWith(expect.stringContaining('toujours connecté')));
    expect(router.state.location.pathname).toBe('/');
  });

  it('t8 : changer l’e-mail suit la personne à sa nouvelle adresse', async () => {
    const user = userEvent.setup();
    const { router } = await ouvrirPersonne([
      getJson(`/crm/persons/${CLE}/timeline`, fiche()), getJson(`/crm/persons/${NEUVE}/timeline`, fiche()),
      http.patch(apiUrl('/crm/contacts/7'), () => HttpResponse.json({ data: { person_key: NEUVE } })),
    ]);
    await user.click(await screen.findByRole('button', { name: 'Modifier' }));
    await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Enregistrer' }));
    await waitFor(() => expect(router.state.location.pathname).toBe(`/console/personnes/${NEUVE}`));
  });

  it('t10 : le pluriel trouve la page', () => {
    const page = { id: '/a', libelle: 'Aller à À traiter', to: '/a', section: 'x', motsCles: ['doublon'], frequente: false };
    expect(filtrerPages([page], 'Doublons')).toEqual([page]);
    expect(filtrerPages([page], 'zzs')).toEqual([]);
  });

  it('t12 : un double clic sur « Enregistrer » d’une note : un envoi, un message', async () => {
    const user = userEvent.setup();
    let envois = 0;
    await renderScreen(<NoteFiche personKey={CLE} />, { path: '/', handlers: [MOI, http.post(apiUrl(`/crm/persons/${CLE}/notes`), () => { envois += 1; return HttpResponse.json({}, { status: 201 }); })] });
    await user.click(await screen.findByRole('button', { name: 'Ajouter une note' }));
    await user.type(screen.getByLabelText('Note'), 'Bonjour');
    const bouton = screen.getByRole('button', { name: 'Enregistrer' });
    // Deux clics dans le même tour, avant que React ne grise le bouton.
    bouton.click(); bouton.click();
    await waitFor(() => expect(toasts.success).toHaveBeenCalled());
    expect([envois, toasts.success.mock.calls.length]).toEqual([1, 1]);
  });

  it('t13 : contact sans organisation : dit avant l’envoi', async () => {
    const user = userEvent.setup();
    await renderScreen(<AjoutRapideContact open onClose={() => undefined} />, { path: '/', handlers: [MOI] });
    await user.click(await screen.findByRole('button', { name: 'Ajouter ce contact' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('L’organisation est obligatoire');
  });

  it('t16 : un nom qui commence par un emoji garde son emoji', () => {
    render(<Avatar name="🎄 Noël" />);
    expect(screen.getByLabelText('🎄 Noël')).toHaveTextContent('🎄N');
  });

  it('t17 : au clavier, « Actions » ouvre son menu, et le nom du passage ouvre le détail', async () => {
    const user = userEvent.setup();
    const passage = { id: 1, source: 'evenements-exemple', status: 'success', started_at: null, finished_at: '2026-01-15T08:00:00Z', created_at: null };
    await renderScreen(<ScraperRunsPage />, { path: '/collecte/passages', handlers: [MOI, getJson('/scraper-runs', { data: [passage], meta: { total: 1 } })] });
    (await screen.findByRole('button', { name: 'Actions' })).focus();
    await user.keyboard('{Enter}');
    expect(screen.getByRole('menu')).toBeInTheDocument();
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    const nom = screen.getByRole('button', { name: 'evenements-exemple' });
    expect(nom.parentElement?.closest('[role="button"], button')).toBeNull();
    nom.focus();
    await user.keyboard('{Enter}');
    expect(await screen.findByRole('dialog')).toBeInTheDocument();
  });

  it('t18 : les flèches changent d’onglet', async () => {
    const user = userEvent.setup();
    const choisir = vi.fn();
    render(<Tabs items={[{ id: 'a', label: 'A' }, { id: 'b', label: 'B' }]} value="a" onChange={choisir} />);
    screen.getByRole('tab', { name: 'A' }).focus();
    await user.keyboard('{ArrowRight}');
    expect(choisir).toHaveBeenLastCalledWith('b');
    expect(screen.getByRole('tab', { name: 'B' })).toHaveFocus();
    await user.keyboard('{ArrowRight}');
    expect(choisir).toHaveBeenLastCalledWith('a');
  });
});
