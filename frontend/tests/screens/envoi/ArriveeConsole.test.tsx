/**
 * V2-36f — arrivée depuis le bouton de la console du site (`?public=apporteurs&origine=console`) : adresse nettoyée, public choisi,
 * connexion puis retour, réseau fermé, 5 états. Arbre de routes RÉEL. Données fictives.
 */
import { beforeAll, beforeEach, describe, expect, it } from 'vitest';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { QueryClientProvider } from '@tanstack/react-query';
import { RouterProvider, createMemoryHistory, createRouter, type AnyRoute, type AnyRouter } from '@tanstack/react-router';
import { delay, http, HttpResponse, type HttpHandler } from 'msw';
import { CodeEmailPage } from '@/features/auth/CodeEmailPage';
import { LoginPage } from '@/features/auth/LoginPage';
import { api } from '@/lib/api';
import { adresseANettoyer, memoriserArrivee, prendreRetour, rechercheNettoyee } from '@/lib/arrivee-console';
import { demoDb } from '@/demo/base';
import { handlers as creation } from '@/demo/handlers/envoi/creation.handlers';
import { handlers as reseau } from '@/demo/handlers/crm/reseau-segments.handlers';
import { navigations, setLocation } from '../../helpers/location';
import { createTestQueryClient, renderScreen } from '../../helpers/renderScreen';
import { FEATURES_LES_DEUX_PRODUITS, apiUrl, getJson, getStatus, handlersEnvoi, postJson } from '../../msw/handlers';
import { server } from '../../msw/server';

const PAGE = '/envoi/campagnes/nouvelle';
const ARRIVEE = `${PAGE}?public=apporteurs&origine=console`;
const APERCU = apiUrl('/crm/reseau-segments/apercu');
const CLE = 'axion-crm:arrivee-console';

let arbre: AnyRoute;
beforeAll(async () => {
  // `maplibre-gl` appelle `URL.createObjectURL` au chargement : lacune de jsdom.
  Object.defineProperty(window.URL, 'createObjectURL', { writable: true, configurable: true, value: () => 'blob:bouchon-jsdom' });
  arbre = (await import('@/app/routeTree')).routeTree as AnyRoute;
}, 30_000);

beforeEach(() => {
  window.sessionStorage.clear();
  demoDb.reinitialiser();
});

async function ouvrir(url: string, plus: HttpHandler[] = []): Promise<AnyRouter> {
  server.use(...plus, getJson('/config/features', FEATURES_LES_DEUX_PRODUITS), ...handlersEnvoi(), ...creation, ...reseau);
  const queryClient = createTestQueryClient();
  const router: AnyRouter = createRouter({ routeTree: arbre, history: createMemoryHistory({ initialEntries: [url] }), context: { queryClient } });
  await router.load();
  render(<QueryClientProvider client={queryClient}><RouterProvider router={router} /></QueryClientProvider>);
  return router;
}

const puce = (name: string) => screen.findByRole('button', { name });
const apercu = (rep: (criteres: Record<string, unknown>) => { compte: number }) =>
  http.post(APERCU, async ({ request }) => {
    const { criteres } = (await request.json()) as { criteres: Record<string, unknown> };
    return HttpResponse.json({ data: { ...rep(criteres), avertissement: null, flux: 'reseau' } });
  });

