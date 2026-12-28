/** Collectes, passages, recettes : modifier un brouillon, reprendre en connaissance de cause, vrais comptes, mêmes noms de sources. Données fictives. */
import { existsSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { RecetteEditeur } from '@/features/collecte/sites/RecetteEditeur';
import { CollecteDetailPage } from '@/features/collectes/CollecteDetailPage';
import { CollecteNouvellePage } from '@/features/collectes/CollecteNouvellePage';
import { CollectesListePage } from '@/features/collectes/CollectesListePage';
import { NOMS_SOURCES, nomDeSource } from '@/features/collectes/sources';
import { ScraperRunsPage } from '@/features/scraping/ScraperRunsPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, getPending, http, HttpResponse, type HttpHandler } from '../msw/handlers';

const OWNER = getJson('/auth/me', { user: { id: 'u', name: 'ZZ' }, roles: ['owner'], permissions: ['companies.view', 'scraping.run', 'scraping.config'] });
const COLLECTE = {
  id: 7, name: 'ZZ Rhône', description: 'ZZ note', status: 'draft', sources: ['insee', 'france_travail'], zones: [{ type: 'department', code: '69', label: 'Rhône' }],
  companies_created: 100, max_companies: 750, max_duration_minutes: 90, max_requests_per_minute: 12, per_source_limits: { insee: { daily: 40 } },
  elapsed_minutes: 0, remaining_minutes: 90, runs_completed: 0, runs_total: 0, companies_remaining: 650, scheduled_at: null, expires_at: null, started_at: null, finished_at: null,
  paused_reason: null, can_start: true, can_cancel: true, can_pause: false, can_resume: false, updated_at: '2026-12-28T09:00:00.123456Z',
};
const META = { total: 1, per_page: 24, current_page: 1, last_page: 1, par_statut: { draft: 1 }, totaux: { draft: 1 }, entreprises_creees: 0 };
const EN_PAUSE = { ...COLLECTE, status: 'paused', paused_reason: 'manual', can_start: false, can_resume: true };
const COUVERTURE = getJson('/coverage', { cells: [] });

const liste = (collecte: object, extra: HttpHandler[] = []) => renderScreen(<CollectesListePage />, {
  path: '/collectes', landingRoutes: ['/collectes/$collecteId', '/collectes/new'], handlers: [...extra, OWNER, getJson('/collectes', { data: [collecte], meta: META })],
});
const fiche = (collecte: object, stats: object = {}) => renderScreen(<CollecteDetailPage />, {
  path: '/collectes/$collecteId', url: '/collectes/7', landingRoutes: ['/collectes/new', '/collectes'],
  handlers: [OWNER, getJson('/collectes/7', collecte), getJson('/collectes/7/stats', { per_source: [], last_events: [], companies_per_minute: 0, ...stats })],
});
const clic = async (nom: string | RegExp) => userEvent.click(await screen.findByRole('button', { name: nom }));
const accord = () => within(screen.getByRole('dialog')).getByRole('button', { name: 'Reprendre la collecte' });

beforeEach(() => { window.sessionStorage.clear(); });
afterEach(() => { vi.restoreAllMocks(); });

describe('reprendre depuis la liste', () => {
  it('le bouton attend le nombre de départements, dit « au total »', async () => {
    const lente = getPending('/collectes/7', EN_PAUSE);
    await liste(EN_PAUSE, [lente.handler]);
    await clic('Reprendre');
    expect(accord()).toBeDisabled();
    lente.release();
    expect(await within(screen.getByRole('dialog')).findByText(/1 département, au plus 750 entreprises au total/)).toBeVisible();
    expect(accord()).toBeEnabled();
  });

  it('lecture en échec : le bouton reste grisé, on peut réessayer', async () => {
    await liste(EN_PAUSE, [http.get(apiUrl('/collectes/7'), () => HttpResponse.json({ message: 'x' }, { status: 404 }))]);
    await clic('Reprendre');
    expect(await within(screen.getByRole('dialog')).findByText(/Nombre de départements indisponible/)).toBeVisible();
    expect(accord()).toBeDisabled();
    expect(within(screen.getByRole('dialog')).getByRole('button', { name: 'Réessayer' })).toBeEnabled();
  });

  it('« Rien à collecter » est dit sur la carte aussi', async () => {
    await liste({ ...EN_PAUSE, sans_etape: 'ZZ raison' });
    expect(await screen.findByText(/ZZ raison/)).toHaveTextContent('Rien à collecter. ZZ raison');
  });
});

describe('modifier une collecte pas encore lancée', () => {
  const modifier = (reponse: () => Response, corps: unknown[]) => renderScreen(<CollecteNouvellePage />, {
    path: '/collectes/new', url: '/collectes/new?modifier=7', landingRoutes: ['/collectes/$collecteId'],
    handlers: [OWNER, COUVERTURE, getJson('/collectes/7', COLLECTE), http.put(apiUrl('/collectes/7'), async ({ request }) => { corps.push(await request.json()); return reponse(); })],
  });
  const jusquAuBout = async () => { for (let i = 0; i < 3; i += 1) await clic('Continuer'); };

  it('le brouillon a « Modifier », une collecte partie non', async () => {
    const { router, unmount } = await fiche(COLLECTE);
    await clic('Modifier');
    await waitFor(() => { expect(router.state.location.search).toEqual({ modifier: 7 }); });
    unmount();
    await fiche({ ...COLLECTE, status: 'completed', can_start: false });
    await screen.findByRole('heading', { level: 1, name: 'ZZ Rhône' });
    expect(screen.queryByRole('button', { name: 'Modifier' })).toBeNull();
  });

  it('enregistre sans lancer, avec la version lue, et sans limite que rien ne lit', async () => {
    const corps: unknown[] = [];
    const { router } = await modifier(() => HttpResponse.json(COLLECTE), corps);
    const nom = await screen.findByDisplayValue('ZZ Rhône');
    expect(screen.queryByText('Planifier plus tard')).toBeNull();
    await userEvent.type(nom, ' 2');
    await jusquAuBout();
    expect(screen.queryByText(/Limites par source/)).toBeNull();
    expect(screen.queryByRole('button', { name: /lancer/ })).toBeNull();
    await clic('Enregistrer');
    await waitFor(() => { expect(router.state.location.pathname).toBe('/collectes/7'); });
    expect(corps).toEqual([{
      name: 'ZZ Rhône 2', description: 'ZZ note', sources: ['insee', 'france_travail'], zones: [{ type: 'department', code: '69' }],
      max_companies: 750, max_duration_minutes: 90, max_requests_per_minute: 12, updated_at: '2026-12-28T09:00:00.123456Z',
    }]);
  });

  it('modifiée ailleurs : c’est dit, la saisie reste', async () => {
    await modifier(() => HttpResponse.json({ error: 'version_conflict', message: 'x' }, { status: 409 }), []);
    await userEvent.type(await screen.findByDisplayValue('ZZ Rhône'), ' 2');
    await jusquAuBout();
    await clic('Enregistrer');
    expect(await screen.findByRole('button', { name: /Recharger/ })).toBeVisible();
  });
});

describe('suivi d’une collecte', () => {
  const EN_COURS = { ...COLLECTE, status: 'running', can_start: false, started_at: new Date(Date.now() - 600_000).toISOString() };

  it('sans rythme connu, l’écran donne une limite et non une estimation', async () => {
    await fiche(EN_COURS);
    expect(await screen.findByText('Fin au plus tard')).toBeVisible();
    expect(screen.queryByText('Fin estimée')).toBeNull();
  });

  it('le rythme est une moyenne d’entreprises ; les partiels se comptent ; la source a son nom', async () => {
    await fiche(EN_COURS, {
      companies_per_minute: 32.5, per_source: [{ source: 'insee', total: 4, running: 0, success: 2, partial: 1, failed: 1, companies: 550 }],
      last_events: [{ id: 9, source: 'france_travail', status: 'partial', started_at: null, finished_at: null, error: null, request_payload: null }],
    });
    expect(await screen.findByText(/32,5\/min/)).toBeVisible();
    expect(screen.getByText('Fin estimée')).toBeVisible();
    expect(screen.getByText('20m')).toBeVisible(); // 650 restantes à 32,5 par minute
    expect(screen.getByText('France Travail')).toBeVisible();
    await userEvent.click(screen.getByRole('tab', { name: 'Sources' }));
    expect(await screen.findByRole('row', { name: /INSEE Sirene/ })).toHaveTextContent(/2 \+ 1 partiel.*550/);
  });
});

describe('passages', () => {
  const passage = (plus: object) => ({ id: 1, source: 'insee', status: 'success', started_at: '2026-12-20T09:00:00Z', finished_at: null, request_payload: { department: '69', limit: 100 }, response_payload: null, ...plus });
  const monter = (lignes: object[]) => renderScreen(<ScraperRunsPage />, { path: '/scraper-runs', handlers: [OWNER, getJson('/scraper-runs', { data: lignes, meta: { total: lignes.length } })] });

  it('la colonne « Entreprises » lit ce que la tâche écrit ; inconnu n’est pas zéro', async () => {
    await monter([passage({ response_payload: { companies_found: 90, companies_processed: 42, companies_new: 12 } }), passage({ id: 2, status: 'running' })]);
    expect(await screen.findByTestId('run-row-1')).toHaveTextContent('42/100');
    expect(screen.getByTestId('run-row-2')).not.toHaveTextContent('0/100');
  });

  it('« Relancer » n’est proposé que si une tâche sait le refaire', async () => {
    await monter([passage({ status: 'failed', relancable: true }), passage({ id: 2, status: 'failed', relancable: false, source: 'website' })]);
    const ligne = within(await screen.findByTestId('run-row-1'));
    expect(ligne.getByRole('button', { name: 'Relancer le passage' })).toBeVisible();
    expect(within(screen.getByTestId('run-row-2')).queryByRole('button', { name: 'Relancer le passage' })).toBeNull();
  });
});

describe('recette : le moteur « Navigateur » arrête tout passage', () => {
  const options = async (courante: unknown) => {
    await renderScreen(<RecetteEditeur id="s1" domaine="annuaire.example" courante={courante} peutRegler onFini={() => undefined} />, { path: '/' });
    return within(await screen.findByLabelText('Moteur')).getByRole<HTMLOptionElement>('option', { name: /Navigateur/ });
  };
  it('il ne se choisit plus', async () => {
    expect((await options(null)).disabled).toBe(true);
  });
  it('une recette qui l’a déjà le garde affiché, avec l’avertissement', async () => {
    expect((await options({ moteur: 'navigateur' })).selected).toBe(true);
    expect(screen.getByText(/tout passage s’arrête aussitôt/)).toBeVisible();
  });
});

describe('une seule table de noms de sources', () => {
  it('l’écran dit les mêmes noms que le serveur', () => {
    const fichier = ['..', '.'].map((d) => join(process.cwd(), d, 'backend/app/Crm/Scraping/LibellesPassages.php')).find(existsSync);
    const bloc = /const SOURCES = \[([\s\S]*?)\];/.exec(readFileSync(fichier ?? '', 'utf8'))?.[1] ?? '';
    const serveur: Record<string, string> = {};
    for (const [, code = '', nom = ''] of bloc.matchAll(/'([^']+)' => '([^']+)'/g)) serveur[code] = nom;
    expect(Object.keys(serveur).length).toBeGreaterThan(10);
    expect(NOMS_SOURCES).toEqual(serveur);
    expect([nomDeSource('google_maps'), nomDeSource('ban'), nomDeSource('zz')]).toEqual(['Google Maps', 'Base Adresse Nationale', 'zz']);
  });
});
