/** Recette V3-V4, D8 et D12 : compteurs et textes dits justes. Données FICTIVES (jeu de démo, dépôt public). */
import { beforeEach, describe, expect, it } from 'vitest';
import { screen, waitFor } from '@testing-library/react';

import { demoDb } from '@/demo/base';
import { ficheDemo, handlers as campagnes } from '@/demo/handlers/envoi/campagnes.handlers';
import { handlers as infrastructure } from '@/demo/handlers/envoi/infrastructure.handlers';
import { JournalPage } from '@/features/crm-console/journal/JournalPage';
import { LIBELLE_SOURCE } from '@/features/envoi/conformite/composants/format';
import { CampagnesPage } from '@/features/envoi/campagnes/CampagnesPage';
import { BoitesPage } from '@/features/envoi/infrastructure/BoitesPage';
import { renderScreen } from '../helpers/renderScreen';
import { getJson } from '../msw/handlers';

beforeEach(() => demoDb.reinitialiser());

describe('D8 : page « Boîtes d’envoi »', () => {
  it('le « possible » du jour respecte le plafond de l’espace, et « En chauffe » dit le compte de la page Chauffe', async () => {
    const ressources = [{ id: 'ip:a' }, { id: 'domaine:b' }];
    await renderScreen(<BoitesPage />, {
      path: '/envoi/boites',
      handlers: [getJson('/envoi/boites', { data: demoDb.boites.tous(), volume_jour: { possibles: 7, limite: 'plafond' } }), getJson('/envoi/chauffe', { ressources }), ...infrastructure],
    });
    await waitFor(() => expect(document.body).toHaveTextContent(/envoyés sur 7 possibles \(plafond du jour de l’espace\)/));
    await waitFor(() => expect(screen.getByText('IP et domaines · voir la chauffe').parentElement).toHaveTextContent('2'));
  });
});

describe('D12 : textes', () => {
  it('campagne programmée sans date à venir : jamais « Rien de programmé »', async () => {
    const campagne = { ...ficheDemo(demoDb.campagnes.trouver('cmp-01')!).campagne, statut: 'programmee', prochain_envoi_le: null };
    await renderScreen(<CampagnesPage />, {
      path: '/envoi/campagnes',
      handlers: [getJson('/envoi/campagnes', { data: [campagne], meta: { page: 1, par_page: 100, total: 1, pages: 1 }, par_statut: { programmee: 1 }, maintenant: '2026-11-11T09:00:00Z' }), ...campagnes],
    });
    expect(await screen.findByText('Aucune date à venir : à lancer')).toBeInTheDocument();
  });

  it('journal : l’action en français et les champs sans rang ni code', async () => {
    await renderScreen(<JournalPage />, {
      path: '/console/journal', consoleFeatures: 'open',
      handlers: [
        getJson('/auth/me', { roles: ['owner'], permissions: ['audit.view'] }),
        getJson('/crm/journal', { data: [{ id: 1, le: '2026-11-11T09:00:00Z', acteur: null, action: 'envoi.brouillon.valider', ressource: null, details: { champs: ['first_name', 'last_name'] } }], suivant: null }),
        getJson('/users', { data: [] }),
      ],
    });
    expect(await screen.findByText('champs : prénom, nom')).toBeInTheDocument();
    expect(document.body).toHaveTextContent('Campagne validée');
    expect(document.body).not.toHaveTextContent('first_name');
  });

  it('registre : une ligne ajoutée ou importée à la main n’est pas une « Demande RGPD »', () => {
    expect(LIBELLE_SOURCE.manuel).toBe('Ajoutée à la main');
    expect(LIBELLE_SOURCE.import).toBe('Liste importée');
  });
});
