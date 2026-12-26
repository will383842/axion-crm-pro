/** U1 — domaine et public d'une campagne ; campagnes et quota du jour d'un domaine. Lecture seule, données fictives. */
import { beforeEach, describe, expect, it } from 'vitest';
import { screen, within } from '@testing-library/react';
import { http, HttpResponse } from 'msw';

import { TableauCampagnes } from '@/features/envoi/campagnes/composants/TableauCampagnes';
import { CampagneSuiviPage } from '@/features/envoi/campagnes/CampagneSuiviPage';
import { DomainePage } from '@/features/envoi/infrastructure/DomainePage';
import type { Campagne } from '@/features/envoi/campagnes/api';
import { demoDb } from '@/demo/base';
import { handlers as campagnes } from '@/demo/handlers/envoi/campagnes.handlers';
import { handlers as infrastructure } from '@/demo/handlers/envoi/infrastructure.handlers';
import { renderScreen } from '../../helpers/renderScreen';
import { apiUrl } from '../../msw/handlers';

function campagne(n: number, domaine: Campagne['domaine']): Campagne {
  const base = demoDb.campagnes.tous().find((c) => c.statut === 'en_cours')!;
  return { ...base, id: `c-${n}`, nom: `Campagne ${n}`, cible: { type: 'liste', reference: 'l', libelle: `Public ${n}`, total: 0 }, touches: 0, envoi_ferme: false, version: 1, blocage: null, domaine } as unknown as Campagne;
}

const tableau = (liste: Campagne[]) =>
  renderScreen(<TableauCampagnes campagnes={liste} maintenant="2026-01-12T10:00:00.000Z" />, {
    path: '/envoi/campagnes',
    url: '/envoi/campagnes',
    handlers: campagnes,
    landingRoutes: ['/envoi/campagnes/$campagneId', '/envoi/campagnes/nouvelle'],
  });

const ligne = (n: number) => screen.getByRole('row', { name: new RegExp(`Campagne ${n}\\b`) });

describe('U1 — domaine et public', () => {
  beforeEach(() => demoDb.reinitialiser());

  it('colonne « Domaine et public », avec le repli nommé', async () => {
    await tableau([campagne(1, { nom: 'a.example', origine: 'boites' }), campagne(2, { nom: 'b.example', origine: 'repli' }), campagne(3, { nom: null, origine: 'reseau' }), campagne(4, { nom: null, origine: 'boites' })]);
    await screen.findByRole('columnheader', { name: 'Domaine et public' });
    expect(within(ligne(1)).getByText('a.example')).toBeInTheDocument();
    expect(within(ligne(1)).getByText('Public 1')).toBeInTheDocument();
    expect(within(ligne(2)).getByText('b.example (premier domaine prêt)')).toBeInTheDocument();
    expect(within(ligne(3)).getByText('Flux réseau')).toBeInTheDocument();
    expect(within(ligne(4)).getByText('Indéterminé')).toBeInTheDocument();
  });

  it('au téléphone, à 12 domaines, chaque carte nomme son domaine et son public, sans troncature', async () => {
    const noms = Array.from({ length: 12 }, (_, i) => `un-nom-de-domaine-assez-long-${i}.example`);
    await tableau(noms.map((nom, i) => campagne(i, { nom, origine: 'boites' })));
    await screen.findByRole('columnheader', { name: 'Domaine et public' });
    noms.forEach((nom, i) => {
      const cellule = within(ligne(i)).getByText(nom).closest('[role="cell"]')!;
      expect(cellule.className).toContain('break-words');
      expect(cellule.textContent).toContain('Domaine :');
      expect(within(ligne(i)).getByText(`Public ${i}`).closest('[role="cell"]')!.textContent).toContain('Public :');
    });
  });

  it('le suivi d’une campagne dit son domaine et son public', async () => {
    const c = demoDb.campagnes.tous()[0]!;
    await renderScreen(<CampagneSuiviPage />, { path: '/envoi/campagnes/$campagneId', url: `/envoi/campagnes/${String(c.id)}`, handlers: campagnes });
    const bloc = await screen.findByTestId('domaine-et-public');
    expect(bloc.textContent).toMatch(/Domaine : \S+\.example/);
    expect(bloc.textContent).toContain(`Public : ${c.cible.libelle}`);
  });

  it('la fiche d’un domaine montre sa journée et ses campagnes en cours', async () => {
    const domaine = demoDb.domaines.trouver('dom-a')!;
    const fiche = {
      domaine, dns: [], jours: [], listes_noires: [], expire_le: null,
      aujourdhui: { envoyes: 7, quota: 30, en_pause: true },
      campagnes: [{ id: 'c-1', nom: 'Relance fictive', statut: 'en_cours', public: 'Liste fictive', repli: true }],
    };
    await renderScreen(<DomainePage />, {
      path: '/envoi/domaines/$domaineId',
      url: '/envoi/domaines/dom-a',
      handlers: [http.get(apiUrl('/envoi/domaines/dom-a'), () => HttpResponse.json(fiche)), ...infrastructure],
      landingRoutes: ['/envoi/campagnes/$campagneId'],
    });
    const jour = await screen.findByRole('region', { name: 'Aujourd’hui' });
    expect(within(jour).getByText('7 / 30')).toBeInTheDocument();
    expect(within(jour).getByText(/En pause : rien ne part/)).toBeInTheDocument();
    const liste = screen.getByRole('region', { name: 'Campagnes en cours' });
    expect(within(liste).getByRole('link', { name: 'Relance fictive' })).toHaveAttribute('href', '/envoi/campagnes/c-1');
    expect(within(liste).getByText(/Liste fictive/)).toBeInTheDocument();
    expect(within(liste).getByText(/premier domaine prêt/)).toBeInTheDocument();
  });
});
