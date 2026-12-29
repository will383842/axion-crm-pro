/** A10 — provenances venues d'un tiers, sur la fiche contact, pour le propriétaire seulement. Données FICTIVES. */
import { describe, expect, it } from 'vitest';
import { screen, within } from '@testing-library/react';
import { http, HttpResponse } from 'msw';

import { PersonTimelinePage } from '@/features/crm-console/PersonTimelinePage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson } from '../msw/handlers';

const CLE = 'c'.repeat(64);
const FICHE = {
  contact_id: 42, first_name: 'Zoe', last_name: 'Martin', email: 'zoe@societe-a.example', fonction: '', organisation: 'ZZ Entreprise A',
  etape: 'client', provenance: 'manuel', retire_le: null, droit_ecrire: { verdict: 'prudence', raison: 'verifier_avant_envoi' },
  envois: [], rappel_le: null, rappel_note: null, ecart: null, efface: false,
};
const LIGNE = { id: 1, origine: 'apporteur', reference_externe: 'REF-ZZ-1', information_tiers_version: 'information-article-14/v3', information_tiers_numero: 3, information_suffisante: false, derniere_sequence: 2, recu_le: '2026-12-01T09:00:00Z', created_at: null, updated_at: null };

async function monter(roles: string[]) {
  const appels: string[] = [];
  await renderScreen(<PersonTimelinePage />, {
    path: '/console/personnes/$personKey', url: `/console/personnes/${CLE}`, consoleFeatures: 'open',
    handlers: [
      getJson('/auth/me', { roles, permissions: ['companies.view'] }),
      getJson(`/crm/persons/${CLE}/timeline`, { person_key: CLE, universes: { business: { accessible: true, exists: true }, vivier: { accessible: false, exists: false } }, subjects: [], data: [], fiche: FICHE }),
      getJson(`/crm/persons/${CLE}/chronologie`, { data: [], suivant: null }),
      http.get(apiUrl('/crm/contacts/:id/provenances-tiers'), ({ params }) => { appels.push(String(params['id'])); return HttpResponse.json({ data: [LIGNE], version_minimale: 5 }); }),
    ],
  });
  await screen.findByText('Identité');
  return appels;
}

describe('Fiche contact : provenances d’un tiers', () => {
  it('le propriétaire voit qui a apporté la personne et si l’information donnée suffit', async () => {
    const appels = await monter(['owner']);
    const bloc = await screen.findByRole('region', { name: 'Apportée par un tiers' });
    expect(await within(bloc).findByText(/REF-ZZ-1/)).toBeVisible();
    expect(bloc).toHaveTextContent('Apporteur');
    expect(bloc).toHaveTextContent('01/12/2026');
    expect(bloc).toHaveTextContent('Information de la personne insuffisante');
    expect(appels).toEqual(['42']);
  });

  it.each([[['admin']], [['operator']], [[]]])('pour le rôle %j : ni bloc ni appel', async (roles) => {
    const appels = await monter(roles);
    await new Promise((r) => setTimeout(r, 50));
    expect(screen.queryByRole('region', { name: 'Apportée par un tiers' })).toBeNull();
    expect(appels).toEqual([]);
  });
});
