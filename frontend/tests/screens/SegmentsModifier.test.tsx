/** Segments : figé ou mis à jour chaque nuit, modification sans perte, départements complets, confirmations. Données fictives. */
import { describe, expect, it } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { AudienceBuilderPage } from '@/features/audiences/AudienceBuilderPage';
import { AudienceDetailPage } from '@/features/audiences/AudienceDetailPage';
import { AudiencesListPage, type AudienceCriteria } from '@/features/audiences/AudiencesListPage';
import { PUCES_DE_DEPART, criteresDesPuces, memesCriteres, pucesDepuis, reunir } from '@/features/audiences/puces';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse, recordPost } from '../msw/handlers';

const segment = (plus: object = {}) => ({
  id: 7, name: 'Bâtiment ZZ', description: null, criteria: { all: [{ field: 'department_code', op: 'in', value: ['75'] }] }, is_active: true, auto_refresh: false,
  member_count: 12, refreshed_at: '2026-12-01T03:00:00Z', created_at: '2026-11-01T08:00:00Z', version: 'v-lue', ...plus,
});
const FICHE = '/audiences/$audienceId';
const NOUVEAU = '/audiences/new';
const GEO = getJson('/referentiels/geo', { regions: [], departments: [{ code: '01', name: 'Ain' }, { code: '75', name: 'Paris' }] });

function noterPut(corps: unknown[], versions: Array<string | null> = []) {
  return http.put(apiUrl('/audiences/7'), async ({ request }) => {
    corps.push(await request.json());
    versions.push(request.headers.get('If-Match'));
    return HttpResponse.json({ data: segment() });
  });
}

describe('un segment figé ne change pas sans qu’on le dise', () => {
  it('« Mettre à jour » dans la liste : on confirme que la liste gardée sera remplacée', async () => {
    const maj = recordPost('/audiences/7/refresh', { data: segment() });
    const { user } = { user: userEvent.setup() };
    await renderScreen(<AudiencesListPage />, { path: '/audiences', handlers: [getJson('/audiences', { data: [segment()] }), maj.handler] });
    expect(await screen.findByText('Liste figée')).toBeVisible();
    await user.click(screen.getByRole('button', { name: 'Mettre à jour' }));
    const fenetre = await screen.findByRole('dialog');
    expect(fenetre).toHaveTextContent(/liste gardée sera remplacée/);
    expect(maj.bodies).toHaveLength(0);
    await user.click(within(fenetre).getByRole('button', { name: 'Remplacer la liste' }));
    await waitFor(() => { expect(maj.bodies).toHaveLength(1); });
  });

  it('un segment mis à jour chaque nuit se met à jour sans question', async () => {
    const maj = recordPost('/audiences/7/refresh', { data: segment({ auto_refresh: true }) });
    await renderScreen(<AudiencesListPage />, { path: '/audiences', handlers: [getJson('/audiences', { data: [segment({ auto_refresh: true })] }), maj.handler] });
    await userEvent.click(await screen.findByRole('button', { name: 'Mettre à jour' }));
    await waitFor(() => { expect(maj.bodies).toHaveLength(1); });
  });

  it('« Désactiver » demande confirmation ; « Activer » non', async () => {
    const corps: unknown[] = [];
    await renderScreen(<AudiencesListPage />, { path: '/audiences', handlers: [getJson('/audiences', { data: [segment()] }), noterPut(corps)] });
    await userEvent.click(await screen.findByRole('button', { name: 'Actions' }));
    await userEvent.click(await screen.findByRole('menuitem', { name: 'Désactiver' }));
    const fenetre = await screen.findByRole('dialog');
    expect(corps).toHaveLength(0);
    await userEvent.click(within(fenetre).getByRole('button', { name: 'Désactiver' }));
    await waitFor(() => { expect(corps).toEqual([{ is_active: false }]); });
  });

  it('sur la fiche aussi, et la mise à jour de nuit s’allume après confirmation', async () => {
    const maj = recordPost('/audiences/7/refresh', { data: segment() });
    const corps: unknown[] = [];
    await renderScreen(<AudienceDetailPage />, {
      path: FICHE, url: '/audiences/7',
      handlers: [getJson('/audiences/7', { data: segment() }), getJson('/audiences/7/members', { data: [] }), maj.handler, noterPut(corps)],
    });
    await userEvent.click(await screen.findByRole('button', { name: 'Mettre à jour' }));
    expect(await screen.findByRole('dialog')).toHaveTextContent(/liste gardée sera remplacée/);
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Annuler' }));
    expect(maj.bodies).toHaveLength(0);

    await userEvent.click(screen.getByRole('checkbox', { name: 'Mise à jour chaque nuit' }));
    const fenetre = await screen.findByRole('dialog');
    expect(corps).toHaveLength(0);
    await userEvent.click(within(fenetre).getByRole('button', { name: 'Mettre à jour chaque nuit' }));
    await waitFor(() => { expect(corps).toEqual([{ auto_refresh: true }]); });
  });
});