describe('arrivée depuis la console', () => {
  it('« Tous les apporteurs » est déjà choisi, les critères sont libres, et rien n’est enregistré à l’ouverture', async () => {
    const ecritures: string[] = [];
    const noter = ({ request }: { request: Request }) => { if (request.method !== 'GET') ecritures.push(new URL(request.url).pathname); };
    server.events.on('request:start', noter);
    const corps: unknown[] = [];
    const router = await ouvrir(ARRIVEE, [apercu((c) => { corps.push(c); return { compte: 'departement' in c ? 3 : 24 }; })]);
    expect(await puce('Tous les apporteurs')).toHaveAttribute('aria-pressed', 'true');
    await waitFor(() => { expect(screen.getByTestId('compte-apporteurs')).toHaveTextContent('24 apporteur(s)'); });
    // Plus long que l'enregistrement automatique (600 ms).
    await new Promise((r) => { setTimeout(r, 800); });
    server.events.removeListener('request:start', noter);
    expect([...new Set(ecritures)]).toEqual(['/api/v1/crm/reseau-segments/apercu']);
    expect(demoDb.zone('creation', 'brouillons').compter()).toBe(0);
    expect(router.state.location.href).toBe(ARRIVEE);

    const user = userEvent.setup();
    await user.click(await puce('+ Ajouter un critère apporteur'));
    await user.selectOptions(await screen.findByRole('combobox', { name: 'Ajouter un critère' }), 'departement');
    await user.type(await screen.findByRole('textbox', { name: /Département/ }), '38');
    await waitFor(() => { expect(screen.getByTestId('compte-apporteurs')).toHaveTextContent('3 apporteur(s)'); });
    expect(corps).toContainEqual({ departement: ['38'] });
    expect(await puce('Tous les apporteurs')).toHaveAttribute('aria-pressed', 'true');
  });

  it('paramètre inconnu ou personnel : ignoré, et retiré de l’adresse', async () => {
    const router = await ouvrir(`${ARRIVEE}&nom=Dupont&apporteur_id=42&montant=1500&etiquette=salon-artisans-2026&brouillon=jean-dupont`);
    expect(await puce('Tous les apporteurs')).toHaveAttribute('aria-pressed', 'true');
    expect(router.state.location.href).toBe(ARRIVEE);
    // Remplacée, pas empilée : « Précédent » ne ramène pas à l'adresse d'origine.
    expect((router.history as { length: number }).length).toBe(1);
    expect(screen.queryByDisplayValue(/Dupont|salon/)).not.toBeInTheDocument();
    expect(JSON.stringify({ ...window.sessionStorage })).not.toContain('Dupont');
  });

  it('public ou origine inconnus : page ordinaire ; les liens existants du CRM gardent leurs paramètres', async () => {
    const router = await ouvrir(`${PAGE}?public=dirigeants&origine=ailleurs&nom=Dupont`);
    expect(await puce('Une partie de mes contacts')).toHaveAttribute('aria-pressed', 'true');
    expect(router.state.location.href).toBe(PAGE);
    expect(adresseANettoyer({ etiquette: 'x', entreprise: '12' })).toBeNull();
    expect(adresseANettoyer({ public: 'apporteurs', origine: 'console', brouillon: 'bro-0001' })).toBeNull();
    expect(rechercheNettoyee({ public: ['apporteurs', 'x'], origine: 'console' })).toEqual({ origine: 'console' });
  });

  it.each([503, 404])('réseau fermé (%i) : message clair, ni code ni formulaire', async (statut) => {
    await ouvrir(ARRIVEE, [http.post(APERCU, () => HttpResponse.json({ message: 'Service Unavailable' }, { status: statut }))]);
    expect(await screen.findByText('Le réseau d’apporteurs n’est pas encore ouvert')).toBeVisible();
    expect(screen.getByRole('button', { name: 'Vérifier de nouveau' })).toBeVisible();
    expect(screen.queryByText(new RegExp(`Unavailable|${statut}`))).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Valider/ })).not.toBeInTheDocument();
  });

  it('aucun indicateur reçu : dit clairement, la campagne reste possible', async () => {
    await ouvrir(ARRIVEE, [apercu((c) => ({ compte: 'cooptations' in c ? 0 : 24 }))]);
    expect(await screen.findByText(/Aucun indicateur n’est encore reçu/)).toBeVisible();
    expect(await puce('Tous les apporteurs')).toHaveAttribute('aria-pressed', 'true');
  });

  it('vide : aucun apporteur au contrat', async () => {
    await ouvrir(ARRIVEE, [apercu(() => ({ compte: 0 }))]);
    expect(await screen.findByText(/Aucun apporteur au contrat n’est encore connu/)).toBeVisible();
    expect(screen.queryByText(/Aucun indicateur/)).not.toBeInTheDocument();
  });

  it('chargement, panne, puis « Réessayer »', async () => {
    let panne = true;
    await ouvrir(ARRIVEE, [http.post(APERCU, async () => { await delay(60); return panne ? HttpResponse.json({ message: 'Server Error' }, { status: 500 }) : undefined; })]);
    expect(await screen.findByRole('status', { name: 'Chargement en cours' })).toBeInTheDocument();
    expect(await screen.findByRole('alert')).not.toHaveTextContent('Server Error');
    panne = false;
    await userEvent.click(screen.getByRole('button', { name: /Réessayer/ }));
    expect(await puce('Tous les apporteurs')).toHaveAttribute('aria-pressed', 'true');
  });

  it('droits insuffisants (403) : un refus, sans formulaire', async () => {
    await ouvrir(ARRIVEE, [http.post(APERCU, () => HttpResponse.json({ message: 'This action is unauthorized.' }, { status: 403 }))]);
    expect(await screen.findByRole('alert')).toHaveTextContent(/droit|rôle|refus/i);
    expect(screen.queryByRole('button', { name: 'Tous les apporteurs' })).not.toBeInTheDocument();
  });
});

