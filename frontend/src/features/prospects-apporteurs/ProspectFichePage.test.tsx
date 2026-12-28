/** V2-09 — fiche prospect : verrou optimiste, téléphone vidé non envoyé, conflit 409 affiché, opposition, rattachement. Données inventées. */
import { describe, expect, it } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { server } from '../../../tests/msw/server';
import { renderScreen } from '../../../tests/helpers/renderScreen';
import { apiUrl } from '../../../tests/msw/handlers';
import { ProspectFichePage } from './ProspectFichePage';

const ID = '11111111-1111-4111-8111-111111111111';
const CIBLE = '22222222-2222-4222-8222-222222222222';
const fiche = { id: ID, site_id: 's', url: 'https://exemple.test/a', nom: 'Agent Test', telephone: '+33612345670', code_postal: null, departement: null, region: null,
  vu_sur_sites: 1, oppositions: [] as string[], sources: [], updated_at: '2026-12-22T08:00:00.000000Z' };
const ecran = () => renderScreen(<ProspectFichePage />, {
  path: '/prospects-apporteurs/$prospectId', url: `/prospects-apporteurs/${ID}`,
  landingRoutes: [{ path: '/prospects-apporteurs/$prospectId', element: <div data-testid="cible">fiche cible</div> }],
});
const lire = http.get(apiUrl(`/prospects-apporteurs/${ID}`), () => HttpResponse.json({ data: fiche }));

describe('ProspectFichePage', () => {
  it('le PUT porte updated_at, ne vide jamais le téléphone, affiche le conflit 409', async () => {
    const corps: Record<string, unknown>[] = [];
    server.use(lire, http.put(apiUrl(`/prospects-apporteurs/${ID}`), async ({ request }) => {
      corps.push((await request.json()) as Record<string, unknown>);
      return HttpResponse.json({ message: 'Conflit : la fiche a changé.' }, { status: 409 });
    }));
    await ecran();
    await userEvent.clear(await screen.findByLabelText('Téléphone'));
    await userEvent.type(screen.getByLabelText('Nom'), ' bis');
    await userEvent.click(screen.getByRole('button', { name: /Enregistrer la correction/ }));
    expect((await screen.findByRole('alert')).textContent).toContain('Conflit');
    expect(corps[0]).toEqual({ nom: 'Agent Test bis', updated_at: fiche.updated_at }); // pas de `telephone: null`
  });

  it('V2-04 : dit d’où vient chaque information et mène aux questions de la fiche', async () => {
    const o = { origine: 'collecte', site: 'site.exemple.test', url: 'https://site.exemple.test/a', passage_id: null, passage_le: null, vu_le: '2026-11-03T09:00:00Z', revu_le: '2026-11-03T09:00:00Z' };
    const rien = { site: null, url: null, vu_le: null, revu_le: null };
    server.use(http.get(apiUrl(`/prospects-apporteurs/${ID}`), () => HttpResponse.json({ data: { ...fiche, a_decider: 1, origines: [
      { ...o, champ: 'nom', valeur: 'Agent Test', retenue: true }, { ...o, champ: 'nom', valeur: 'Autre Test', retenue: false },
      { ...o, ...rien, champ: 'telephone', valeur: '+33612345670', retenue: true, origine: 'manuelle', vu_le: '2026-11-04T09:00:00Z' },
      { ...o, ...rien, champ: 'region', valeur: 'Région Test', retenue: true, origine: 'inconnue' }] } })));
    await ecran();
    const noms = await screen.findAllByTestId('origine-nom');
    expect(noms[0]?.textContent).toMatch(/^Nom : Agent TestVue sur site\.exemple\.test le/);
    expect(noms[1]?.textContent).toMatch(/autre valeur vue : Autre Test/);
    expect(screen.getByTestId('origine-telephone').textContent).toMatch(/Saisie à la main le/);
    expect(screen.getByTestId('origine-region').textContent).toMatch(/Origine non enregistrée/);
    expect(screen.getByRole('link', { name: /À vérifier : 1 question/ })).toHaveAttribute('href', `/prospects-apporteurs/a-verifier?prospect=${ID}`);
  });

  it('poser l’opposition envoie le canal', async () => {
    const canaux: unknown[] = [];
    server.use(lire, http.post(apiUrl(`/prospects-apporteurs/${ID}/opposition`), async ({ request }) => {
      canaux.push(await request.json());
      return HttpResponse.json({ data: { id: ID, oppositions: ['appel'] } });
    }));
    await ecran();
    await userEvent.click(await screen.findByLabelText('Poser l’opposition appel'));
    expect(canaux).toEqual([]); // rien avant la confirmation
    await userEvent.click(screen.getByRole('button', { name: 'Confirmer l’opposition' }));
    await waitFor(() => expect(canaux).toEqual([{ canal: 'appel' }]));
  });

  it('après Rattacher, ouvre la fiche cible (pas d’erreur 404)', async () => {
    let cherche: string | null = null;
    server.use(http.get(apiUrl('/prospects-apporteurs'), ({ request }) => {
      cherche = new URL(request.url).searchParams.get('q');
      return HttpResponse.json({ data: [{ ...fiche, id: ID, site_id: 's' }, { ...fiche, id: CIBLE, site_id: 's', nom: 'Fiche principale', telephone: '+33612345602', code_postal: '69000' }], sites: [{ id: 's', domaine: 'annuaire.exemple.test', total: 2 }], page: 1, limite: 9, total: 2 });
    }));
    server.use(lire, http.get(apiUrl(`/prospects-apporteurs/${CIBLE}`), () => HttpResponse.json({ data: { ...fiche, id: CIBLE, nom: 'Fiche principale' } })),
      http.post(apiUrl(`/prospects-apporteurs/${ID}/rattacher`), () => HttpResponse.json({ data: { id: CIBLE } })));
    const vue = await ecran();
    const champ = await screen.findByLabelText('Nom de l’autre fiche');
    await userEvent.type(champ, 'princ');
    const trouvees = await screen.findByRole('list', { name: 'Fiches trouvées' });
    expect(cherche).toBe('princ');
    expect(trouvees.querySelectorAll('li')).toHaveLength(1); // la fiche ouverte ne se propose pas à elle-même
    expect(trouvees).toHaveTextContent('+33612345602 · 69000 · annuaire.exemple.test');
    expect(screen.getByRole('button', { name: 'Rattacher' })).toBeDisabled(); // un nom tapé ne suffit pas : il faut choisir
    await userEvent.click(screen.getByRole('button', { name: /^Fiche principale/ }));
    await userEvent.click(screen.getByRole('button', { name: 'Rattacher' }));
    await waitFor(() => expect(vue.router.state.location.pathname).toBe(`/prospects-apporteurs/${CIBLE}`));
    expect(await screen.findByText('Fiche principale')).toBeTruthy(); // la cible s'affiche, aucune erreur
    expect(screen.queryByRole('alert')).toBeNull();
  });

  it('montre la dernière vue et « plus sur le site » avec sa date', async () => {
    server.use(http.get(apiUrl(`/prospects-apporteurs/${ID}`), () => HttpResponse.json({ data: { ...fiche, derniere_vue_le: '2026-12-10T09:00:00Z', absente_depuis: '2026-12-17T09:00:00Z' } })));
    await ecran();
    expect(await screen.findByText('Dernière vue le 10/12/2026')).toBeTruthy();
    expect(screen.getByText('N’est plus sur le site depuis le 17/12/2026')).toBeTruthy();
  });
});
