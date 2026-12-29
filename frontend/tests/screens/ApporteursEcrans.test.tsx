/**
 * V2-31 — « Apporteurs » : liste et fiche en lecture. Fixtures FICTIVES.
 *
 * Gardes : identité, contrat et synchronisation s'affichent ; aucun onglet d'activité, aucun montant ;
 * « Resynchroniser » n'existe que pour le propriétaire ET quand VITE_CONSOLE_URL est une adresse http(s).
 */
import { afterEach, describe, expect, it, vi } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { ApporteursPage } from '@/features/apporteurs/ApporteursPage';
import { ApporteurFichePage } from '@/features/apporteurs/ApporteurFichePage';
import { lienConsole } from '@/features/apporteurs/types';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, getPending, http, HttpResponse } from '../msw/handlers';

const A = {
  id: '11111111-1111-1111-1111-111111111111',
  reference_externe: 'zz-ref-aaaa-0001',
  type: 'societe',
  statut: 'actif',
  contrat_signe_le: '2026-01-10',
  contrat_fin_le: null,
  emis_le: '2026-12-01T10:00:00Z',
  derniere_synchro_le: '2026-12-01T10:00:05Z',
  cree_le: '2026-12-01T10:00:05Z',
};

const texte = () => document.body.textContent ?? '';

afterEach(() => vi.unstubAllEnvs());

