/** Segments : le mot « segment » partout, et la nuit manquée dite clairement (liste et fiche). Données fictives. */
import { afterEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { HttpHandler } from 'msw';

import { AlerteMiseAJour } from '@/features/audiences/AlerteMiseAJour';
import { AudienceBuilderPage } from '@/features/audiences/AudienceBuilderPage';
import { AudienceDetailPage } from '@/features/audiences/AudienceDetailPage';
import { AudiencesListPage } from '@/features/audiences/AudiencesListPage';
import { nuitManquee } from '@/features/audiences/listeAudiences';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse } from '../msw/handlers';

const notes = vi.hoisted(() => ({ succes: vi.fn() }));
vi.mock('sonner', () => ({ toast: { success: notes.succes, error: vi.fn() } }));

const ilYa = (heures: number) => new Date(Date.now() - heures * 3_600_000).toISOString();
const segment = (plus: object = {}) => ({
  id: 7, name: 'Segment fictif', description: null, criteria: { all: [] }, is_active: true, auto_refresh: true,
  member_count: 3, refreshed_at: ilYa(31), created_at: ilYa(500), ...plus,
});
const MANQUEE = /La mise à jour de cette nuit n’a pas eu lieu/;
const liste = (s: object, plus: HttpHandler[] = []) => renderScreen(<AudiencesListPage />, { path: '/audiences', handlers: [...plus, getJson('/audiences', { data: [s] })] });
const fiche = (s: object, plus: HttpHandler[] = []) => renderScreen(<AudienceDetailPage />, {
  path: '/audiences/$audienceId', url: '/audiences/7', handlers: [...plus, getJson('/audiences/7', { data: s }), getJson('/audiences/7/members', { data: [] })],
});

describe('nuit manquée', () => {
  it.each([
    ['31 h', {}, true],
    ['29 h', { refreshed_at: ilYa(29) }, false],
    ['jamais, créé il y a longtemps', { refreshed_at: null }, true],
    ['jamais, créé il y a une heure', { refreshed_at: null, created_at: ilYa(1) }, false],
    ['inactif', { is_active: false }, false],
    ['mis à jour à la main', { auto_refresh: false }, false],
  ])('%s', (_cas, plus, attendu) => {
    expect(nuitManquee(segment(plus))).toBe(attendu);
  });

  it.each([['liste', liste], ['fiche', fiche]])('la %s le dit, avec la date de la dernière', async (_nom, rendre) => {
    const s = segment({ refreshed_at: '2026-01-15T12:00:00Z' });
    await rendre(s);
    expect((await screen.findByText(MANQUEE)).closest('p')).toHaveTextContent('Dernière mise à jour : 15 janvier 2026');
  });

  it.each([['liste', liste], ['fiche', fiche]])('la %s se tait quand la nuit a eu lieu', async (_nom, rendre) => {
    await rendre(segment({ refreshed_at: ilYa(5) }));
    expect((await screen.findAllByText('Segment fictif')).length).toBeGreaterThan(0);
    expect(screen.queryByText(MANQUEE)).not.toBeInTheDocument();
  });
});

