/**
 * Suites de #1155, #1153 et #1159 : le droit de lire les apporteurs suit ce que le serveur annonce (menu, page, Ctrl+K), une
 * rubrique sans valeur n'est jamais « 0 », et un export refusé dit la raison du serveur. Fixtures FICTIVES.
 */
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { toast } from 'sonner';
import { afterEach, describe, expect, it, vi } from 'vitest';

import { GlobalSearch } from '@/components/ui/GlobalSearch';
import { ApporteursPage } from '@/features/apporteurs/ApporteursPage';
import { CompaniesListPage } from '@/features/companies/CompaniesListPage';
import { ExporterLaSelection } from '@/features/companies/export/ExporterLaSelection';
import { ObservabilityPage } from '@/features/observability/ObservabilityPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson } from '../msw/handlers';

const droits = (apporteurs?: boolean) =>
  getJson('/config/features', { console_v2: true, universes: { business: true, vivier: false, ...(apporteurs === undefined ? {} : { apporteurs }) } });
const REFUS_PAGE = 'La liste des apporteurs n’est pas accessible avec votre compte.';
const JAMAIS_RECU = /n'a encore été reçu/;

afterEach(() => vi.restoreAllMocks());

describe('droit de lire les apporteurs', () => {
  function liste(data: unknown[] = []) {
    const demandes: string[] = [];
    return { demandes, handler: http.get(apiUrl('/crm/reseau-apporteurs'), ({ request }) => { demandes.push(request.url); return HttpResponse.json({ data, meta: { total: data.length } }); }) };
  }

  it('page, sans le droit : elle le dit, jamais « aucun apporteur reçu »', async () => {
    const { handler } = liste();
    await renderScreen(<ApporteursPage />, { path: '/apporteurs', handlers: [droits(false), handler] });
    expect(await screen.findByText(REFUS_PAGE)).toBeInTheDocument();
    expect(screen.queryByText(JAMAIS_RECU)).toBeNull();
    expect(screen.queryByRole('group', { name: 'Filtrer par étape' })).toBeNull();
  });

  it('page, droit retiré depuis la dernière annonce : la liste dit elle-même le refus', async () => {
    const refus = getJson('/crm/reseau-apporteurs', { data: [], meta: { total: 0, lisible: false } });
    await renderScreen(<ApporteursPage />, { path: '/apporteurs', handlers: [droits(true), refus] });
    expect(await screen.findByText(REFUS_PAGE)).toBeInTheDocument();
    expect(screen.queryByText(JAMAIS_RECU)).toBeNull();
    expect(screen.queryByRole('group', { name: 'Filtrer par étape' })).toBeNull();
  });

  it('page, avec le droit : une liste vide est vraiment vide', async () => {
    await renderScreen(<ApporteursPage />, { path: '/apporteurs', handlers: [droits(true), liste().handler] });
    expect(await screen.findByText(JAMAIS_RECU)).toBeInTheDocument();
    expect(screen.queryByText(REFUS_PAGE)).toBeNull();
  });

  it.each([['non annoncé (ancien serveur)', droits()], ['illisible', http.get(apiUrl('/config/features'), () => new HttpResponse(null, { status: 500 }))]])(
    'page, droit %s : la liste vide n’est pas affirmée', async (_cas, features) => {
      const { demandes, handler } = liste();
      await renderScreen(<ApporteursPage />, { path: '/apporteurs', handlers: [features, handler] });
      expect(await screen.findByText(/Nous ne savons pas si votre compte/)).toBeInTheDocument();
      expect(demandes).toHaveLength(1);
      expect(screen.queryByText(JAMAIS_RECU)).toBeNull();
    });

  it.each([[true], [false]])('menu et Ctrl+K, droit %s : la page y est, ou n’y est pas', async (lisible) => {
    const vue = await renderScreen(<p>Contenu</p>, { path: '/companies', withLayout: true, handlers: [droits(lisible)], landingRoutes: ['/apporteurs'] });
    await waitFor(() => expect(vue.queryClient.getQueryState(['crm', 'features'])?.status).toBe('success'));
    await waitFor(() => expect(document.querySelector('a[href="/companies"]')).not.toBeNull());
    expect(document.querySelector('a[href="/apporteurs"]') !== null).toBe(lisible);
    vue.unmount();

    const recherche = await renderScreen(<GlobalSearch />, { handlers: [droits(lisible)], landingRoutes: ['/apporteurs'] });
    await userEvent.click(screen.getByRole('button', { name: 'Recherche globale' }));
    await waitFor(() => expect(recherche.queryClient.getQueryState(['crm', 'features'])?.status).toBe('success'));
    await userEvent.type(screen.getByPlaceholderText(/Chercher une page/), 'contrat');
    if (lisible) expect(await screen.findByText('Aller à Apporteurs')).toBeInTheDocument();
    else expect(screen.queryByText('Aller à Apporteurs')).toBeNull();
  });
});