describe('Apporteurs', () => {
  it('pendant la lecture : le dit, sans montrer un tableau vide', async () => {
    const { handler, release } = getPending('/crm/reseau-apporteurs', { data: [A], meta: { total: 1 } });
    await renderScreen(<ApporteursPage />, { path: '/apporteurs', consoleFeatures: 'open', handlers: [handler] });
    expect(await screen.findByRole('status', { name: 'Chargement des apporteurs' })).toBeVisible();
    expect(screen.queryByRole('table')).toBeNull();
    release();
    expect(await screen.findByRole('table')).toBeVisible();
  });

  it('changement de filtre depuis une vue vide : le chargement, pas « Aucun apporteur »', async () => {
    let repondre = () => {};
    const attente = new Promise<void>((r) => { repondre = r; });
    await renderScreen(<ApporteursPage />, {
      path: '/apporteurs',
      consoleFeatures: 'open',
      handlers: [
        http.get(apiUrl('/crm/reseau-apporteurs'), async ({ request }) => {
          if (new URL(request.url).searchParams.get('etape') !== 'actif') return HttpResponse.json({ data: [], meta: { total: 0 } });
          await attente;
          return HttpResponse.json({ data: [A], meta: { total: 1 } });
        }),
      ],
    });
    expect(await screen.findByRole('heading', { name: /Aucun apporteur|Rien à afficher/ })).toBeVisible();
    await userEvent.click(screen.getByRole('button', { name: 'Actif' }));
    expect(await screen.findByRole('status', { name: 'Chargement des apporteurs' })).toBeVisible();
    expect(screen.queryByRole('heading', { name: /Aucun apporteur|Rien à afficher/ })).toBeNull();
    repondre();
    expect(await screen.findByText('Apporteur zz-ref-a')).toBeVisible();
  });

  it('sans nom ni étape (ancien message) : un titre court, et l’étape que dit le statut', async () => {
    await renderScreen(<ApporteursPage />, {
      path: '/apporteurs',
      consoleFeatures: 'open',
      handlers: [getJson('/crm/reseau-apporteurs', { data: [A], meta: { total: 1 } })],
    });
    await waitFor(() => expect(texte()).toContain('Apporteur zz-ref-a'));
    expect(screen.getByRole('row', { name: 'Apporteur zz-ref-a Actif 10/01/2026' })).toBeVisible();
    expect(texte()).not.toMatch(/commission|IBAN/i);
  });

  const huit = ['prospect', 'rendez_vous', 'contrat_envoye', 'contrat_signe', 'actif', 'suspendu', 'termine', 'sans_suite'].map((etape, i) => ({
    ...A, id: `id-${etape}`, reference_externe: `site:candidat:zz-${etape}`, etape, etape_le: `2026-12-0${i + 1}`, prenom: 'Zz', nom: etape.toUpperCase(), type: null, contrat_signe_le: null,
    statut: ['actif', 'suspendu', 'termine'].includes(etape) ? etape : 'en_attente',
  }));
  const serveur = (toutes: typeof huit) => {
    const demandes: string[] = [];
    const par_etape = Object.fromEntries(huit.map((a) => [a.etape, toutes.filter((x) => x.etape === a.etape).length]));
    return { demandes, handler: http.get(apiUrl('/crm/reseau-apporteurs'), ({ request }) => {
      const p = new URL(request.url).searchParams;
      demandes.push(p.toString());
      const data = toutes.filter((a) => (p.get('etape') === null ? a.etape !== 'sans_suite' : a.etape === p.get('etape')) && a.nom.toLowerCase().includes(p.get('q') ?? ''));
      return HttpResponse.json({ data, meta: { total: data.length, par_etape } });
    }) };
  };
  const DROIT = getJson('/config/features', { console_v2: true, universes: { business: true, vivier: false, apporteurs: true } });

  it('deux groupes séparés, étape en mots ; « sans suite » attend derrière son filtre, gardé dans l’adresse', async () => {
    const { handler } = serveur(huit);
    const { router } = await renderScreen(<ApporteursPage />, { path: '/apporteurs', handlers: [DROIT, handler] });
    const contrat = await screen.findByRole('region', { name: 'Sous contrat' });
    const [enCours, finis] = within(contrat).getAllByRole('table').map((t) => within(t).getAllByRole('row').slice(1).map((l) => l.textContent));
    expect(enCours).toEqual(['Zz ACTIFActif05/12/2026', 'Zz SUSPENDUSuspendu06/12/2026']);
    expect(finis).toEqual(['Zz TERMINEContrat terminé07/12/2026']);
    expect(within(contrat).getAllByRole('heading').map((h) => h.textContent)).toEqual(['Sous contrat 2', 'Contrats terminés 1']);
    expect(within(screen.getByRole('region', { name: 'Pas encore signé' })).getAllByRole('row')).toHaveLength(5);
    expect(texte()).not.toContain('Zz SANS_SUITE');
    expect(screen.getByRole('button', { name: 'Tous, sauf sans suite (7)' })).toHaveAttribute('aria-pressed', 'true');

    await userEvent.click(screen.getByRole('button', { name: 'Sans suite (1)' }));
    expect(await screen.findByRole('link', { name: 'Zz SANS_SUITE' })).toBeVisible();
    expect(screen.queryByRole('region', { name: 'Sous contrat' })).toBeNull();
    await waitFor(() => expect(router.state.location.href).toBe('/apporteurs?etape=sans_suite'));
  });

  it('un nom cherché part au serveur, jamais dans l’adresse', async () => {
    const { demandes, handler } = serveur(huit);
    const { router } = await renderScreen(<ApporteursPage />, { path: '/apporteurs', handlers: [DROIT, handler] });
    await userEvent.type(await screen.findByLabelText('Rechercher un nom ou une référence'), 'prospect');
    await waitFor(() => expect(screen.getAllByRole('row')).toHaveLength(2));
    expect(demandes.at(-1)).toContain('q=prospect');
    expect(router.state.location.href).not.toContain('prospect');
  });

  it('deux homonymes : leur référence les distingue', async () => {
    const [p, r] = huit as [(typeof huit)[0], (typeof huit)[0]];
    await renderScreen(<ApporteursPage />, { path: '/apporteurs', handlers: [DROIT, serveur([p, { ...r, nom: p.nom }]).handler] });
    expect(await screen.findByText(p.reference_externe)).toBeVisible();
    expect(screen.getByText(r.reference_externe)).toBeVisible();
  });

  it('deux homonymes, l’un actif et l’autre terminé : leur référence les distingue aussi', async () => {
    const actif = huit.find((a) => a.etape === 'actif')!;
    const termine = huit.find((a) => a.etape === 'termine')!;
    await renderScreen(<ApporteursPage />, { path: '/apporteurs', handlers: [DROIT, serveur([actif, { ...termine, nom: actif.nom }]).handler] });
    expect(await screen.findByText(actif.reference_externe)).toBeVisible();
    expect(screen.getByText(termine.reference_externe)).toBeVisible();
  });

  it('vide : dit pourquoi et quoi faire ; vide à cause des « sans suite » : les propose', async () => {
    const vue = await renderScreen(<ApporteursPage />, { path: '/apporteurs', handlers: [DROIT, serveur([]).handler] });
    expect(await screen.findByText(/La liste se remplit quand le site les envoie. À faire/)).toBeVisible();
    vue.unmount();
    await renderScreen(<ApporteursPage />, { path: '/apporteurs', handlers: [DROIT, serveur(huit.slice(7)).handler] });
    await userEvent.click(await screen.findByRole('button', { name: 'Voir les sans suite (1)' }));
    expect(await screen.findByRole('link', { name: 'Zz SANS_SUITE' })).toBeVisible();
  });

  it('la fiche d’une personne jamais signée et sans suite ne dit pas « terminé » ; un nom effacé est expliqué', async () => {
    await renderScreen(<ApporteurFichePage />, {
      path: '/apporteurs/$apporteurId', url: `/apporteurs/${A.id}`, consoleFeatures: 'open',
      handlers: [getJson(`/crm/reseau-apporteurs/${A.id}`, { data: { ...huit[7], prenom: null, nom: null, nom_efface: true } }), getJson('/auth/me', { roles: ['viewer'] })],
    });
    expect(await screen.findByText('Nom effacé à la demande de la personne.')).toBeVisible();
    expect(screen.getAllByText('Sans suite')).toHaveLength(2);
    expect(texte()).not.toMatch(/terminé/i);
  });

  it('la fiche : identité, contrat, synchronisation, sans onglet d’activité', async () => {
    await renderScreen(<ApporteurFichePage />, {
      path: '/apporteurs/$apporteurId',
      url: `/apporteurs/${A.id}`,
      consoleFeatures: 'open',
      handlers: [getJson(`/crm/reseau-apporteurs/${A.id}`, { data: A }), getJson('/auth/me', { roles: ['viewer'] })],
    });
    await waitFor(() => expect(texte()).toContain('Identité'));
    expect(texte()).toContain('Contrat');
    expect(texte()).toContain('Synchronisation');
    expect(screen.queryByRole('tab')).toBeNull();
    expect(texte()).not.toMatch(/Activité|commission/i);
    expect(screen.queryByText('Resynchroniser')).toBeNull();
  });

  it('« Resynchroniser » : propriétaire seul, et seulement avec VITE_CONSOLE_URL', async () => {
    vi.stubEnv('VITE_CONSOLE_URL', 'https://console.example.test/base');
    await renderScreen(<ApporteurFichePage />, {
      path: '/apporteurs/$apporteurId',
      url: `/apporteurs/${A.id}`,
      consoleFeatures: 'open',
      handlers: [getJson(`/crm/reseau-apporteurs/${A.id}`, { data: A }), getJson('/auth/me', { roles: ['owner'] })],
    });
    const lien = await screen.findByText('Resynchroniser');
    expect(lien.getAttribute('href')).toBe('https://console.example.test/base/apporteurs/zz-ref-aaaa-0001');
  });

  it('lienConsole : refuse une variable absente ou qui n’est pas http(s)', () => {
    expect(lienConsole(undefined, 'x')).toBeNull();
    expect(lienConsole('', 'x')).toBeNull();
    expect(lienConsole('javascript:alert(1)', 'x')).toBeNull();
    expect(lienConsole('pas une adresse', 'x')).toBeNull();
    expect(lienConsole('https://console.example.test', 'site:candidat:zz-0001')).toBeNull();
    expect(lienConsole('https://console.example.test', 'a/b')).toBe('https://console.example.test/apporteurs/a%2Fb');
  });
});
