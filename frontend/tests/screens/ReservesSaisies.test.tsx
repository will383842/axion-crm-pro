/**
 * Réserves t3 bis et t11 (bilan du 27/12) : la version LUE part avec l'enregistrement (réglages, liste, segment, secteur), et une
 * saisie non enregistrée n'est pas perdue sans question. Côté serveur : `backend/tests/Feature/ReservesSaisiesTest.php`.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { AudienceDetailPage } from '@/features/audiences/AudienceDetailPage';
import { NoteFiche } from '@/features/crm-console/fiche/NoteFiche';
import { PersonTimelinePage } from '@/features/crm-console/PersonTimelinePage';
import { ListeManuelleDetailPage } from '@/features/listes/ListeManuelleDetailPage';
import { SecteursPage } from '@/features/reglages/SecteursPage';
import { SettingsPage } from '@/features/settings/SettingsPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse } from '../msw/handlers';

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn(), info: vi.fn(), warning: vi.fn() } }));
const confirmer = vi.fn(() => false);
beforeEach(() => { confirmer.mockReset().mockReturnValue(false); vi.stubGlobal('confirm', confirmer); });
afterEach(() => { vi.unstubAllGlobals(); vi.restoreAllMocks(); });

const MOI = getJson('/auth/me', { user: { id: 'u', name: 'Moi' }, roles: ['owner'], permissions: ['companies.view', 'companies.update', 'workspaces.manage'] });
const MODIFIEE = /Cette fiche a été modifiée par quelqu’un d’autre/;

/** Un PUT toujours refusé pour version périmée ; rend les `If-Match` reçus. */
function conflit(chemin: string) {
  const recus: (string | null)[] = [];
  const handler = http.put(apiUrl(chemin), ({ request }) => {
    recus.push(request.headers.get('If-Match'));
    return HttpResponse.json({ error: 'version_conflict', message: 'x' }, { status: 409 });
  });
  return { recus, handler };
}

const SEGMENT = { id: 5, name: 'Segment', criteria: {}, member_count: 0, refreshed_at: null, is_active: true, auto_refresh: false, version: '"a1"' };
const APERCU = { data: { destinataires: 0, organisations: 0, organisations_avec_destinataire: 0, organisations_sans_destinataire: 0, par_type: { generique: 0, nominative: 0 }, adresses_partagees_entre_organisations: 0, doublons_evites: 0, exclues: {}, exclues_total: 0, ecartees_par_le_reglage: {}, ecartees_total: 0, lignes: [] } };