describe('grand segment : la date est vidée pendant le calcul', () => {
  const FAUX = /n’a pas eu lieu|jamais|pas encore faite/i;
  const CONNUE = '2026-01-15T12:00:00Z';
  const ecrans = [['liste', liste], ['fiche', fiche]] as const;

  it.each(ecrans)('la %s, calcul en cours : « Mise à jour en cours », aucune phrase fausse', async (_nom, rendre) => {
    const { container } = await rendre(segment({ refreshed_at: null, calcul_en_cours_depuis: ilYa(1), derniere_mise_a_jour_connue: CONNUE }));
    expect(await screen.findByText(/^Mise à jour en cours/)).toBeVisible();
    expect(container.textContent).not.toMatch(FAUX);
  });

  it.each(ecrans)('la %s, calcul commencé il y a plus de 3 h : dit qu’il n’est pas terminé', async (_nom, rendre) => {
    const { container } = await rendre(segment({ refreshed_at: null, calcul_en_cours_depuis: ilYa(4), derniere_mise_a_jour_connue: null }));
    expect(await screen.findByText(/pas encore terminée/)).toBeVisible();
    expect(container.textContent).not.toMatch(FAUX);
  });

  it.each(ecrans)('la %s, calcul coupé : la dernière date connue', async (_nom, rendre) => {
    const { container } = await rendre(segment({ refreshed_at: null, calcul_en_cours_depuis: null, derniere_mise_a_jour_connue: CONNUE }));
    expect((await screen.findByText(/n’est pas allée au bout/)).closest('p')).toHaveTextContent(/nombre de membres n’est pas définitif.*15 janvier 2026/);
    expect(container.textContent).not.toMatch(FAUX);
  });

  it.each(ecrans)('la %s, calcul coupé sans trace : la date n’est pas connue', async (_nom, rendre) => {
    const { container } = await rendre(segment({ refreshed_at: null, calcul_en_cours_depuis: null, derniere_mise_a_jour_connue: null }));
    expect(await screen.findByText(/La date de la dernière mise à jour n’est pas connue/)).toBeVisible();
    expect(container.textContent).not.toMatch(FAUX);
  });

  it.each(ecrans)('la %s, tout premier calcul pas allé au bout : dit aussitôt, même sans mise à jour automatique', async (_nom, rendre) => {
    await rendre(segment({ refreshed_at: null, created_at: ilYa(1), auto_refresh: false, calcul_en_cours_depuis: null, derniere_mise_a_jour_connue: null }));
    const phrase = (await screen.findByText(/Le segment n’est pas complet/)).closest('p');
    expect(phrase).toHaveTextContent(/n’a pas encore eu lieu, ou n’est pas allé au bout. Relancez la mise à jour/);
    expect(phrase?.textContent).not.toMatch(FAUX);
  });

  it.each(ecrans)('la %s, segment créé à l’instant, sans date : le calcul est peut-être en cours, rien n’est affirmé', async (_nom, rendre) => {
    await rendre(segment({ refreshed_at: null, created_at: ilYa(0.1), calcul_en_cours_depuis: null, derniere_mise_a_jour_connue: null }));
    expect((await screen.findByText(/Le segment n’est pas encore complet/)).closest('p')).toHaveTextContent(/peut-être encore en cours. S’il n’avance pas d’ici quelques minutes, relancez la mise à jour/);
  });

  describe('page laissée ouverte : la phrase change seule, à données égales', () => {
    afterEach(() => { vi.useRealTimers(); });
    const passer = (minutes: number) => act(() => vi.advanceTimersByTimeAsync(minutes * 60_000));

    it.each(ecrans)('la %s : la phrase douce laisse place à la phrase ferme 15 minutes après la création', async (_nom, rendre) => {
      vi.useFakeTimers({ shouldAdvanceTime: true });
      await rendre(segment({ refreshed_at: null, created_at: ilYa(0.1), calcul_en_cours_depuis: null, derniere_mise_a_jour_connue: null }));
      expect(await screen.findByText(/Le segment n’est pas encore complet/)).toBeVisible();
      await passer(8);
      expect(screen.getByText(/Le segment n’est pas encore complet/)).toBeVisible();
      await passer(2);
      expect(screen.getByText(/Le segment n’est pas complet/)).toBeVisible();
      expect(screen.queryByText(/n’est pas encore complet/)).not.toBeInTheDocument();
    });

    it.each(ecrans)('la %s : « en cours » laisse place à « pas encore terminée » après 3 heures', async (_nom, rendre) => {
      vi.useFakeTimers({ shouldAdvanceTime: true });
      await rendre(segment({ refreshed_at: null, calcul_en_cours_depuis: ilYa(2.9) }));
      expect(await screen.findByText(/^Mise à jour en cours/)).toBeVisible();
      await passer(7);
      expect(screen.getByText(/pas encore terminée/)).toBeVisible();
    });

    it('le minuteur s’arrête quand la page est quittée', () => {
      vi.useFakeTimers();
      const { unmount } = render(<AlerteMiseAJour segment={segment({ refreshed_at: null, created_at: ilYa(0.1) })} />);
      expect(vi.getTimerCount()).toBe(1);
      unmount();
      expect(vi.getTimerCount()).toBe(0);
    });
  });

  it.each([['liste', liste, 'Mettre à jour'], ['fiche', fiche, 'Mettre à jour']] as const)('la %s : un clic lance le calcul, sans phrase fausse', async (_nom, rendre, bouton) => {
    let etat: object = segment({ refreshed_at: ilYa(5), derniere_mise_a_jour_connue: ilYa(5) });
    const { container } = await rendre(etat, [
      http.get(apiUrl('/audiences'), () => HttpResponse.json({ data: [etat] })),
      http.get(apiUrl('/audiences/7'), () => HttpResponse.json({ data: etat })),
      http.post(apiUrl('/audiences/7/refresh'), () => {
        etat = segment({ refreshed_at: null, calcul_en_cours_depuis: ilYa(0), derniere_mise_a_jour_connue: ilYa(5) });
        return HttpResponse.json({ data: etat });
      }),
    ]);
    await userEvent.click(await screen.findByRole('button', { name: bouton }));
    expect(await screen.findByText(/^Mise à jour en cours/)).toBeVisible();
    await waitFor(() => expect(notes.succes).toHaveBeenCalledWith('Mise à jour lancée'));
    expect(container.textContent).not.toMatch(FAUX);
  });
});

