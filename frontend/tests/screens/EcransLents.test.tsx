/**
 * 24/12/2026 — très grande base : les écrans disent ce qu'ils savent. Données inventées.
 */
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';

import { CompaniesListPage } from '@/features/companies/CompaniesListPage';
import { EtiquettesCard } from '@/features/companies/components/EtiquettesCard';
import { CollecteVueEnsemblePage } from '@/features/collecte/CollecteVueEnsemblePage';
import { FederationsPage } from '@/features/federations/FederationsPage';
import { ObservabilityPage } from '@/features/observability/ObservabilityPage';
import { datePassage, ScraperRunsPage } from '@/features/scraping/ScraperRunsPage';
import { TagsManagerPage } from '@/features/tags/TagsManagerPage';
import { DELAI_RELECTURE_MS, relireSiInconnu } from '@/lib/lecture';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse } from '../msw/handlers';

const OWNER = getJson('/auth/me', { user: { id: 'u' }, roles: ['owner'], permissions: ['companies.view', 'companies.update', 'companies.delete', 'scraping.run'] });
const vignette = (libelle: string): HTMLElement => screen.getAllByText(libelle).map((e) => e.closest<HTMLElement>('.group')).find((e) => e !== null)!;

afterEach(() => { vi.useRealTimers(); });

describe('Entreprises : la page arrive avant son total', () => {
  const FICHE = { id: 1, siren: '000000000', denomination: 'Atelier Exemple', city: null, postcode: null };
  const autour = [OWNER, getJson('/referentiels/geo', { regions: [], departments: [] }), getJson('/companies/pays', { data: [] }), getJson('/companies/stats', { total: null, computed_at: null }), getJson('/saved-views', { data: [] })];

  it('total inconnu : les fiches s’affichent, le total attend, « Suivant » marche ; il est relu et s’affiche', async () => {
    let total: number | null = null;
    await renderScreen(<CompaniesListPage />, {
      path: '/companies',
      handlers: [...autour, http.get(apiUrl('/companies'), () => HttpResponse.json({ data: [FICHE], meta: { total, last_page: total === null ? null : 44_000, current_page: 1, per_page: 100, suite: true } }))],
    });
    await waitFor(() => { expect(vignette('Total')).toHaveTextContent('1 affichées'); });
    expect(vignette('Total')).toHaveTextContent('chiffre en cours de chargement');
    expect(vignette('Total')).not.toHaveTextContent(/\b0\b/);
    const pages = screen.getByRole('navigation', { name: 'Pagination' });
    expect(within(pages).getByRole('button', { name: 'Page suivante' })).toBeEnabled();
    expect(pages).toHaveTextContent(/^Page 1←/);

    total = 4_400_000;
    await waitFor(() => { expect(vignette('Total')).toHaveTextContent(/4\s400\s000/); }, { timeout: DELAI_RELECTURE_MS + 3000 });
  }, 15_000);

  it('les relectures s’arrêtent', () => {
    expect(relireSiInconnu(true, 1)).toBe(DELAI_RELECTURE_MS);
    expect(relireSiInconnu(true, 15)).toBe(false);
    expect(relireSiInconnu(false, 1)).toBe(false);
  });
});

describe('Passages', () => {
  const passage = (plus: object) => ({ id: 1, source: 'evenements-exemple', status: 'success', started_at: null, finished_at: null, created_at: null, ...plus });

  it('sans heure de départ : la date d’enregistrement, dite comme telle ; aucune date : aucune inventée', () => {
    expect(datePassage(passage({ started_at: '2026-10-01T08:00:00Z', finished_at: '2026-10-02T08:00:00Z' }))).toEqual({ iso: '2026-10-01T08:00:00Z', nature: 'demarre' });
    expect(datePassage(passage({ finished_at: '2026-10-02T08:00:00Z', created_at: '2026-10-03T08:00:00Z' }))).toEqual({ iso: '2026-10-02T08:00:00Z', nature: 'enregistre' });
    expect(datePassage(passage({ created_at: '2026-10-03T08:00:00Z' }))).toEqual({ iso: '2026-10-03T08:00:00Z', nature: 'enregistre' });
    expect(datePassage(passage({}))).toEqual({ iso: null, nature: 'enregistre' });
  });

  it('le total est celui de la base, pas les 50 lignes reçues ; le taux dit sur quoi il porte', async () => {
    await renderScreen(<ScraperRunsPage />, {
      path: '/collecte/passages',
      handlers: [OWNER, getJson('/scraper-runs', { data: [passage({ finished_at: '2026-01-15T08:00:00Z' }), passage({ id: 2, status: 'failed', started_at: '2026-01-10T08:00:00Z' })], meta: { total: 7_600_000 } })],
    });
    await waitFor(() => { expect(vignette('Total')).toHaveTextContent(/7\s600\s000/); });
    expect(vignette('Taux de succès')).toHaveTextContent('50%1 OK / 2 clos, sur les 2 derniers');
    expect(screen.getByTestId('run-row-1')).toHaveTextContent('enregistré 15/01/2026');
    expect(screen.getByTestId('run-row-2')).toHaveTextContent('10/01/2026');
    expect(screen.getByTestId('run-row-2')).not.toHaveTextContent('enregistré');
  });

  it('aucun passage terminé : pas de « 0 % »', async () => {
    await renderScreen(<ScraperRunsPage />, { path: '/collecte/passages', handlers: [OWNER, getJson('/scraper-runs', { data: [], meta: { total: 0 } })] });
    await screen.findByText('Aucun passage pour l’instant');
    expect(vignette('Taux de succès')).toHaveTextContent('aucun passage terminé');
    expect(vignette('Taux de succès')).not.toHaveTextContent('0%');
    // Un vrai zéro, lui, se dit.
    expect(vignette('Total')).toHaveTextContent(/^Total0/);
  });
});

