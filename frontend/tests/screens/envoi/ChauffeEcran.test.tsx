/**
 * ENV-ECRAN-N — écran « domaines et IP » : montée sur 12 semaines (12 lignes lisibles), plaintes, rebonds, état de pause,
 * « Reculer » et « Mettre en pause » seulement. Jamais de « Monter », « Avancer » ni « Reprendre ».
 */
import { beforeEach, describe, expect, it } from 'vitest';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse, type HttpHandler } from 'msw';

import { ChauffePage } from '@/features/envoi/infrastructure/ChauffePage';
import { courbe12Semaines } from '@/features/envoi/infrastructure/composants/courbe';
import type { Chauffe, RessourceChauffe } from '@/features/envoi/infrastructure/composants/api';
import { demoDb } from '@/demo/base';
import { handlers as handlersDemo } from '@/demo/handlers/envoi/infrastructure.handlers';
import { api } from '@/demo/outils';
import { renderScreen } from '../../helpers/renderScreen';

const PALIERS: Chauffe['paliers'] = [
  { palier: 'P1', jours_min: 1, jours_max: 5, total_jour: 20 },
  { palier: 'P2', jours_min: 6, jours_max: 10, total_jour: 35 },
  { palier: 'P3', jours_min: 11, jours_max: 15, total_jour: 50 },
  { palier: 'P4', jours_min: 16, jours_max: 20, total_jour: 100 },
  { palier: 'P5', jours_min: 21, jours_max: 25, total_jour: 150 },
  { palier: 'P6', jours_min: 26, jours_max: 30, total_jour: 200 },
  { palier: 'P7', jours_min: 31, jours_max: 35, total_jour: 250 },
  { palier: 'P8', jours_min: 36, jours_max: 36, total_jour: 300 },
];

function ressource(extra: Partial<RessourceChauffe>): RessourceChauffe {
  return {
    id: 'domaine:dom-x', type: 'domaine', libelle: 'prospection-x.example', palier: 'P2', jours_effectifs: 7,
    jours_avant_palier_suivant: 4, total_palier: 35, envoyes_aujourdhui: 7, tenu_jusqu_au: null, motif_tenue: null, peut_reculer: true,
    plaintes_7j: 2, rebonds_durs_7j: 1, en_pause: false, motif_pause: null, peut_pauser: true,
    ...extra,
  };
}

function fixture(): Chauffe {
  return {
    jour: '2027-03-10', budget_du_jour: 35, plafond_boite: 150,
    goulot: { terme: 'courbe_domaine', ressource_id: 'domaine:dom-x', libelle: 'prospection-x.example' },
    termes: { courbe_ip: null, courbe_domaine: 35, plafond_boites: 300, plafond_serveur: 400, capacite_reponse: 250 },
    ressources: [
      ressource({}),
      ressource({ id: 'ip:192.0.2.50', type: 'ip', libelle: '192.0.2.50', plaintes_7j: null, rebonds_durs_7j: null, peut_pauser: false }),
    ],
    paliers: PALIERS,
  };
}

const lecture = (c: Chauffe): HttpHandler => http.get(api('/envoi/chauffe'), () => HttpResponse.json(c));

async function monter(...surcharges: HttpHandler[]) {
  await renderScreen(<ChauffePage />, { path: '/envoi/chauffe', handlers: [...surcharges, ...handlersDemo] });
  await screen.findByRole('heading', { level: 1, name: 'Chauffe' });
}

describe('courbe12Semaines', () => {
  it('rend exactement 12 lignes qui ne descendent jamais', () => {
    const l = courbe12Semaines(PALIERS);
    expect(l).toHaveLength(12);
    expect(l.map((x) => x.semaine)).toEqual([1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12]);
    for (let i = 1; i < l.length; i++) expect(l[i]!.total_jour).toBeGreaterThanOrEqual(l[i - 1]!.total_jour);
  });

  it('compte 5 jours d’envoi par semaine : semaine 1 = P1, semaine 2 = P2, semaine 12 = P8', () => {
    const l = courbe12Semaines(PALIERS);
    expect([l[0]!.palier, l[1]!.palier, l[11]!.palier]).toEqual(['P1', 'P2', 'P8']);
    expect(l[11]!.total_jour).toBe(300);
  });

  it('sans palier, aucune ligne inventée', () => {
    expect(courbe12Semaines([])).toEqual([]);
  });
});

