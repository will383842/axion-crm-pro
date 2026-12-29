/** Segments : « Mettre à jour » et le réglage de nuit envoient la version lue (`If-Match`) ; un refus 409 se lit. Données fictives. */
import { describe, expect, it, vi } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { AudienceDetailPage } from '@/features/audiences/AudienceDetailPage';
import { AudiencesListPage } from '@/features/audiences/AudiencesListPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse } from '../msw/handlers';

const notes = vi.hoisted(() => ({ succes: vi.fn(), erreur: vi.fn() }));
vi.mock('sonner', () => ({ toast: { success: notes.succes, error: notes.erreur } }));

const segment = (plus: object = {}) => ({
  id: 7, name: 'Segment fictif', description: null, criteria: { all: [] }, is_active: true, auto_refresh: true,
  member_count: 3, refreshed_at: new Date().toISOString(), created_at: '2026-01-01T00:00:00Z', version: '"v1"', ...plus,
});
const versions: (string | null)[] = [];
const note = (statut: number) => ({ request }: { request: Request }) => {
  versions.push(request.headers.get('If-Match'));
  return HttpResponse.json(statut === 200 ? { data: segment() } : { error: 'version_conflict', message: 'x' }, { status: statut });
};
const liste = (statut: number) => renderScreen(<AudiencesListPage />, {
  path: '/audiences', handlers: [http.post(apiUrl('/audiences/7/refresh'), note(statut)), getJson('/audiences', { data: [segment()] })],
});
const fiche = (statut: number) => renderScreen(<AudienceDetailPage />, {
  path: '/audiences/$audienceId', url: '/audiences/7', handlers: [
    http.post(apiUrl('/audiences/7/refresh'), note(statut)), http.put(apiUrl('/audiences/7'), note(statut)),
    getJson('/audiences/7', { data: segment() }), getJson('/audiences/7/members', { data: [] }),
  ],
});
const CONFLIT = 'Ce segment a été modifié entre-temps. Vérifiez-le, puis recommencez.';

describe('segments : la version lue part avec le geste', () => {
  it.each([['liste', liste], ['fiche', fiche]])('%s : « Mettre à jour » envoie If-Match', async (_nom, rendre) => {
    versions.length = 0;
    await rendre(200);
    await userEvent.click(await screen.findByRole('button', { name: 'Mettre à jour' }));
    await waitFor(() => { expect(versions).toEqual(['"v1"']); });
  });

  it.each([['liste', liste], ['fiche', fiche]])('%s : 409 dit en clair', async (_nom, rendre) => {
    notes.erreur.mockClear();
    await rendre(409);
    await userEvent.click(await screen.findByRole('button', { name: 'Mettre à jour' }));
    await waitFor(() => { expect(notes.erreur).toHaveBeenCalledWith(CONFLIT); });
  });

  it('fiche : le réglage de nuit envoie If-Match', async () => {
    versions.length = 0;
    await fiche(200);
    await userEvent.click(await screen.findByRole('checkbox', { name: 'Mise à jour chaque nuit' }));
    await waitFor(() => { expect(versions).toEqual(['"v1"']); });
  });
});