describe('Étiquettes', () => {
  const etiquette = (id: number, plus: object = {}) => ({ id, slug: `e-${id}`, name: `Étiquette ${id}`, color: 'slate', category: 'custom', kind: 'auto', description: null, companies_count: 3, ...plus });
  const META = { total: 6249, last_page: 63, par_nature: { auto: 6200, manual: 37, llm: 12 }, par_rubrique: { custom: 900 }, comptes_calcules_le: null };

  it('les vrais nombres viennent du serveur ; un onglet, une recherche et une page se demandent au serveur', async () => {
    const demandes: string[] = [];
    await renderScreen(<TagsManagerPage />, {
      path: '/tags',
      handlers: [OWNER, http.get(apiUrl('/tags'), ({ request }) => { demandes.push(new URL(request.url).search); return HttpResponse.json({ data: [etiquette(1), etiquette(2, { companies_count: null })], meta: META }); })],
    });
    await waitFor(() => { expect(vignette('Automatiques')).toHaveTextContent(/6\s200/); });
    expect(vignette('Personnalisées')).toHaveTextContent('37');
    expect(vignette('Total')).toHaveTextContent(/6\s249/);
    // Une rubrique qui mêle les deux natures ne s'appelle plus « Personnalisées, créées à la main ».
    expect(screen.getByRole('heading', { name: 'Autres étiquettes' })).toBeInTheDocument();
    expect(screen.getByText(/2 affichées sur 900/)).toBeInTheDocument();
    expect(screen.getByText('Étiquette 2').parentElement).toHaveTextContent('chiffre en cours de chargement');

    await userEvent.click(screen.getByRole('button', { name: 'Page suivante' }));
    await waitFor(() => { expect(demandes.at(-1)).toBe('?per_page=100&page=2'); });
    await userEvent.click(screen.getByRole('tab', { name: /Personnalisées/ }));
    await waitFor(() => { expect(demandes.at(-1)).toBe('?per_page=100&page=1&kind=manual'); });
    await userEvent.type(screen.getByLabelText('Rechercher une étiquette par son nom'), 'zone');
    await waitFor(() => { expect(demandes.at(-1)).toBe('?per_page=100&page=1&kind=manual&q=zone'); });
  });
});

