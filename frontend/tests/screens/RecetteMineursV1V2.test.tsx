/** Recette V1-V2, défauts mineurs m1, m2, m4 à m9. Fixtures FICTIVES (dépôt public). */
import { afterEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, renderHook, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { SegmentContactsCarte } from '@/features/audiences/SegmentContactsCarte';
import { CollecteAssistantPage } from '@/features/collectes/CollecteAssistantPage';
import { JournalPage } from '@/features/crm-console/journal/JournalPage';
import { MediaListPage } from '@/features/media/MediaListPage';
import { ProspectsApporteursPage } from '@/features/prospects-apporteurs/ProspectsApporteursPage';
import { AuditLogsPage } from '@/features/rgpd/AuditLogsPage';
import { UsersPage } from '@/features/users/UsersPage';
import { useCleDeGeste } from '@/hooks/useCleDeGeste';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, dynamicGet, getJson, http, HttpResponse, ME_FIXTURE } from '../msw/handlers';

afterEach(() => { vi.restoreAllMocks(); });

describe('m1, m4, m8 : double clic', () => {
  it('la clé reste la même pour la même saisie, change avec elle, et repart à neuf une fois le geste terminé', () => {
    const { result } = renderHook(() => useCleDeGeste());
    const cle = (contenu: unknown) => result.current.pour(contenu).headers['Idempotency-Key'];
    const premiere = cle({ nom: 'A' });
    expect(premiere).toMatch(/^[A-Za-z0-9_:-]{8,128}$/); // ce que le serveur accepte
    expect(cle({ nom: 'A' })).toBe(premiere);
    expect(cle({ nom: 'B' })).not.toBe(premiere);
    const seconde = cle({ nom: 'A' });
    result.current.terminer();
    expect(cle({ nom: 'A' })).not.toBe(seconde);
  });

  it('segment de contacts : deux clics partent avec la même clé', async () => {
    const cles: (string | null)[] = [];
    await renderScreen(<SegmentContactsCarte />, { path: '/audiences/nouvelle', handlers: [
      http.post(apiUrl('/prospects-segments/apercu'), () => HttpResponse.json({ data: { canal: 'email', compte: 3, exclus: 0, correspondants: 3, partiel: false, prepare: false, appels_plus_tard: false } })),
      http.post(apiUrl('/prospects-segments'), ({ request }) => { cles.push(request.headers.get('Idempotency-Key')); return HttpResponse.json({ data: { id: 's1' } }, { status: 201 }); }),
    ] });
    await userEvent.type(screen.getByLabelText('Nom du segment'), 'Essai');
    await userEvent.click(screen.getByRole('button', { name: 'Aperçu' }));
    const creer = screen.getByRole('button', { name: 'Créer le segment de contacts' });
    await waitFor(() => expect(creer).toBeEnabled());
    act(() => { fireEvent.click(creer); fireEvent.click(creer); });
    await waitFor(() => expect(cles).toHaveLength(2));
    expect(cles[0]).toBeTruthy();
    expect(cles[1]).toBe(cles[0]);
  });
});

describe('m2 : assistant de collecte', () => {
  const ouvrir = () => renderScreen(<CollecteAssistantPage />, { path: '/collectes/nouvelle', landingRoutes: ['/collectes'], handlers: [getJson('/coverage', { cells: [] })] });

  it('saisie non enregistrée : quitter demande d’abord ; refuser garde la saisie', async () => {
    const demander = vi.spyOn(window, 'confirm').mockReturnValue(false);
    const vue = await ouvrir();
    const nom = await screen.findByPlaceholderText(/Prospection PME Paris IT/i);
    await userEvent.type(nom, 'Essai');
    await act(async () => { void vue.router.navigate({ to: '/collectes' }); await Promise.resolve(); });
    await waitFor(() => expect(demander).toHaveBeenCalledTimes(1));
    expect(nom).toHaveValue('Essai');
    expect(screen.queryByTestId('landing')).toBeNull();

    demander.mockReturnValue(true);
    await userEvent.click(screen.getByRole('button', { name: 'Annuler' }));
    expect(await screen.findByTestId('landing')).toBeVisible();
  });

  it('rien de saisi : on quitte sans question', async () => {
    const demander = vi.spyOn(window, 'confirm');
    await ouvrir();
    await userEvent.click(await screen.findByRole('button', { name: 'Annuler' }));
    expect(await screen.findByTestId('landing')).toBeVisible();
    expect(demander).not.toHaveBeenCalled();
  });
});