describe('t3 bis — la version lue part avec l’enregistrement', () => {
  it('réglages : au 409 la saisie reste, survit à un changement d’onglet, puis « Recharger » relit', async () => {
    const user = userEvent.setup();
    let espace = { id: 'w', name: 'Ancien', slug: 'w', cost_cap_eur: 50, settings: {}, version: '"v1"' };
    const put = conflit('/workspace');
    const { queryClient } = await renderScreen(<SettingsPage />, { handlers: [MOI, http.get(apiUrl('/workspace'), () => HttpResponse.json(espace)), put.handler] });
    await user.type(await screen.findByLabelText('Nom'), ' du soir');
    espace = { ...espace, name: 'Autre', version: '"v2"' };
    await queryClient.invalidateQueries({ queryKey: ['workspace'] });
    await user.click(screen.getByRole('tab', { name: /Mon compte/ }));
    await user.click(screen.getByRole('tab', { name: /Mon entreprise/ }));
    expect(screen.getByLabelText('Nom')).toHaveValue('Ancien du soir');
    await user.click(screen.getByRole('button', { name: 'Enregistrer' }));
    expect(await screen.findByText(MODIFIEE)).toBeInTheDocument();
    expect(put.recus).toEqual(['"v1"']);
    expect(screen.getByLabelText('Nom')).toHaveValue('Ancien du soir');
    await user.click(screen.getByRole('button', { name: 'Recharger la fiche' }));
    await waitFor(() => expect(screen.getByLabelText('Nom')).toHaveValue('Autre'));
    expect(screen.queryByText(MODIFIEE)).not.toBeInTheDocument();
  });

  it('segment : relecture en panne après un refus, « Recharger » garde la saisie et l’alerte', async () => {
    const user = userEvent.setup();
    const put = conflit('/audiences/5');
    let lectures = 0;
    let panne = false;
    await renderScreen(<AudienceDetailPage />, {
      path: '/audiences/$audienceId', url: '/audiences/5',
      handlers: [
        MOI,
        http.get(apiUrl('/audiences/5'), () => {
          lectures += 1;
          return panne ? HttpResponse.error() : HttpResponse.json({ data: SEGMENT });
        }),
        getJson('/audiences/5/members', { data: [] }),
        getJson('/audiences/5/destinataires', APERCU),
        put.handler,
      ],
    });
    await user.click(await screen.findByRole('tab', { name: /Destinataires/ }));
    const autreChoix = within(await screen.findByRole('group', { name: 'Réglage des destinataires' })).getAllByRole('radio', { checked: false })[0]!;
    await user.click(autreChoix);
    await user.click(screen.getByRole('button', { name: 'Enregistrer le réglage' }));
    expect(await screen.findByText(MODIFIEE)).toBeInTheDocument();
    panne = true;
    const deja = lectures;
    await user.click(screen.getByRole('button', { name: 'Recharger la fiche' }));
    await waitFor(() => expect(lectures).toBeGreaterThan(deja));
    await new Promise((r) => setTimeout(r, 100));
    expect(screen.getByText(MODIFIEE)).toBeInTheDocument();
    expect(autreChoix).toBeChecked();
  });

  it('réglages : « Recharger » relit sans renvoyer d’enregistrement', async () => {
    const user = userEvent.setup();
    const put = conflit('/workspace');
    let lectures = 0;
    await renderScreen(<SettingsPage />, {
      handlers: [MOI, http.get(apiUrl('/workspace'), () => {
        lectures += 1;
        return HttpResponse.json({ id: 'w', name: 'Ancien', slug: 'w', cost_cap_eur: 50, settings: {}, version: '"v1"' });
      }), put.handler],
    });
    await user.type(await screen.findByLabelText('Nom'), ' neuf');
    await user.click(screen.getByRole('button', { name: 'Enregistrer' }));
    expect(await screen.findByText(MODIFIEE)).toBeInTheDocument();
    // L'alerte est sortie du formulaire : sans marge haute, elle touche « Enregistrer ».
    expect(screen.getByRole('alert').parentElement).toHaveClass('mt-4');
    const deja = lectures;
    await user.click(screen.getByRole('button', { name: 'Recharger la fiche' }));
    await waitFor(() => expect(lectures).toBeGreaterThan(deja));
    await new Promise((r) => setTimeout(r, 100));
    expect(put.recus).toHaveLength(1);
  });

  it('liste : renommer envoie la version lue à l’ouverture', async () => {
    const user = userEvent.setup();
    const put = conflit('/listes-manuelles/3');
    await renderScreen(<ListeManuelleDetailPage />, {
      path: '/listes/$listeId', url: '/listes/3',
      handlers: [
        MOI,
        getJson('/listes-manuelles/3', { data: { id: 3, nom: 'Salon', description: null, organisations: 0, personnes: 0, version: '"l1"' } }),
        getJson('/listes-manuelles/3/membres', { data: [], meta: { total: 0 } }),
        put.handler,
      ],
    });
    await user.click(await screen.findByRole('button', { name: 'Renommer' }));
    await user.type(screen.getByLabelText('Nom'), ' 2');
    await user.click(screen.getByRole('button', { name: 'Enregistrer' }));
    expect(await screen.findByText(MODIFIEE)).toBeInTheDocument();
    expect(put.recus).toEqual(['"l1"']);
    expect(screen.getByLabelText('Nom')).toHaveValue('Salon 2');
  });

  it('segment : le réglage des destinataires envoie la version lue', async () => {
    const user = userEvent.setup();
    const put = conflit('/audiences/5');
    await renderScreen(<AudienceDetailPage />, {
      path: '/audiences/$audienceId', url: '/audiences/5',
      handlers: [
        MOI,
        getJson('/audiences/5', { data: SEGMENT }),
        getJson('/audiences/5/members', { data: [] }),
        getJson('/audiences/5/destinataires', APERCU),
        put.handler,
      ],
    });
    await user.click(await screen.findByRole('tab', { name: /Destinataires/ }));
    await user.click(await screen.findByRole('button', { name: 'Enregistrer le réglage' }));
    expect(await screen.findByText(MODIFIEE)).toBeInTheDocument();
    expect(put.recus).toEqual(['"a1"']);
  });

  it('secteurs : renommer envoie la version de la ligne', async () => {
    const user = userEvent.setup();
    const put = conflit('/reglages/secteurs/btp');
    await renderScreen(<SecteursPage />, { handlers: [getJson('/reglages/secteurs', [{ code: 'btp', libelle: 'Bâtiment', actif: true, version: '"s1"' }]), put.handler] });
    await user.click(await screen.findByRole('button', { name: 'Renommer' }));
    await user.type(screen.getByLabelText('Nom de Bâtiment'), ' 2');
    await user.click(screen.getByRole('button', { name: 'Enregistrer' }));
    expect(await screen.findByText(MODIFIEE)).toBeInTheDocument();
    expect(put.recus).toEqual(['"s1"']);
    expect(screen.getByLabelText('Nom de Bâtiment')).toHaveValue('Bâtiment 2');
  });
});

