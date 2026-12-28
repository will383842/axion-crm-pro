/** Presse, événements, étiquettes, notifications, affaires : suites. Données fictives. */
import { describe, expect, it } from 'vitest';
import { act, fireEvent, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { Toaster } from 'sonner';

import { NotificationsBell } from '@/components/layout/NotificationsBell';
import { AffairesPage } from '@/features/crm/affaires/AffairesPage';
import { nombreSaisi } from '@/features/crm/affaires/api';
import { FenetreCreerAffaire } from '@/features/crm/affaires/CreerAffaire';
import { EvenementsPage } from '@/features/evenements/EvenementsPage';
import { EnvoisPressePage } from '@/features/media/EnvoisPressePage';
import { JournalistesARattacherPage } from '@/features/media/JournalistesARattacherPage';
import { TagsManagerPage } from '@/features/tags/TagsManagerPage';
import { rechercheDeLaListe } from '@/hooks/useEtatListe';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, dynamicGet, getJson, http, HttpResponse, recordPost } from '../msw/handlers';

const clic = async (nom: string | RegExp) => userEvent.click(await screen.findByRole('button', { name: nom }));

describe('journalistes à rattacher', () => {
  const groupe = { media_raw: 'Gazette ZZ (brut)', nb_contacts: 1, pile: 'b', contacts: [], candidats: [{ id: 1, name: 'Gazette ZZ', city: null, similarite: 0.9 }] };
  const LISTE = getJson('/journalists/rattachement', { data: [groupe], meta: { total: 1, piles: { a: 0, b: 1, c: 0 } } });

  it('fiches rendues identiques : on les montre, puis « Rattacher quand même »', async () => {
    const corps: Array<{ force?: boolean }> = [];
    await renderScreen(<JournalistesARattacherPage />, { handlers: [LISTE, http.post(apiUrl('/journalists/rattachement'), async ({ request }) => {
      const c = (await request.json()) as { force?: boolean };
      corps.push(c);
      return c.force ? HttpResponse.json({ fiches_rattachees: 1, restant: 0 })
        : HttpResponse.json({ error: 'fusion_requise', message: 'ZZ explication', collisions: [{ fiche_id: 4, fiche_nom: 'Ana ZZ', existant_id: 9, existant_nom: 'Ana ZZ' }] }, { status: 409 });
    })] });
    await clic('Rattacher à ce média');
    const fenetre = within(await screen.findByRole('dialog'));
    expect(fenetre.getByText('ZZ explication')).toBeVisible();
    expect(fenetre.getByRole('link', { name: /fiche n° 9/ })).toHaveAttribute('href', '/journalists/9');
    await userEvent.click(fenetre.getByRole('button', { name: 'Rattacher quand même' }));
    await waitFor(() => { expect(corps).toHaveLength(2); });
    expect(corps[1]).toEqual({ media_raw: 'Gazette ZZ (brut)', media_id: 1, force: true });
  });

  it('candidats tous faux : la recherche libre reste possible', async () => {
    await renderScreen(<JournalistesARattacherPage />, { handlers: [LISTE] });
    await clic('Aucun ne convient : chercher un autre média');
    expect(screen.getByLabelText('Chercher un média')).toBeVisible();
  });
});

it('registre presse : la page suivante se lit, un filtre ramène à la première', async () => {
  const lues = dynamicGet('/presse/envois', () => ({ data: [{ id: 1, kind: 'press_followup', title: 'ZZ', cible: 'ZZ', cible_type: 'redaction', subject_type: 'media', subject_id: 1, redaction: 'ZZ' }], meta: { total: 120, per_page: 50, current_page: 1, last_page: 3 } }));
  await renderScreen(<EnvoisPressePage />, { path: '/presse/envois', handlers: [lues.handler] });
  await clic('Page suivante');
  await waitFor(() => { expect(lues.urls.at(-1)).toContain('page=2'); });
  await userEvent.click(screen.getByRole('radio', { name: 'LinkedIn' }));
  await waitFor(() => { expect(lues.urls.at(-1)).toContain('kind=linkedin_message'); });
  expect(new URL(lues.urls.at(-1) ?? '').searchParams.get('page')).toBe('1');
});

describe('événements, onglet « Organisateurs »', () => {
  const orga = { id: 1, denomination: 'ZZ Orga', city: null, entity_nature: null, email_generic: null, website: null };
  const monter = (corps: object) => renderScreen(<EvenementsPage />, { path: '/evenements', url: '/evenements?onglet=organisateurs', handlers: [getJson('/companies', corps)] });

  it('total pas encore compté : ni faux nombre, ni « Suivant » grisé', async () => {
    await monter({ data: [orga], meta: { total: null, suite: true } });
    await screen.findByText('ZZ Orga');
    expect(screen.queryByText(/^1 organisateur/)).toBeNull();
    expect(screen.getByRole('button', { name: 'Suivant' })).toBeEnabled();
  });
  it('lecture en échec : dite, jamais « Aucun organisateur »', async () => {
    await monter({ data: [], degraded: true, meta: { total: null } });
    expect(await screen.findByRole('button', { name: 'Réessayer' })).toBeVisible();
    expect(screen.queryByText('Aucun organisateur')).toBeNull();
  });
  it('le retour d’une fiche ramène au même onglet', async () => {
    await monter({ data: [orga], meta: { total: 1 } });
    await screen.findByText('ZZ Orga');
    expect(rechercheDeLaListe('/evenements')).toEqual({ onglet: 'organisateurs' });
  });
});