describe('ChauffePage — montée sur 12 semaines', () => {
  beforeEach(() => demoDb.reinitialiser());

  it('affiche 12 lignes lisibles, une par semaine, avec palier et envois par jour', async () => {
    await monter(lecture(fixture()));
    const bloc = await screen.findByRole('region', { name: 'Montée sur 12 semaines' });
    const lignes = within(bloc).getAllByRole('listitem');
    expect(lignes).toHaveLength(12);
    expect(lignes[0]).toHaveTextContent(/semaine 1/i);
    expect(lignes[0]).toHaveTextContent('P1');
    expect(lignes[0]).toHaveTextContent('20');
    expect(lignes[11]).toHaveTextContent(/semaine 12/i);
    expect(lignes[11]).toHaveTextContent('300');
  });

  it('reste lisible sur mobile : liste sans tableau large, lignes qui passent à la ligne', async () => {
    await monter(lecture(fixture()));
    const bloc = await screen.findByRole('region', { name: 'Montée sur 12 semaines' });
    expect(within(bloc).queryByRole('table')).toBeNull();
    for (const li of within(bloc).getAllByRole('listitem')) expect(li.className).toMatch(/flex-wrap/);
  });
});

describe('ChauffePage — signaux et pause', () => {
  beforeEach(() => demoDb.reinitialiser());

  it('montre plaintes et rebonds durs d’un domaine, pas pour une adresse IP', async () => {
    await monter(lecture(fixture()));
    const d = await screen.findByRole('region', { name: 'Chauffe de prospection-x.example' });
    expect(d).toHaveTextContent(/plaintes \(7 jours\)\s*2/i);
    expect(d).toHaveTextContent(/rebonds durs \(7 jours\)\s*1/i);
    const ip = screen.getByRole('region', { name: 'Chauffe de 192.0.2.50' });
    expect(ip).not.toHaveTextContent(/plaintes/i);
    expect(within(ip).queryByRole('button', { name: /pause/i })).toBeNull();
  });

  it('met en pause après confirmation, avec le motif affiché ensuite', async () => {
    const u = userEvent.setup();
    let appels = 0;
    await monter(lecture(fixture()), http.post(api('/envoi/chauffe/:id/pause'), () => {
      appels += 1;
      return HttpResponse.json(ressource({ en_pause: true, peut_pauser: false, motif_pause: 'Pause demandée par le propriétaire' }));
    }));
    await u.click(await screen.findByRole('button', { name: /Mettre en pause/ }));
    const dialogue = await screen.findByRole('dialog');
    await u.click(within(dialogue).getByRole('button', { name: 'Annuler' }));
    expect(appels).toBe(0);
    await u.click(screen.getByRole('button', { name: /Mettre en pause/ }));
    await u.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Mettre en pause' }));
    expect(await screen.findByRole('status')).toHaveTextContent(/en pause/i);
    expect(appels).toBe(1);
  });

  it('une ressource déjà en pause affiche « En pause » et son motif, sans bouton de pause', async () => {
    const c = fixture();
    c.ressources[0] = ressource({ en_pause: true, peut_pauser: false, motif_pause: 'frein : plaintes' });
    await monter(lecture(c));
    const d = await screen.findByRole('region', { name: 'Chauffe de prospection-x.example' });
    expect(d).toHaveTextContent(/en pause/i);
    expect(d).toHaveTextContent('frein : plaintes');
    expect(within(d).queryByRole('button', { name: /Mettre en pause/ })).toBeNull();
  });

  it('n’offre jamais « Monter », « Avancer » ni « Reprendre »', async () => {
    await monter(lecture(fixture()));
    await screen.findByRole('region', { name: 'Montée sur 12 semaines' });
    for (const b of screen.getAllByRole('button')) expect(b).not.toHaveAccessibleName(/monter|avancer|reprendre|reprise/i);
  });
});