describe('m5, m6 : prospects', () => {
  const VIDE = { data: [], sites: [], page: 1, limite: 50, total: 0 };
  const UN = { ...VIDE, total: 1, data: [{ id: 'p1', site_id: 's1', url: null, nom: 'Agent Test', telephone: null, code_postal: null, departement: null, region: null }] };

  it('recherche sans résultat : le dit, et « Effacer la recherche » ramène la liste', async () => {
    const liste = dynamicGet('/prospects-apporteurs', (_n, url) => (url.searchParams.has('q') ? VIDE : UN));
    await renderScreen(<ProspectsApporteursPage />, { path: '/prospects-apporteurs', handlers: [liste.handler] });
    await screen.findByText('Agent Test');
    await userEvent.type(screen.getByLabelText('Recherche'), 'zzz');
    expect(await screen.findByText('Aucun prospect ne correspond')).toBeVisible();
    expect(screen.queryByText('Aucun prospect pour l’instant')).toBeNull();
    await userEvent.click(screen.getByRole('button', { name: 'Effacer la recherche' }));
    expect(await screen.findByText('Agent Test')).toBeVisible();
    expect(screen.getByLabelText('Recherche')).toHaveValue('');
  });

  it('sans filtre, une liste vide garde son explication', async () => {
    await renderScreen(<ProspectsApporteursPage />, { path: '/prospects-apporteurs', handlers: [getJson('/prospects-apporteurs', VIDE)] });
    expect(await screen.findByText('Aucun prospect pour l’instant')).toBeVisible();
  });

  it('export : appelle la route existante ; absent sans le droit d’exporter', async () => {
    let appels = 0;
    const handlers = [getJson('/prospects-apporteurs', UN), http.get(apiUrl('/prospects-apporteurs/export'), () => { appels += 1; return new HttpResponse('Nom\nAgent Test'); })];
    const vue = await renderScreen(<ProspectsApporteursPage />, { path: '/prospects-apporteurs', handlers });
    const bouton = () => screen.findByRole('button', { name: /Exporter tous les prospects/ });
    await waitFor(async () => expect(await bouton()).toBeEnabled());
    await userEvent.click(await bouton());
    await waitFor(() => expect(appels).toBe(1));
    vue.unmount();

    await renderScreen(<ProspectsApporteursPage />, { path: '/prospects-apporteurs', handlers: [...handlers, getJson('/auth/me', { ...ME_FIXTURE, roles: [], permissions: ['companies.view'] })] });
    await screen.findByText('Agent Test');
    expect(screen.queryByRole('button', { name: /Exporter/ })).toBeNull();
  });
});

describe('m7 : une panne de lecture (200, `degraded`) n’est jamais une liste vide', () => {
  it.each([
    ['médias', <MediaListPage key="m" />, '/media', /Aucun média/, { meta: { total: 0, last_page: 1 } }],
    ['journal des actions', <AuditLogsPage key="a" />, '/audit-logs', /Aucun journal/, {}],
    ['utilisateurs', <UsersPage key="u" />, '/users', /Aucun utilisateur/, {}],
  ])('%s', async (_nom, ecran, chemin, vide, plus) => {
    await renderScreen(ecran, { path: chemin, handlers: [getJson('/media/stats', { total: 0, avec_site_fiable: 0, avec_email: 0, top_type: null }), getJson(chemin, { data: [], ...plus, degraded: true })] });
    expect((await screen.findAllByRole('button', { name: /Réessayer/ }))[0]).toBeVisible();
    expect(document.body.textContent).not.toMatch(vide);
  });
});

describe('m9 : des mots, pas des codes', () => {
  it('journal du CRM : actions, fiches et détails en clair ; un code inconnu reste cherchable', async () => {
    const ligne = (id: number, action: string, type: string, details = {}) => ({ id, le: '2026-12-20T09:30:00Z', acteur: null, action, ressource: { type, id: '12' }, details });
    await renderScreen(<JournalPage />, { path: '/console/journal', consoleFeatures: 'open', handlers: [getJson('/users', { data: [] }), getJson('/crm/journal', { suivant: null, data: [
      ligne(1, 'liste_manuelle.creee', 'liste_manuelle', { par: 'Alice Exemple' }), ligne(2, 'audience.refreshed', 'audience', { member_count: 4, batch_id: 'lot-technique' }), ligne(3, 'zz.nouvelle', 'zz_type'),
    ] })] });
    const texte = (await screen.findByRole('table', { name: 'Journal du CRM' })).textContent;
    for (const mot of ['Liste créée', 'Liste 12', 'par : Alice Exemple', 'Segment mis à jour', 'Segment 12', 'membres : 4', 'Autre action (zz.nouvelle)', 'Élément 12']) expect(texte).toContain(mot);
    for (const code of ['liste_manuelle', 'audience', 'member_count', 'lot-technique', 'zz_type']) expect(texte).not.toContain(code);
  });

  it('journal des actions : la gravité dans les mots du filtre', async () => {
    await renderScreen(<AuditLogsPage />, { path: '/audit-logs', handlers: [getJson('/audit-logs', { data: [{ id: 1, event_type: 'POST', status_code: 500, created_at: '2026-12-20T09:30:00Z', current_hash: 'a'.repeat(64) }] })] });
    expect((await screen.findAllByRole('row')).at(-1)).toHaveTextContent('Critique');
    expect(document.body.textContent).not.toContain('critical');
  });
});
