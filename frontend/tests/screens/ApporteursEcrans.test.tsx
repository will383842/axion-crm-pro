/**
 * V2-31 — « Apporteurs sous contrat » : liste et fiche en lecture. Fixtures FICTIVES.
 *
 * Gardes : identité, contrat et synchronisation s'affichent ; aucun onglet d'activité, aucun montant ;
 * « Resynchroniser » n'existe que pour le propriétaire ET quand VITE_CONSOLE_URL est une adresse http(s).
 */
import { afterEach, describe, expect, it, vi } from 'vitest';
import { screen, waitFor } from '@testing-library/react';

import { ApporteursPage } from '@/features/apporteurs/ApporteursPage';
import { ApporteurFichePage } from '@/features/apporteurs/ApporteurFichePage';
import { lienConsole } from '@/features/apporteurs/types';
import { renderScreen } from '../helpers/renderScreen';
import { getJson, getPending } from '../msw/handlers';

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

describe('Apporteurs sous contrat', () => {
  it('pendant la lecture : le dit, sans montrer un tableau vide', async () => {
    const { handler, release } = getPending('/crm/reseau-apporteurs', { data: [A], meta: { total: 1 } });
    await renderScreen(<ApporteursPage />, { path: '/apporteurs', consoleFeatures: 'open', handlers: [handler] });
    expect(await screen.findByRole('status', { name: 'Chargement des apporteurs' })).toBeVisible();
    expect(screen.queryByRole('table')).toBeNull();
    release();
    expect(await screen.findByRole('table')).toBeVisible();
  });

  it('la liste montre référence, type, statut et dates', async () => {
    await renderScreen(<ApporteursPage />, {
      path: '/apporteurs',
      consoleFeatures: 'open',
      handlers: [getJson('/crm/reseau-apporteurs', { data: [A], meta: { total: 1 } })],
    });
    await waitFor(() => expect(texte()).toContain('zz-ref-aaaa-0001'));
    expect(texte()).toContain('Société');
    expect(texte()).toContain('Actif');
    expect(texte()).not.toMatch(/commission|IBAN/i);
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
    expect(lienConsole('https://console.example.test', 'a/b')).toBe('https://console.example.test/apporteurs/a%2Fb');
  });
});