describe('créer un segment', () => {
  it('la mise à jour de nuit se choisit, et tous les départements sont proposés', async () => {
    const cree = recordPost<{ auto_refresh: boolean; criteria: AudienceCriteria }>('/audiences', { data: segment() });
    await renderScreen(<AudienceBuilderPage />, { path: NOUVEAU, landingRoutes: [{ path: FICHE }], handlers: [GEO, cree.handler] });
    await userEvent.type(screen.getByPlaceholderText(/PME Île-de-France/), 'Ain ZZ');
    await userEvent.click(await screen.findByRole('button', { name: '01 Ain' }));
    const nuit = screen.getByRole('checkbox', { name: 'Mise à jour chaque nuit' });
    expect(nuit).not.toBeChecked();
    await userEvent.click(nuit);
    await userEvent.click(screen.getByRole('button', { name: 'Créer le segment' }));
    await waitFor(() => { expect(cree.bodies).toHaveLength(1); });
    expect(cree.bodies[0]?.auto_refresh).toBe(true);
    expect(cree.bodies[0]?.criteria.all).toContainEqual({ field: 'department_code', op: 'in', value: ['01'] });
  });

  it('les segments de commerciaux, que rien ne relit, ne se créent plus', async () => {
    await renderScreen(<AudienceBuilderPage />, { path: NOUVEAU, url: `${NOUVEAU}?type=contacts`, handlers: [GEO] });
    expect(await screen.findByRole('button', { name: 'Créer le segment' })).toBeInTheDocument();
    expect(screen.queryByText('Des commerciaux')).not.toBeInTheDocument();
    expect(screen.queryByTestId('segment-contacts')).not.toBeInTheDocument();
  });
});