describe('t11 — une saisie n’est pas perdue sans question', () => {
  it('note : Échap demande ; refusé, le texte reste ; accepté, la fenêtre se ferme ; vide, sans question', async () => {
    const user = userEvent.setup();
    await renderScreen(<NoteFiche personKey={'a'.repeat(64)} />);
    await user.click(screen.getByRole('button', { name: 'Ajouter une note' }));
    await user.type(screen.getByLabelText('Note'), 'Longue note');
    await user.keyboard('{Escape}');
    expect(confirmer).toHaveBeenCalledTimes(1);
    expect(screen.getByLabelText('Note')).toHaveValue('Longue note');
    confirmer.mockReturnValue(true);
    await user.keyboard('{Escape}');
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Ajouter une note' }));
    await user.keyboard('{Escape}');
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    expect(confirmer).toHaveBeenCalledTimes(2);
  });

  it('note d’appel : « Annuler » demande avant de perdre le compte rendu', async () => {
    const user = userEvent.setup();
    const cle = 'a'.repeat(64);
    await renderScreen(<PersonTimelinePage />, {
      path: '/console/personnes/$personKey', url: `/console/personnes/${cle}`, consoleFeatures: 'open',
      handlers: [MOI, getJson(`/crm/persons/${cle}/timeline`, {
        person_key: cle, data: [], subjects: [], universes: { business: { accessible: true, exists: true }, vivier: { accessible: false, exists: false } },
        fiche: { contact_id: 7, first_name: 'Alice', last_name: 'Durandal', email: 'alice@example.test', fonction: '', etape: 'nouveau', provenance: 'site', retire_le: null, droit_ecrire: { verdict: 'prudence', raison: 'x' }, envois: [], rappel_le: null, rappel_note: null },
      })],
    });
    await user.click(await screen.findByRole('button', { name: 'Noter un appel' }));
    const fenetre = screen.getByRole('dialog');
    await user.type(within(fenetre).getByLabelText('Compte rendu'), 'Rappeler lundi');
    await user.click(within(fenetre).getByRole('button', { name: 'Annuler' }));
    expect(confirmer).toHaveBeenCalledTimes(1);
    expect(within(fenetre).getByLabelText('Compte rendu')).toHaveValue('Rappeler lundi');
  });

  it('réglages : changer de page demande ; sans saisie, non', async () => {
    const user = userEvent.setup();
    const { router } = await renderScreen(<SettingsPage />, {
      path: '/settings', landingRoutes: ['/users'],
      handlers: [MOI, getJson('/workspace', { id: 'w', name: 'Ancien', slug: 'w', cost_cap_eur: 50, settings: {} })],
    });
    await user.type(await screen.findByLabelText('Nom'), ' neuf');
    await user.click(screen.getByRole('tab', { name: /Utilisateurs/ }));
    await user.click(screen.getByRole('link', { name: /Gérer les utilisateurs/ }));
    expect(confirmer).toHaveBeenCalledTimes(1);
    expect(router.state.location.pathname).toBe('/settings');
    confirmer.mockReturnValue(true);
    await user.click(screen.getByRole('link', { name: /Gérer les utilisateurs/ }));
    await waitFor(() => expect(router.state.location.pathname).toBe('/users'));
  });
});
