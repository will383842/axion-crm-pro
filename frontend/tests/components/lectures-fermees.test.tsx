/**
 * R1, R2 — ne plus demander ce que le compte n'a pas le droit de lire, ni ce que le serveur annonce fermé
 * (`/config/features`, `lectures`). Une vraie panne reste visible ; un ancien serveur, sans `lectures`, est sondé.
 */
import { describe, expect, it } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { HistoriqueOrigines } from '@/features/origines/HistoriqueOrigines';
import { OriginesPage } from '@/features/origines/OriginesPage';
import { FileLinkedinPage } from '@/features/prospection-linkedin/FileLinkedinPage';
import { FiltreReseau } from '@/features/envoi/creation/FiltreReseau';
import { useFileLinkedin } from '@/components/layout/useDrapeauxMenu';
import { apiUrl, getJson } from '../msw/handlers';
import { renderScreen } from '../helpers/renderScreen';

const LINKEDIN = '/prospection-linkedin/file';
const ORIGINES = '/crm/personnes/2/origines';
const VIDE = { prospects: [], raison: null, arret: false, restants: { jour: 0, semaine: 0 } };

function espion(chemin: string, statut: number, corps: unknown = {}) {
  const appels: string[] = [];
  return { appels, handler: http.get(apiUrl(chemin), ({ request }) => { appels.push(request.url); return HttpResponse.json(corps as never, { status: statut }); }) };
}
const features = (lectures?: Record<string, boolean>) => getJson('/config/features', { console_v2: true, universes: { business: true, vivier: false }, ...(lectures ? { lectures } : {}) });
const moi = (permissions: string[]) => getJson('/auth/me', { user: { id: 'u', current_workspace_id: 'ws' }, permissions });
function Menu() { return <p>LinkedIn : {String(useFileLinkedin())}</p>; }

async function attendreCalme(vue: Awaited<ReturnType<typeof renderScreen>>) {
  await waitFor(() => expect(vue.queryClient.isFetching()).toBe(0));
}

describe('R1 — menu LinkedIn', () => {
  it.each([
    ['rôle sans droit', ['companies.view'], { linkedin: true }, 0],
    ['module annoncé éteint', ['workspaces.manage'], { linkedin: false }, 0],
    ['module ouvert et droit', ['workspaces.manage'], { linkedin: true }, 1],
    ['ancien serveur, sans annonce', ['workspaces.manage'], undefined, 1],
  ] as const)('%s', async (_nom, droits, lectures, attendu) => {
    const e = espion(LINKEDIN, 200, VIDE);
    const vue = await renderScreen(<Menu />, { handlers: [features(lectures), moi([...droits]), e.handler] });
    await attendreCalme(vue);
    expect(e.appels).toHaveLength(attendu);
    expect(await screen.findByText(`LinkedIn : ${String(attendu === 1)}`)).toBeVisible();
  });

  it.each([
    ['Module éteint', ['workspaces.manage'], false],
    ['Accès réservé', ['companies.view'], true],
  ] as const)('écran ouvert à la main : « %s » sans rien demander', async (titre, droits, linkedin) => {
    const e = espion(LINKEDIN, 200, VIDE);
    await renderScreen(<FileLinkedinPage />, { handlers: [features({ linkedin }), moi([...droits]), e.handler] });
    expect(await screen.findByText(titre)).toBeVisible();
    expect(e.appels).toHaveLength(0);
  });
});

describe('R2 — origines', () => {
  it('lecture annoncée fermée : rien n’est demandé, sur la fiche comme sur l’écran', async () => {
    const e = espion(ORIGINES, 404);
    const a = espion('/crm/origines/apercu', 404);
    await renderScreen(<><HistoriqueOrigines personneId="2" integre /><OriginesPage /></>, { handlers: [features({ origines: false }), e.handler, a.handler] });
    expect(await screen.findByText(/Cet écran n’est pas disponible/)).toBeVisible();
    expect([...e.appels, ...a.appels]).toEqual([]);
  });

  it('assistant d’envoi : lecture annoncée fermée, rien n’est demandé et un filtre déjà posé reste signalé', async () => {
    const espions = ['reseau', 'mot', 'guide'].map((g) => espion(`/crm/origines/par-${g}`, 404));
    const vue = await renderScreen(<FiltreReseau reseaux={['linkedin']} modifier={() => {}} modifierContenu={() => {}} />, { handlers: [features({ origines: false }), ...espions.map((e) => e.handler)] });
    expect(await screen.findByText(/Filtre par réseau inactif/)).toBeVisible();
    await attendreCalme(vue);
    expect(espions.flatMap((e) => e.appels)).toEqual([]);
  });

  it('lecture ouverte mais en panne : l’erreur s’affiche', async () => {
    const e = espion(ORIGINES, 500);
    await renderScreen(<HistoriqueOrigines personneId="2" integre />, { handlers: [features({ origines: true }), e.handler] });
    expect(await screen.findByText('Impossible de charger cet écran')).toBeVisible();
  });
});