it('une étiquette créée à la main se renomme', async () => {
  const corps: unknown[] = [];
  const tag = { id: 3, slug: 'vip', name: 'VIP ZZ', color: 'slate', category: 'custom', kind: 'manual', description: null, companies_count: 2, updated_at: '2026-12-28T09:00:00+00:00' };
  await renderScreen(<TagsManagerPage />, { path: '/tags', handlers: [getJson('/tags', { data: [tag, { ...tag, id: 4, slug: 'auto', name: 'Auto ZZ', kind: 'auto' }], meta: {} }),
    http.put(apiUrl('/tags/3'), async ({ request }) => { corps.push(await request.json()); return HttpResponse.json({ data: tag }); })] });
  await clic('Renommer l’étiquette VIP ZZ');
  expect(screen.queryByRole('button', { name: 'Renommer l’étiquette Auto ZZ' })).toBeNull();
  const champ = within(screen.getByRole('dialog')).getByLabelText('Nom');
  await userEvent.clear(champ);
  await userEvent.type(champ, 'Fidèles ZZ');
  await clic('Renommer');
  await waitFor(() => { expect(corps).toEqual([{ name: 'Fidèles ZZ', updated_at: '2026-12-28T09:00:00+00:00' }]); });
});

it('ouvrir une notification la marque comme lue ; sans lien, un bouton le fait', async () => {
  const n = (id: string, action_url: string | null) => ({ id, type: 't', title: `ZZ ${id}`, body: null, action_url, read_at: null, created_at: '2026-12-28T09:00:00Z' });
  const lues: string[] = [];
  const { router } = await renderScreen(<NotificationsBell />, { landingRoutes: ['/collectes'], handlers: [getJson('/notifications', { data: [n('a', '/collectes'), n('b', null)], unread_count: 2 }),
    http.post(apiUrl('/notifications/:id/read'), ({ params }) => { lues.push(String(params['id'])); return HttpResponse.json({ ok: true }); })] });
  await clic(/^Notifications/);
  await clic('Marquer comme lue : ZZ b');
  await waitFor(() => { expect(lues).toEqual(['b']); });
  await userEvent.click(screen.getByRole('link', { name: /ZZ a/ }));
  await waitFor(() => { expect(lues).toEqual(['b', 'a']); });
  expect(router.state.location.pathname).toBe('/collectes');
});

describe('affaires', () => {
  const affaire = { id: '5', entreprise_id: null, entreprise: 'ZZ Bois', titre: null, montant: 100, chance: 10, etape: 'a_contacter', signature_prevue: null, raison_perte: null, rendez_vous: null, version: 'v' };
  it('« Annuler » envoie l’étape attendue ; changée entre-temps, l’écran dit pourquoi', async () => {
    const corps: unknown[] = [];
    await renderScreen(<><AffairesPage /><Toaster /></>, { path: '/affaires', handlers: [getJson('/crm/affaires', { aujourdhui: '2026-12-28', data: [affaire] }),
      http.patch(apiUrl('/crm/affaires/5'), async ({ request }) => {
        corps.push(await request.json());
        return corps.length === 1 ? HttpResponse.json(affaire) : HttpResponse.json({ error: 'etape_changee', message: 'ZZ déplacée depuis' }, { status: 409 });
      })] });
    await userEvent.selectOptions(await screen.findByLabelText('Déplacer ZZ Bois vers…'), 'contacte');
    await clic('Déplacer ZZ Bois');
    fireEvent.click(await screen.findByRole('button', { name: 'Annuler' })); // `sonner` capture le pointeur, que jsdom ne connaît pas
    await waitFor(() => { expect(corps).toEqual([{ etape: 'contacte' }, { etape: 'a_contacter', etape_attendue: 'contacte' }]); });
    expect(await screen.findByText('ZZ déplacée depuis')).toBeVisible();
  });

  it('un montant mal tapé n’est jamais envoyé comme vide', async () => {
    expect(['', '1 500,50 €', '1500.5', '1.500', 'abc', '-3'].map(nombreSaisi)).toEqual([null, 1500.5, 1500.5, undefined, undefined, undefined]);
    const cree = recordPost<{ montant: number }>('/crm/affaires', {});
    await renderScreen(<FenetreCreerAffaire entreprise={{ id: 1, nom: 'ZZ' }} onFermer={() => undefined} />, { handlers: [cree.handler] });
    const montant = await screen.findByLabelText(/Montant estimé/);
    await userEvent.type(montant, '12k');
    expect(screen.getByText(/Montant illisible/)).toBeVisible();
    expect(screen.getByRole('button', { name: 'Créer l’affaire' })).toBeDisabled();
    await userEvent.clear(montant);
    await userEvent.type(montant, '1 200,50');
    await act(async () => { await clic('Créer l’affaire'); });
    await waitFor(() => { expect(cree.bodies[0]?.montant).toBe(1200.5); });
  });
});