describe('état des serveurs', () => {
  it('erreurs d’enrichissement et archivages illisibles : nommés, « — », jamais 0', async () => {
    await renderScreen(<ObservabilityPage />, {
      path: '/observability',
      handlers: [getJson('/observability/summary', { data: {
        waterfall_errors_24h: null, archive_reasons: null, hunter_quota_month: { used: 7, soft_limit: 1000, percent: 0.7 }, google_places_quota: null,
        audience_failures_7d: 3, recent_events: [], indisponibles: ['waterfall_errors_24h', 'archive_reasons', 'google_places_quota'],
      } })],
    });
    expect(await screen.findByText(/n’a pas pu lire : erreurs d’enrichissement, archivages, quota Google Places/)).toBeInTheDocument();
    expect(screen.getByText('7 / 1000')).toBeInTheDocument();
    expect(screen.queryByText('0')).toBeNull();
    expect(screen.queryByText('Aucun archivage enregistré.')).toBeNull();
    expect(screen.getByText('Les archivages n’ont pas pu être lus.')).toBeInTheDocument();
  });
});

describe('export des entreprises refusé', () => {
  const RAISON = 'Les oppositions n’ont pas pu être lues : l’export est refusé, aucun fichier n’est produit.';
  const refus = (corps: Record<string, unknown> | string, status: number) =>
    http.get(apiUrl('/companies/export'), () => (typeof corps === 'string' ? new HttpResponse(corps, { status }) : HttpResponse.json(corps, { status })));

  it.each([
    ['la raison du serveur', { error: 'oppositions_illisibles', message: RAISON }, 503, RAISON],
    ['un refus de droit, en français', { message: 'User does not have the right permissions.' }, 403, 'Vous n’avez pas les droits pour cette action.'],
    ['une réponse qui n’est pas du JSON', '<html>502</html>', 502, "Erreur lors de l'export"],
  ])('%s', async (_cas, corps, status, attendu) => {
    const erreur = vi.spyOn(toast, 'error');
    await renderScreen(<CompaniesListPage />, {
      path: '/companies', landingRoutes: ['/companies/$companyId'],
      handlers: [getJson('/auth/me', { roles: ['owner'] }), getJson('/companies', { data: [], meta: { total: 0, last_page: 1, current_page: 1, per_page: 100 } }), getJson('/tags', { data: [] }), getJson('/listes-manuelles', { data: [] }), refus(corps, status)],
    });
    await userEvent.click(await screen.findByRole('button', { name: 'Exporter' }));
    await waitFor(() => expect(erreur).toHaveBeenCalledWith(attendu));
  });

  it('« Exporter la sélection » dit la même raison', async () => {
    const erreur = vi.spyOn(toast, 'error');
    await renderScreen(<ExporterLaSelection ids={[1, 2]} />, { handlers: [refus({ message: RAISON }, 503)] });
    await userEvent.click(screen.getByRole('button', { name: 'Exporter la sélection' }));
    await waitFor(() => expect(erreur).toHaveBeenCalledWith(RAISON));
  });
});
