/**
 * Recette des écrans du 28/12/2026 : /collectes, /collectes/new, /collectes/{id} et /coverage. Chaque bloc porte le numéro du
 * défaut. Données FICTIVES (dépôt public), aucun appel réel.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { CollecteAssistantPage } from '@/features/collectes/CollecteAssistantPage';
import { CollecteDetailPage, libelleStatutPassage } from '@/features/collectes/CollecteDetailPage';
import { CollecteNouvellePage } from '@/features/collectes/CollecteNouvellePage';
import { CollectesListePage } from '@/features/collectes/CollectesListePage';
import { CoveragePage } from '@/features/coverage/CoveragePage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, dynamicGet, getJson, http, HttpResponse, recordPost, type HttpHandler } from '../msw/handlers';

vi.mock('@/features/coverage/FranceCoverageMap', () => ({
  FranceCoverageMap: ({ cells, onZoneClick }: { cells: Array<{ code: string }>; onZoneClick?: (code: string) => void }) => (
    <div>{cells.map((c) => <button key={c.code} type="button" onClick={() => onZoneClick?.(c.code)}>{`zone ${c.code}`}</button>)}</div>
  ),
}));

const OWNER = getJson('/auth/me', { user: { id: 'u', name: 'ZZ' }, roles: ['owner'], permissions: ['companies.view', 'companies.delete', 'scraping.run', 'scraping.config'] });
const COLLECTE = {
  id: 7, name: 'ZZ Rhône', description: 'ZZ note', status: 'draft', sources: ['insee', 'france_travail'],
  zones: [{ type: 'department', code: '69', label: 'Rhône' }, { type: 'region', code: '84', label: 'Auvergne-Rhône-Alpes', departements: ['01', '69'] }],
  companies_created: 0, max_companies: 750, max_duration_minutes: 90, max_requests_per_minute: 12, per_source_limits: { insee: { daily: 40 } },
  elapsed_minutes: 0, remaining_minutes: 90, runs_completed: 0, runs_total: 0, companies_remaining: 750, scheduled_at: null, expires_at: null, started_at: null, finished_at: null,
  paused_reason: null, can_start: true, can_cancel: true, can_pause: false, can_resume: false,
};
const PASSAGE = { id: 252, source: 'insee', status: 'partial', started_at: '2026-12-20T09:00:00Z', finished_at: '2026-12-20T09:05:00Z', error: 'ZZ interrompu', request_payload: { department: '69', limit: 100 } };
const META = { total: 60, per_page: 24, current_page: 1, last_page: 3, par_statut: { draft: 1, completed: 55, failed: 3, cancelled: 1 }, totaux: { draft: 1, completed: 58, failed: 3, cancelled: 2 }, entreprises_creees: 4321 };
const DEPARTEMENTS = [{ code: '69', name: 'Rhône', region_code: '84', total: 77 }, { code: '75', name: 'Paris', region_code: '11', total: 40 }];
const REGIONS = [{ code: '84', name: 'Auvergne-Rhône-Alpes', total: 100 }, { code: '75', name: 'Nouvelle-Aquitaine', total: 64 }];
const couverture = () => dynamicGet('/coverage', (_n, url) => ({ cells: url.searchParams.get('level') === 'region' ? REGIONS : DEPARTEMENTS })).handler;

const clic = async (nom: string | RegExp) => userEvent.click(await screen.findByRole('button', { name: nom }));
const fenetre = () => within(screen.getByRole('dialog'));
const continuer = () => screen.getByRole<HTMLButtonElement>('button', { name: 'Continuer' });

const liste = async (url = '/collectes', extra: HttpHandler[] = []) => {
  const lues = dynamicGet('/collectes', () => ({ data: [COLLECTE], meta: META }));
  const vue = await renderScreen(<CollectesListePage />, { path: '/collectes', url, landingRoutes: ['/collectes/$collecteId', '/collectes/new'], handlers: [...extra, OWNER, lues.handler] });
  await screen.findByText('ZZ Rhône');
  return { ...vue, derniere: () => new URL(lues.urls.at(-1) ?? '').searchParams };
};
const fiche = async (extra: HttpHandler[] = []) => {
  const vue = await renderScreen(<CollecteDetailPage />, {
    path: '/collectes/$collecteId', url: '/collectes/7', landingRoutes: ['/collectes/new', '/collectes', '/scraper-runs'],
    handlers: [...extra, OWNER, getJson('/collectes/7', COLLECTE), getJson('/collectes/7/stats', { per_source: [], last_events: [PASSAGE], companies_per_minute: 0 })],
  });
  await screen.findByRole('heading', { level: 1, name: 'ZZ Rhône' });
  return vue;
};
const assistant = () => renderScreen(<CollecteAssistantPage />, { path: '/collectes/new', landingRoutes: ['/collectes'], handlers: [OWNER, couverture()] });
const nommer = async () => { await userEvent.type(await screen.findByPlaceholderText(/Prospection PME/), 'ZZ'); };

beforeEach(() => { window.sessionStorage.clear(); });
afterEach(() => { vi.useRealTimers(); });

describe('liste des collectes', () => {
  it('7 et 17 : totaux du serveur, un onglet par état, page suivante', async () => {
    const { derniere } = await liste();
    expect(screen.getByText('4 321')).toBeVisible();
    expect(screen.getByRole('tab', { name: /^Toutes/ })).toHaveTextContent('60');
    expect(screen.getByRole('tab', { name: /^En échec/ })).toHaveTextContent('3');
    expect(screen.getByRole('tab', { name: /^Annulées/ })).toHaveTextContent('1');
    expect(screen.getByText('64')).toBeVisible(); // cartouche « Total » : la recherche n'y change rien

    await clic('Page suivante');
    await waitFor(() => expect(derniere().get('page')).toBe('2'));
    await userEvent.click(screen.getByRole('tab', { name: /^En échec/ }));
    await waitFor(() => expect(derniere().get('status')).toBe('failed'));
    expect(derniere().get('page')).toBe('1');
  });

  it('21 : l’adresse garde l’onglet, la page et les archivées ; la recherche n’y paraît pas', async () => {
    const { router, derniere } = await liste('/collectes?onglet=completed&page=2&archivees=oui');
    expect([derniere().get('status'), derniere().get('page'), derniere().get('archivees')]).toEqual(['completed', '2', 'tous']);
    expect(screen.getByRole('tab', { name: /^Terminées/ })).toHaveAttribute('aria-selected', 'true');
    expect(screen.getByRole('checkbox', { name: /archivées/ })).toBeChecked();

    await userEvent.type(screen.getByPlaceholderText('Rechercher par nom…'), 'secret');
    await waitFor(() => expect(derniere().get('search')).toBe('secret'));
    expect(JSON.stringify(router.state.location.search)).not.toContain('secret');
  });

  it('10 : « Supprimer » demande d’abord', async () => {
    const recues = vi.fn();
    await liste('/collectes', [http.delete(apiUrl('/collectes/7'), () => { recues(); return HttpResponse.json({ deleted: true }); })]);
    const demander = async () => { await clic('Actions'); await userEvent.click(screen.getByRole('menuitem', { name: 'Supprimer' })); };
    await demander();
    expect(fenetre().getByText('Supprimer cette collecte ?')).toBeVisible();
    await userEvent.click(fenetre().getByRole('button', { name: 'Garder la collecte' }));
    expect(recues).not.toHaveBeenCalled();
    await demander();
    await userEvent.click(fenetre().getByRole('button', { name: 'Supprimer la collecte' }));
    await waitFor(() => expect(recues).toHaveBeenCalledTimes(1));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
  });
});

describe('fiche d’une collecte', () => {
  it('27 : « Lancer » demande d’abord', async () => {
    const recues = vi.fn();
    await fiche([http.post(apiUrl('/collectes/7/start'), () => { recues(); return HttpResponse.json(COLLECTE); })]);
    await clic('Lancer');
    expect(fenetre().getByText('Lancer cette collecte ?')).toBeVisible();
    await userEvent.click(fenetre().getByRole('button', { name: 'Ne pas lancer' }));
    expect(recues).not.toHaveBeenCalled();
    await clic('Lancer');
    await userEvent.click(fenetre().getByRole('button', { name: 'Lancer la collecte' }));
    await waitFor(() => expect(recues).toHaveBeenCalledTimes(1));
  });

  it('14 et 15 : l’état est en français et « Passage n° » ouvre ce passage', async () => {
    const { router } = await fiche();
    expect(libelleStatutPassage('partial')).toBe('Partiel');
    expect(await screen.findByText('Partiel')).toBeVisible();
    expect(screen.queryByText('partial')).toBeNull();

    await clic(/Passage n° 252/);
    expect(fenetre().getByText('Passage n° 252')).toBeVisible();
    expect(fenetre().getByText('ZZ interrompu')).toBeVisible();
    await userEvent.click(fenetre().getByRole('button', { name: 'Fermer' }));

    await userEvent.click(screen.getByRole('tab', { name: 'Passages' }));
    await clic(/Voir le passage n° 252/);
    expect(fenetre().getByText('Passage n° 252')).toBeVisible();
    expect(router.state.location.pathname).toBe('/collectes/7');
  });

  it.each(['Sources', 'Zones', 'Passages'])('13 : le tableau « %s » défile sur téléphone', async (onglet) => {
    await fiche();
    await userEvent.click(screen.getByRole('tab', { name: onglet }));
    expect((await screen.findByRole('table')).parentElement).toHaveClass('overflow-x-auto');
  });

  it('28 et 1 : les zones ont leur nom, une région dit ses départements', async () => {
    await fiche();
    await userEvent.click(screen.getByRole('tab', { name: 'Zones' }));
    expect(screen.getByRole('row', { name: /Auvergne-Rhône-Alpes/ })).toHaveTextContent('collectée par ses 2 départements : 01, 69');
  });

  it('32 : plus de jargon', async () => {
    await fiche();
    await userEvent.click(screen.getByRole('tab', { name: 'Configuration' }));
    expect(document.body.textContent).not.toMatch(/ETA|blacklist|req\/min/);
    expect(screen.getByText('Fin estimée')).toBeVisible();
  });

  it('9 : « Dupliquer » ouvre l’assistant sur cette collecte', async () => {
    const { router } = await fiche();
    await userEvent.click(screen.getByRole('tab', { name: 'Configuration' }));
    await clic('Dupliquer');
    await waitFor(() => expect(router.state.location.pathname).toBe('/collectes/new'));
    expect(router.state.location.search).toEqual({ copie: 7 });
  });
});

describe('lancer et reprendre', () => {
  // Le Rhône, choisi seul et dans sa région, ne compte qu'une fois.
  const DEUX = /2 départements, au plus 750 entreprises/;
  const EN_PAUSE = { ...COLLECTE, status: 'paused', paused_reason: 'manual', can_start: false, can_resume: true };

  it('« Lancer » annonce le nombre de départements, pas de zones', async () => {
    await fiche();
    await clic('Lancer');
    expect(fenetre().getByText(DEUX)).toBeVisible();
  });

  it.each([
    ['fiche', <CollecteDetailPage key="d" />, '/collectes/$collecteId', '/collectes/7'],
    ['liste', <CollectesListePage key="l" />, '/collectes', '/collectes'],
  ])('« Reprendre » demande d’abord, avec le nombre de départements (%s)', async (_nom, ecran, path, url) => {
    const recues = vi.fn();
    // La liste ne donne pas les départements d'une région : ils sont lus sur la fiche.
    const enListe = { ...EN_PAUSE, zones: EN_PAUSE.zones.map(({ type, code }) => ({ type, code })) };
    await renderScreen(ecran, { path, url, handlers: [OWNER, getJson('/collectes', { data: [enListe], meta: META }), getJson('/collectes/7', EN_PAUSE), getJson('/collectes/7/stats', {}),
      http.post(apiUrl('/collectes/7/resume'), () => { recues(); return HttpResponse.json(EN_PAUSE); })] });
    await clic('Reprendre');
    expect(fenetre().getByText('Reprendre cette collecte ?')).toBeVisible();
    expect(await fenetre().findByText(DEUX)).toBeVisible();
    await userEvent.click(fenetre().getByRole('button', { name: 'Laisser en pause' }));
    expect(recues).not.toHaveBeenCalled();
    await clic('Reprendre');
    await userEvent.click(fenetre().getByRole('button', { name: 'Reprendre la collecte' }));
    await waitFor(() => expect(recues).toHaveBeenCalledTimes(1));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
  });

  it('une collecte en échec faute d’étape dit pourquoi', async () => {
    await fiche([getJson('/collectes/7', { ...COLLECTE, status: 'failed', can_start: false, sans_etape: 'ZZ raison' })]);
    expect(screen.getByRole('alert')).toHaveTextContent('Rien à collecter. ZZ raison');
  });
});

describe('assistant de collecte', () => {
  it('9 : la copie reprend tous les réglages, et laisse de côté ce qui ne se collecte pas en le disant', async () => {
    const creation = recordPost('/collectes', { id: 8 });
    const zones = [...COLLECTE.zones, { type: 'city', code: '33063', label: 'ZZ Ville' }];
    await renderScreen(<CollecteNouvellePage />, {
      path: '/collectes/new', url: '/collectes/new?copie=7', landingRoutes: ['/collectes/$collecteId'],
      handlers: [OWNER, couverture(), getJson('/collectes/7', { ...COLLECTE, zones, scheduled_at: '2020-01-01T00:00:00Z' }), creation.handler],
    });
    expect(await screen.findByDisplayValue('Copie de ZZ Rhône')).toBeVisible();
    expect(screen.getByText(/ZZ Ville/)).toHaveTextContent('non repris');
    await userEvent.click(continuer());
    expect(await screen.findByText('2 zones sélectionnées')).toBeVisible();
    await userEvent.click(continuer());
    await userEvent.click(continuer());
    await clic('Créer en brouillon');
    await waitFor(() => expect(creation.bodies).toHaveLength(1));
    expect(creation.bodies[0]).toEqual({
      name: 'Copie de ZZ Rhône', description: 'ZZ note', sources: ['insee', 'france_travail'],
      zones: [{ type: 'department', code: '69' }, { type: 'region', code: '84' }],
      max_companies: 750, max_duration_minutes: 90, max_requests_per_minute: 12, per_source_limits: { insee: { daily: 40 } },
    });
  });

  it('9 : collecte à copier illisible : une erreur, jamais un assistant vide', async () => {
    await renderScreen(<CollecteNouvellePage />, { path: '/collectes/new', url: '/collectes/new?copie=7', handlers: [OWNER, couverture(), http.get(apiUrl('/collectes/7'), () => new HttpResponse(null, { status: 500 }))] });
    expect(await screen.findByRole('button', { name: 'Réessayer' })).toBeVisible();
    expect(screen.queryByPlaceholderText(/Prospection PME/)).toBeNull();
  });

  it('8 : une date passée bloque dès l’étape 1, et le minimum est à l’heure d’ici', async () => {
    await assistant();
    await nommer();
    await userEvent.click(screen.getByText('Planifier plus tard'));
    const date = screen.getByLabelText<HTMLInputElement>('Date et heure de démarrage');
    const ecart = new Date(date.min).getTime() - Date.now();
    expect(ecart).toBeGreaterThan(-60_000);
    expect(ecart).toBeLessThanOrEqual(60_000);

    fireEvent.change(date, { target: { value: '2020-01-01T10:00' } });
    expect(continuer()).toBeDisabled();
    expect(screen.getByText('Cette date est déjà passée : choisissez une date à venir.')).toBeVisible();
    fireEvent.change(date, { target: { value: '2099-01-01T10:00' } });
    expect(continuer()).toBeEnabled();
  });

  it('1, 2 et 18 : pas de villes, la région annonce ses départements, le nombre connu ne change pas d’un onglet à l’autre', async () => {
    await assistant();
    await nommer();
    await userEvent.click(continuer());
    expect(screen.queryByRole('tab', { name: 'Villes' }) ?? screen.queryByRole('button', { name: 'Villes' })).toBeNull();

    await userEvent.click(await screen.findByRole('button', { name: /75\s+Paris/ }));
    expect(await screen.findByText('~40 entreprises connues')).toBeVisible();
    await userEvent.click(screen.getByText('Régions'));
    expect(screen.getByText(/collectée département par département/)).toBeVisible();
    await screen.findByText('~64');
    expect(screen.getByText('~40 entreprises connues')).toBeVisible();

    // Le Rhône est déjà dans sa région : compté une fois, comme il sera collecté une fois.
    await userEvent.click(screen.getByRole('button', { name: /84\s+Auvergne/ }));
    await userEvent.click(screen.getByText('Départements'));
    await userEvent.click(screen.getByRole('button', { name: /69\s+Rhône/ }));
    expect(screen.getByText('~140 entreprises connues')).toBeVisible();
  });

  it('30 et 32 : rien n’est promis allumé, et plus de jargon', async () => {
    await assistant();
    await nommer();
    await userEvent.click(continuer());
    await userEvent.click(await screen.findByRole('button', { name: /75\s+Paris/ }));
    await userEvent.click(continuer());
    expect(document.body.textContent).not.toMatch(/toutes seules|automatiquement/);
    expect(screen.getByText(/selon ce qui est allumé sur le serveur/i)).toBeVisible();
    await userEvent.click(continuer());
    await clic(/Limites par source/);
    expect(document.body.textContent).not.toMatch(/blacklist|RPM|Daily|auto-pause|req\/min|Google Maps|Pages Jaunes/);
  });
});

describe('carte de France', () => {
  const carte = (url = '/coverage') => renderScreen(<CoveragePage />, {
    path: '/coverage', url, landingRoutes: ['/companies'],
    handlers: [OWNER, dynamicGet('/coverage', (_n, u) => ({ cells: u.searchParams.get('level') === 'region' ? REGIONS : [...DEPARTEMENTS, { code: '48', name: 'Lozère', region_code: '76', total: 0 }] })).handler, getJson('/coverage/next-zone', { zone: null })],
  });

  it('3 et 4 : un département sans entreprise se choisit ; plus de niveau « Villes »', async () => {
    await carte();
    await clic('zone 48');
    expect(await screen.findByText('Sélection')).toBeVisible();
    expect(screen.getByRole('button', { name: /Récupérer 100 entreprises/ })).toBeEnabled();
    expect(screen.queryByRole('button', { name: 'Villes' })).toBeNull();
  });

  it('31 : la carte dit que la liste ne compte pas pareil', async () => {
    await carte('/coverage?zone=69');
    expect(await screen.findByText(/compte par code postal/)).toBeVisible();
  });

  it('21 : le niveau et la zone restent dans l’adresse', async () => {
    const { router } = await carte();
    await clic('zone 69');
    await waitFor(() => expect(router.state.location.search).toEqual({ zone: '69' }));
    await clic('Régions');
    await waitFor(() => expect(router.state.location.search).toEqual({ niveau: 'region' }));
  });

  it('21 : une adresse gardée rouvre la même zone ; une zone inventée est ignorée', async () => {
    await carte('/coverage?niveau=region&zone=84');
    expect(await screen.findByText('Sélection')).toBeVisible();
    expect(screen.getByText(/choisissez le niveau « Départements »/)).toBeVisible();
  });
});