describe('fiche : relecture toutes les 30 s pendant un calcul', () => {
  afterEach(() => { vi.useRealTimers(); });

  /** La fiche, et le compte de ses lectures ; `etat.en` dit si le serveur annonce un calcul. */
  async function suivre(en: boolean) {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    const etat = { en, fiche: 0, membres: 0 };
    await fiche({}, [
      http.get(apiUrl('/audiences/7'), () => {
        etat.fiche += 1;
        return HttpResponse.json({ data: segment(etat.en ? { refreshed_at: null, calcul_en_cours_depuis: ilYa(1) } : { refreshed_at: ilYa(0) }) });
      }),
      http.get(apiUrl('/audiences/7/members'), () => { etat.membres += 1; return HttpResponse.json({ data: [] }); }),
    ]);
    await screen.findByRole('heading', { level: 1, name: 'Segment fictif' });
    await waitFor(() => expect([etat.fiche, etat.membres]).toEqual([1, 1]));
    return etat;
  }
  const passer = (secondes: number) => act(() => vi.advanceTimersByTimeAsync(secondes * 1000));

  it('elle part tant que le serveur dit « en cours »', async () => {
    const etat = await suivre(true);
    await passer(31);
    await waitFor(() => expect(etat.fiche).toBe(2));
    await passer(31);
    await waitFor(() => expect(etat.fiche).toBe(3));
  });

  it('elle s’arrête quand le calcul est fini, et ne part pas sans calcul', async () => {
    const etat = await suivre(true);
    etat.en = false;
    await passer(31);
    await waitFor(() => expect(screen.queryByText(/^Mise à jour en cours/)).not.toBeInTheDocument());
    expect(etat.fiche).toBe(2);
    await passer(120);
    expect(etat.fiche).toBe(2);
  });

  it('les membres sont relus une fois, à la fin du calcul', async () => {
    const etat = await suivre(true);
    await passer(31);
    expect(etat.membres).toBe(1);
    etat.en = false;
    await passer(31);
    await waitFor(() => expect(etat.membres).toBe(2));
    await passer(120);
    expect(etat.membres).toBe(2);
  });
});

describe('un seul mot : segment', () => {
  it.each([
    ['liste', () => liste(segment()), 'Segments'],
    ['fiche', () => fiche(segment()), 'Segment fictif'],
    ['création', () => renderScreen(<AudienceBuilderPage />, { path: '/audiences/new' }), 'Nouveau segment'],
  ])('%s : aucun texte ne dit « audience »', async (_nom, rendre, titre) => {
    const { container } = await rendre();
    expect(await screen.findByRole('heading', { level: 1, name: titre })).toBeVisible();
    expect(container.textContent).not.toMatch(/audience/i);
  });
});