describe('modifier un segment', () => {
  const INCONNUE = { field: 'enriched_at', op: 'gte', value: '2026-01-01' };

  it('garde ce que l’écran ne sait pas montrer, envoie la version lue, et seulement ce qui change', async () => {
    const corps: unknown[] = [];
    const versions: Array<string | null> = [];
    const lu = segment({ criteria: { all: [{ field: 'department_code', op: 'in', value: ['75'] }, INCONNUE] } });
    await renderScreen(<AudienceBuilderPage />, {
      path: NOUVEAU, url: `${NOUVEAU}?modifier=7`, landingRoutes: [{ path: FICHE }], handlers: [GEO, getJson('/audiences/7', { data: lu }), noterPut(corps, versions)],
    });
    expect(await screen.findByRole('heading', { name: 'Modifier le segment' })).toBeVisible();
    expect(await screen.findByDisplayValue('Bâtiment ZZ')).toBeVisible();
    expect(screen.getByRole('list', { name: 'Critères gardés tels quels' })).toHaveTextContent(/depuis le/);
    expect(screen.getByRole('button', { name: 'Enregistrer' })).toBeDisabled();

    await userEvent.click(await screen.findByRole('button', { name: '01 Ain' }));
    expect(screen.getByText(/La liste gardée ne change pas/)).toBeVisible();
    await userEvent.click(screen.getByRole('button', { name: 'Enregistrer' }));
    await waitFor(() => { expect(corps).toHaveLength(1); });
    expect(corps[0]).toEqual({ criteria: { all: [{ field: 'department_code', op: 'in', value: ['75', '01'] }, INCONNUE] } });
    expect(versions).toEqual(['v-lue']);
  });

  it('segment figé : le passer en mise à jour de nuit se confirme, et « Annuler » ne coche rien', async () => {
    const corps: unknown[] = [];
    await renderScreen(<AudienceBuilderPage />, {
      path: NOUVEAU, url: `${NOUVEAU}?modifier=7`, landingRoutes: [{ path: FICHE }], handlers: [GEO, getJson('/audiences/7', { data: segment() }), noterPut(corps)],
    });
    await screen.findByDisplayValue('Bâtiment ZZ');
    const nuit = () => screen.getByRole('checkbox', { name: 'Mise à jour chaque nuit' });
    await userEvent.click(nuit());
    expect(await screen.findByRole('dialog')).toHaveTextContent(/liste gardée sera remplacée dès cette nuit/);
    await userEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Annuler' }));
    await waitFor(() => { expect(screen.queryByRole('dialog')).not.toBeInTheDocument(); });
    expect(nuit()).not.toBeChecked();

    await userEvent.click(nuit());
    await userEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Mettre à jour chaque nuit' }));
    await waitFor(() => { expect(nuit()).toBeChecked(); });
    expect(corps).toHaveLength(0);
    await userEvent.click(screen.getByRole('button', { name: 'Enregistrer' }));
    await waitFor(() => { expect(corps).toEqual([{ auto_refresh: true }]); });
  });

  it('modifié ailleurs entre-temps : c’est dit, rien n’est écrasé', async () => {
    await renderScreen(<AudienceBuilderPage />, {
      path: NOUVEAU, url: `${NOUVEAU}?modifier=7`,
      handlers: [GEO, getJson('/audiences/7', { data: segment() }), http.put(apiUrl('/audiences/7'), () => HttpResponse.json({ error: 'version_conflict', message: 'x' }, { status: 409 }))],
    });
    const nom = await screen.findByDisplayValue('Bâtiment ZZ');
    await userEvent.type(nom, ' bis');
    await userEvent.click(screen.getByRole('button', { name: 'Enregistrer' }));
    expect(await screen.findByRole('button', { name: /Recharger/ })).toBeVisible();
    expect(nom).toHaveValue('Bâtiment ZZ bis');
  });
});

describe('puces : relire des critères ne perd rien', () => {
  const allerRetour = (c: AudienceCriteria) => { const { puces, reste } = pucesDepuis(c); return reunir(criteresDesPuces(puces), reste); };
  const CAS: Record<string, AudienceCriteria> = {
    'segment neuf': criteresDesPuces(PUCES_DE_DEPART),
    'toutes les puces': criteresDesPuces({
      ...PUCES_DE_DEPART, departments: ['01', '2A'], regions: ['84'], sizes: ['pme', '__sans_taille'], qualityMin: 55, hasEmail: true, tagsInput: 'vip, salon-2026',
      listesIncluses: ['4'], listesExclues: ['9'], pays: 'etranger', typesMedia: ['radio'], exclTypesMedia: ['television'],
    }),
    'segment presse': criteresDesPuces({ ...PUCES_DE_DEPART, audiencePresse: true, departments: ['69'], typesMedia: ['radio'] }),
    'deux fois la même colonne': { all: [{ field: 'department_code', op: 'in', value: ['01'] }, { field: 'department_code', op: 'in', value: ['02'] }] },
    'presse et statut mêlés': { all: [{ field: 'segment', op: 'eq', value: 'presse' }, { field: 'prospection_status', op: 'in', value: ['contacted'] }] },
    'groupe OU': { any: [{ field: 'region_code', op: 'in', value: ['84'] }, { field: 'tags', op: 'contains_any', value: ['vip'] }] },
    'inconnu et formes rares': { all: [{ field: 'department_code', op: 'eq', value: '75' }, { field: 'autre', op: 'x', value: null }], not: [{ field: 'tags', op: 'contains_any', value: ['vip'] }] },
  };
  it.each(Object.entries(CAS))('%s', (_nom, criteres) => {
    expect(memesCriteres(allerRetour(criteres), criteres)).toBe(true);
  });
  it('un segment créé ici se relit entièrement en puces', () => {
    expect(pucesDepuis(CAS['segment presse']!).reste).toEqual({});
    expect(pucesDepuis(CAS['segment neuf']!)).toEqual({ puces: PUCES_DE_DEPART, reste: {} });
  });
});
