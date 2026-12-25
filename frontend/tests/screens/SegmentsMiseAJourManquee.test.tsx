/** Segments : le mot « segment » partout, et la nuit manquée dite clairement (liste et fiche). Données fictives. */
import { describe, expect, it } from 'vitest';
import { screen } from '@testing-library/react';

import { AudienceBuilderPage } from '@/features/audiences/AudienceBuilderPage';
import { AudienceDetailPage } from '@/features/audiences/AudienceDetailPage';
import { AudiencesListPage } from '@/features/audiences/AudiencesListPage';
import { nuitManquee } from '@/features/audiences/listeAudiences';
import { renderScreen } from '../helpers/renderScreen';
import { getJson } from '../msw/handlers';

const ilYa = (heures: number) => new Date(Date.now() - heures * 3_600_000).toISOString();
const segment = (plus: object = {}) => ({
  id: 7, name: 'Segment fictif', description: null, criteria: { all: [] }, is_active: true, auto_refresh: true,
  member_count: 3, refreshed_at: ilYa(31), created_at: ilYa(500), ...plus,
});
const MANQUEE = /La mise à jour de cette nuit n’a pas eu lieu/;
const liste = (s: object) => renderScreen(<AudiencesListPage />, { path: '/audiences', handlers: [getJson('/audiences', { data: [s] })] });
const fiche = (s: object) => renderScreen(<AudienceDetailPage />, {
  path: '/audiences/$audienceId', url: '/audiences/7', handlers: [getJson('/audiences/7', { data: s }), getJson('/audiences/7/members', { data: [] })],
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
