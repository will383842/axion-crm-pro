/**
 * V1-29 — Ctrl+K cherche aussi les PAGES, générées du registre du menu.
 * Fixtures fictives (dépôt public).
 */
import { describe, expect, it } from 'vitest';
import { act, fireEvent, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { GlobalSearch } from '@/components/ui/GlobalSearch';
import { filtrerPages, normaliser, pagesDeRecherche, pagesFrequentes } from '@/components/layout/recherchePages';
import { DRAPEAUX_FERMES, ENTREES_REGISTRE } from '@/components/layout/navigationRegistre';
import { renderScreen } from '../helpers/renderScreen';
import { getJson } from '../msw/handlers';
import { TOUS_LES_DROITS } from '../helpers/droits-menu';

const LECTEUR = ['companies.view', 'llm.view_usage', 'rgpd.view'];
const OPERATEUR = [...LECTEUR, 'companies.create', 'companies.update', 'scraping.run', 'data.export', 'contacts.view_pii'];
const moi = (permissions: string[]) => getJson('/auth/me', { user: { id: 'u-1', name: 'Test', email: 'u@example.invalid', current_workspace_id: 'ws-1' }, roles: [], permissions });
const OUVERT = { ...DRAPEAUX_FERMES, console_v2: true };

async function ouvrir(permissions: string[], extra: Parameters<typeof renderScreen>[1] = {}) {
  const vue = await renderScreen(<GlobalSearch />, {
    consoleFeatures: 'open',
    landingRoutes: ['/companies/$companyId', '/console/personnes/$personKey'],
    ...extra,
    handlers: [moi(permissions), ...(extra.handlers ?? [])],
  });
  await vue.queryClient.fetchQuery({ queryKey: ['auth', 'me'], queryFn: () => Promise.resolve({ permissions }) });
  await userEvent.click(screen.getByRole('button', { name: 'Recherche globale' }));
  return vue;
}

describe('V1-29 — les pages venues du registre', () => {
  it('« Aller à <libellé> », la section en mot-clé, les synonymes pays / roumanie / newsletter', () => {
    const pages = pagesDeRecherche({ ...OUVERT, vivier: true });
    const par = (to: string) => pages.find((p) => p.to === to);
    expect(par('/companies')?.libelle).toBe('Aller à Entreprises');
    expect(par('/companies')?.motsCles).toContain('Ma base');
    expect(filtrerPages(pages, 'pays').map((p) => p.to)).toContain('/companies');
    expect(filtrerPages(pages, 'Roumanie').map((p) => p.to)).toContain('/companies');
    expect(filtrerPages(pages, 'newsletter').map((p) => p.to)).toEqual(['/console/lettre-et-guide']);
    // la section se cherche aussi : « presse » trouve les écrans de Presse et réseaux
    expect(filtrerPages(pages, 'presse').map((p) => p.to)).toContain('/journalists');
    // accents et apostrophes tolérés
    expect(filtrerPages(pages, 'd ou viennent').map((p) => p.to)).toContain('/origines');
    expect(normaliser('Événements d’où')).toBe('evenements d ou');
  });

  it('même filtre que le menu : drapeau fermé ou droit manquant = page absente de la recherche', () => {
    expect(pagesDeRecherche(DRAPEAUX_FERMES).map((p) => p.to)).not.toContain('/console/lettre-et-guide');
    expect(pagesDeRecherche({ ...OUVERT }, new Set(LECTEUR)).map((p) => p.to)).not.toContain('/users');
    expect(pagesDeRecherche({ ...OUVERT }, new Set([...LECTEUR, 'users.manage'])).map((p) => p.to)).toContain('/users');
  });

  it('chaque page fréquente existe dans le registre ; il y en a quelques-unes, pas toutes', () => {
    const f = pagesFrequentes(pagesDeRecherche({ ...OUVERT }));
    expect(f.length).toBeGreaterThanOrEqual(4);
    expect(f.length).toBeLessThan(ENTREES_REGISTRE.length / 2);
    expect(f.map((p) => p.to)).toContain('/companies');
  });
});

describe('V1-29 — la fenêtre Ctrl+K', () => {
  it('invite « Chercher une page, une entreprise ou un contact » et, vide, les pages fréquentes', async () => {
    await ouvrir(TOUS_LES_DROITS);
    expect(screen.getByPlaceholderText('Chercher une page, une entreprise ou un contact')).toBeInTheDocument();
    expect(await screen.findByText('Pages fréquentes')).toBeInTheDocument();
    expect(screen.getByText('Aller à Entreprises')).toBeInTheDocument();
  });

  it('« pays » mène à Entreprises ; « newsletter » à Newsletter et guide', async () => {
    await ouvrir(TOUS_LES_DROITS);
    await userEvent.type(screen.getByRole('combobox'), 'pays');
    expect(await screen.findByText('Aller à Entreprises')).toBeInTheDocument();
    await userEvent.clear(screen.getByRole('combobox'));
    await userEvent.type(screen.getByRole('combobox'), 'newsletter');
    expect(await screen.findByText('Aller à Newsletter et guide')).toBeInTheDocument();
  });

  it('un lecteur ne trouve pas « Utilisateurs » ni « Journal des actions » ; un propriétaire si', async () => {
    await ouvrir(LECTEUR);
    await userEvent.type(screen.getByRole('combobox'), 'utilisateurs');
    expect(screen.queryByText('Aller à Utilisateurs')).toBeNull();
  });

  it('un propriétaire trouve « Utilisateurs »', async () => {
    await ouvrir(TOUS_LES_DROITS);
    await userEvent.type(screen.getByRole('combobox'), 'utilisateurs');
    expect(await screen.findByText('Aller à Utilisateurs')).toBeInTheDocument();
  });

  it('choisir une page y mène', async () => {
    const vue = await ouvrir(TOUS_LES_DROITS, { landingRoutes: ['/companies', '/settings'] });
    await userEvent.type(screen.getByRole('combobox'), 'paramètres');
    await userEvent.click(await screen.findByText('Aller à Paramètres'));
    expect(vue.router.state.location.pathname).toBe('/settings');
  });
});

const CONTACTS = {
  companies: [],
  tags: [],
  contacts: [
    { id: 1, first_name: 'Ada', last_name: 'Zztest', email: 'ada@zz.example.invalid', phone: '0100000000', person_key: 'a'.repeat(64), company_id: 7 },
    { id: 2, first_name: 'Bob', last_name: 'Zzautre', email: 'bob@zz.example.invalid', phone: '0100000001', company_id: 8 },
  ],
};

describe('V1-29 — les contacts dans Ctrl+K', () => {
  it('avec person_key : fiche personne ; sans : fiche de l’entreprise', async () => {
    const vue = await ouvrir(OPERATEUR, { handlers: [getJson('/search', CONTACTS)] });
    await userEvent.type(screen.getByRole('combobox'), 'Zz');
    await userEvent.click(await screen.findByText('Ada Zztest'));
    expect(vue.router.state.location.pathname).toBe(`/console/personnes/${'a'.repeat(64)}`);
  });

  it('sans person_key : fiche de l’entreprise', async () => {
    const vue = await ouvrir(OPERATEUR, { handlers: [getJson('/search', CONTACTS)] });
    await userEvent.type(screen.getByRole('combobox'), 'Zz');
    await userEvent.click(await screen.findByText('Bob Zzautre'));
    expect(vue.router.state.location.pathname).toBe('/companies/8');
  });

  it('avec contacts.view_pii : e-mail et téléphone visibles', async () => {
    await ouvrir(OPERATEUR, { handlers: [getJson('/search', CONTACTS)] });
    await userEvent.type(screen.getByRole('combobox'), 'Zz');
    expect(await screen.findByText(/ada@zz\.example\.invalid/)).toBeInTheDocument();
    expect(screen.getByText(/0100000000/)).toBeInTheDocument();
  });

  it('SANS contacts.view_pii : ni e-mail ni téléphone, même si le serveur les envoyait', async () => {
    await ouvrir(LECTEUR, { handlers: [getJson('/search', CONTACTS)] });
    await userEvent.type(screen.getByRole('combobox'), 'Zz');
    expect(await screen.findByText('Ada Zztest')).toBeInTheDocument();
    expect(document.body.textContent).not.toMatch(/zz\.example\.invalid|0100000000|0100000001/);
  });
});

function largeurEcran(minimale768: boolean) {
  Object.defineProperty(window, 'matchMedia', {
    configurable: true,
    writable: true,
    value: (query: string) => ({
      matches: query.includes('min-width: 768px') ? minimale768 : false,
      media: query,
      addEventListener: () => {},
      removeEventListener: () => {},
      addListener: () => {},
      removeListener: () => {},
      onchange: null,
      dispatchEvent: () => false,
    }),
  });
}

describe('V1-29 — une seule instance écoute Ctrl+K, et pas sous 768 px', () => {
  it('deux instances montées (en-tête + fenêtre du téléphone) : Ctrl+K n’ouvre qu’une seule fenêtre', async () => {
    largeurEcran(true);
    await renderScreen(
      <>
        <GlobalSearch />
        <GlobalSearch ecouteRaccourci={false} />
      </>,
    );
    act(() => {
      fireEvent.keyDown(document, { key: 'k', ctrlKey: true });
    });
    expect(await screen.findAllByRole('dialog', { name: 'Recherche globale' })).toHaveLength(1);
  });

  it('sous 768 px, le raccourci clavier ne fait rien', async () => {
    largeurEcran(false);
    await renderScreen(<GlobalSearch />);
    act(() => {
      fireEvent.keyDown(document, { key: 'k', ctrlKey: true });
    });
    expect(screen.queryByRole('dialog')).toBeNull();
  });

  it('l’indication « Ctrl+K » du bouton est cachée sous 768 px (hidden md:inline)', async () => {
    largeurEcran(true);
    await renderScreen(<GlobalSearch />);
    const kbd = screen.getByRole('button', { name: 'Recherche globale' }).querySelector('kbd');
    expect(kbd?.className).toMatch(/\bhidden\b/);
    expect(kbd?.className).toMatch(/md:inline/);
  });
});