describe('connexion puis retour à la page d’arrivée', () => {
  const RETOUR = { to: PAGE, search: { public: 'apporteurs', origine: 'console' } };
  const connexion = { path: '/login', outsideLayout: true, landingRoutes: ['/', '/2fa', PAGE] };

  async function seConnecter(): Promise<void> {
    const user = userEvent.setup();
    await user.type(screen.getByLabelText('Adresse e-mail'), 'demo@example.test');
    await user.type(screen.getByLabelText('Mot de passe'), 'demo');
    await user.click(screen.getByRole('button', { name: 'Se connecter' }));
  }

  it('non connecté (401) : l’adresse NETTOYÉE est retenue, puis la connexion y ramène, une seule fois', async () => {
    setLocation(`http://localhost:3000${ARRIVEE}&nom=Dupont&montant=1500`);
    server.use(getStatus('/auth/me', 401));
    await expect(api.get('/auth/me')).rejects.toBeTruthy();
    expect(navigations()).toEqual(['/login']);
    expect(window.sessionStorage.getItem(CLE)).not.toMatch(/Dupont|1500/);

    const vue = await renderScreen(<LoginPage />, { ...connexion, handlers: [postJson('/auth/login', { requires_2fa: false })] });
    await seConnecter();
    await waitFor(() => { expect(vue.router.state.location.href).toBe(ARRIVEE); });
    expect(prendreRetour()).toEqual({ to: '/' });
  });

  it('avec un second facteur : le retour attend le code', async () => {
    setLocation(`http://localhost:3000${ARRIVEE}`);
    memoriserArrivee();
    const vue = await renderScreen(<LoginPage />, { ...connexion, handlers: [postJson('/auth/login', { requires_2fa: true })] });
    await seConnecter();
    await waitFor(() => { expect(vue.router.state.location.pathname).toBe('/2fa'); });
    vue.unmount();

    const code = await renderScreen(<CodeEmailPage />, { path: '/2fa', outsideLayout: true, landingRoutes: ['/', PAGE], handlers: [postJson('/auth/code-email/verifier', { ok: true })] });
    await userEvent.type(screen.getByLabelText('Code à 6 chiffres'), '120127');
    await userEvent.click(screen.getByRole('button', { name: /Vérifier le code/ }));
    await waitFor(() => { expect(code.router.state.location.href).toBe(ARRIVEE); });
  });

  it('aucune redirection ouverte : seule la page d’arrivée est acceptée, tout le reste mène à l’accueil', () => {
    for (const piege of ['https://pirate.example/', '//pirate.example', `//pirate.example${ARRIVEE}`, '/\\pirate.example', 'javascript:alert(1)', '/users', `${PAGE}/../../users?public=apporteurs`, PAGE, 'null', '']) {
      window.sessionStorage.setItem(CLE, piege);
      expect(prendreRetour(), piege).toEqual({ to: '/' });
    }
    window.sessionStorage.setItem(CLE, `${ARRIVEE}&redirect=https://pirate.example&nom=Dupont`);
    expect(prendreRetour()).toEqual(RETOUR);
  });

  it('session perdue ailleurs : la page demandée est retenue une fois, jamais un écran de connexion ni une adresse extérieure', () => {
    setLocation('http://localhost:3000/companies?page=3');
    memoriserArrivee();
    setLocation('http://localhost:3000/2fa');
    memoriserArrivee();
    expect(prendreRetour()).toEqual({ href: '/companies?page=3' });
    expect(prendreRetour()).toEqual({ to: '/' });
    for (const piege of ['https://pirate.example/', '//pirate.example/x', '/\\pirate.example', '/.//pirate.example', '/x/..//pirate.example', '/\t/pirate.example', 'javascript:alert(1)', 'pirate.example', '/login', '/2fa?x=1', '']) {
      window.sessionStorage.setItem('axion-crm:page-demandee', piege);
      expect(prendreRetour(), piege).toEqual({ to: '/' });
    }
  });
});
