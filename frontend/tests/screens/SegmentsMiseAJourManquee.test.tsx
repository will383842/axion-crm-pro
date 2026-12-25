/** Segments : le mot « segment » partout, et la nuit manquée dite clairement (liste et fiche). Données fictives. */
import { describe, expect, it, vi } from 'vitest';
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { HttpHandler } from 'msw';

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

  it.each([['liste', liste, 'Actualiser'], ['fiche', fiche, 'Mettre à jour']] as const)('la %s : un clic lance le calcul, sans phrase fausse', async (_nom, rendre, bouton) => {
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