describe('Fiche entreprise : ajouter une étiquette', () => {
  const POSEE = { id: 9, slug: 'posee', name: 'Zone posée' };
  const monter = async () => {
    const demandes: URL[] = [];
    const envois: unknown[] = [];
    await renderScreen(<EtiquettesCard companyId={1} etiquettes={[POSEE]} />, {
      handlers: [OWNER,
        http.get(apiUrl('/tags'), ({ request }) => { demandes.push(new URL(request.url)); return HttpResponse.json({ data: [POSEE, { id: 1, slug: 'nord', name: 'Zone nord' }, { id: 2, slug: 'sud', name: 'Zone sud' }], meta: { total: 40 } }); }),
        http.post(apiUrl('/companies/tags/bulk'), async ({ request }) => { envois.push(await request.json()); return HttpResponse.json({ modifiees: 1, ignorees: 0 }); })],
    });
    return { demandes, envois, champ: await screen.findByRole('combobox', { name: 'Étiquette à ajouter' }) };
  };

  it('rien n’est chargé d’avance ; tout se fait au clavier ; quelques propositions seulement', async () => {
    const { demandes, envois, champ } = await monter();
    await userEvent.click(champ);
    expect(demandes).toHaveLength(0);
    expect(screen.getByRole('button', { name: 'Ajouter' })).toBeDisabled();

    await userEvent.type(champ, 'zone');
    expect(await screen.findAllByRole('option')).toHaveLength(2); // celle déjà posée n'est pas proposée
    expect(demandes).toHaveLength(1);
    expect(Object.fromEntries(demandes[0]!.searchParams)).toEqual({ q: 'zone', posables: '1', sans_comptes: '1', per_page: '10' });
    expect(screen.getByRole('status')).toHaveTextContent('2 propositions, d’autres existent : précisez le nom.');
    expect(champ).toHaveAttribute('aria-expanded', 'true');

    await userEvent.keyboard('{ArrowDown}{ArrowDown}');
    const sud = screen.getByRole('option', { name: 'Zone sud' });
    expect(sud).toHaveAttribute('aria-selected', 'true');
    expect(champ).toHaveAttribute('aria-activedescendant', sud.id);
    await userEvent.keyboard('{Enter}');
    expect(champ).toHaveValue('Zone sud');
    expect(champ).toHaveAttribute('aria-expanded', 'false');

    await userEvent.click(screen.getByRole('button', { name: 'Ajouter' }));
    await waitFor(() => { expect(envois).toEqual([{ ids: [1], tag: 'sud', action: 'add' }]); });
    await waitFor(() => { expect(champ).toHaveValue(''); });
  });

  it('Échap ferme sans choisir ; modifier le texte annule le choix', async () => {
    const { champ } = await monter();
    await userEvent.type(champ, 'zone');
    await screen.findAllByRole('option');
    await userEvent.keyboard('{Escape}');
    expect(screen.queryAllByRole('option')).toHaveLength(0);
    await userEvent.keyboard('{ArrowDown}');
    await userEvent.click((await screen.findAllByRole('option'))[0]!);
    expect(champ).toHaveValue('Zone nord');
    await userEvent.type(champ, 'x');
    expect(screen.getByRole('button', { name: 'Ajouter' })).toBeDisabled();
  });

  it('panne de la recherche : elle se dit, ce n’est pas « aucune étiquette »', async () => {
    await renderScreen(<EtiquettesCard companyId={1} etiquettes={[]} />, { handlers: [OWNER, http.get(apiUrl('/tags'), () => HttpResponse.json({ data: [], degraded: true }))] });
    await userEvent.type(await screen.findByRole('combobox', { name: 'Étiquette à ajouter' }), 'zone');
    expect(await screen.findByText(/La recherche n’a pas abouti/)).toBeInTheDocument();
    expect(screen.queryByText('Aucune étiquette de ce nom.')).toBeNull();
  });
});

describe('Autres écrans', () => {
  it('collecte : un système sans passage journalisé n’est plus « jamais lancé » ; la vraie date est montrée si elle existe', async () => {
    const systeme = (cle: string, plus: object = {}) => ({ cle, libelle: cle, executeur: 'laravel', etat: 'arrete', dernier_contact: null, version: null, ferme_par_drapeau: false, anomalie: false, dernier_passage: null, prochain_passage: null, derniere_trace_le: null, ...plus });
    await renderScreen(<CollecteVueEnsemblePage />, {
      path: '/collecte',
      handlers: [OWNER, http.get(apiUrl('/collectes/github'), () => HttpResponse.json({ data: [] })), getJson('/collecte/systemes', { data: [systeme('pharmacies'), systeme('evenements', { derniere_trace_le: '2026-10-05T08:30:00+00:00' })], menu: {} })],
    });
    expect(await screen.findByTestId('carte-systeme-pharmacies')).toHaveTextContent('Aucun passage enregistré');
    const connu = screen.getByTestId('carte-systeme-evenements');
    expect(connu).toHaveTextContent('Déjà lancé');
    expect(connu).toHaveTextContent(/05\/10\/2026.*journal des actions/);
    expect(document.body).not.toHaveTextContent(/jamais lancé/i);
  });

  it('fédérations : total inconnu, page suivante atteignable', async () => {
    const f = { id: 1, denomination: 'Fédération Exemple', sigle: null, entity_nature: 'federation', city: null, department_code: null, region_code: null, famille: 'ordre', niveau: 'national', secteurs: [], tailles_adherents: [], pertinence: 'haute', contactabilite: 'aucun_contact', certitude: null, partenariat: 'aucun', partenariat_relance_at: null, tete: null, antennes: 0, evenement_a_venir: false };
    await renderScreen(<FederationsPage />, { path: '/federations', landingRoutes: ['/federations/$companyId'], handlers: [OWNER, getJson('/federations', { data: [f], meta: { total: null, page: 1, per_page: 50, suite: true } })] });
    expect(await screen.findByText('Fédération Exemple')).toBeInTheDocument();
    expect(screen.getByText('chiffre en cours de chargement')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /suivant/i })).toBeEnabled();
  });

  it('santé du système : calcul en cours, pas un écran vide', async () => {
    await renderScreen(<ObservabilityPage />, { path: '/admin/observability', handlers: [OWNER, getJson('/observability/summary', { data: null, calcul_en_cours: true })] });
    expect(await screen.findByText(/Le serveur calcule la santé du système/)).toBeInTheDocument();
  });
});
