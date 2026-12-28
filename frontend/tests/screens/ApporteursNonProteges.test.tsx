/**
 * « Apporteurs non protégés » : discret à zéro, une phrase courte au-dessus, rien quand le serveur ne le dit pas. Fixtures FICTIVES.
 */
import { describe, expect, it } from 'vitest';
import { screen } from '@testing-library/react';

import { ApporteursPage } from '@/features/apporteurs/ApporteursPage';
import { SantePage } from '@/features/envoi/pilotage/SantePage';
import { handlers } from '@/demo/handlers/envoi/pilotage.handlers';
import { renderScreen } from '../helpers/renderScreen';
import { getJson, http, HttpResponse } from '../msw/handlers';

const PHRASE = 'La prospection est suspendue tant que le site n’a pas transmis leur empreinte.';
const liste = (meta: object) => renderScreen(<ApporteursPage />, {
  path: '/apporteurs', consoleFeatures: 'open',
  handlers: [getJson('/crm/reseau-apporteurs', { data: [], meta: { total: 0, ...meta } })],
});
const sante = (n: number | null) => renderScreen(<SantePage />, {
  path: '/envoi/sante',
  handlers: [http.get('*/envoi/sante', () => HttpResponse.json({ feu: 'gris', verifie_le: null, boites: [], domaines: [], serveurs: [], pauses: [], volume_jour: { envoyes: 0, possibles: 0 }, test_du_matin: { le: null, temoins_ok: 0, temoins_total: 0, etat: 'gris' }, temoins_par_fournisseur: [], envoyes_14_jours: [], rythme_messageries: [], alertes: 0, apporteurs_non_proteges: n })), ...handlers],
});

describe('Apporteurs non protégés', () => {
  it('liste des apporteurs, au-dessus de zéro : le nombre et la phrase', async () => {
    await liste({ non_proteges: 2 });
    expect(await screen.findByRole('alert')).toHaveTextContent(`Apporteurs non protégés : 2. ${PHRASE}`);
  });

  it('liste des apporteurs, à zéro : le nombre seul, sans alerte', async () => {
    await liste({ non_proteges: 0 });
    expect(await screen.findByText('Apporteurs non protégés : 0')).toBeVisible();
    expect(screen.queryByRole('alert')).toBeNull();
  });

  it('santé des envois, au-dessus de zéro : même phrase, écran sans envoi compris', async () => {
    await sante(1);
    expect(await screen.findByRole('alert')).toHaveTextContent(`Apporteurs non protégés : 1. ${PHRASE}`);
  });

  it('santé d’un espace qui n’a pas à le savoir : rien', async () => {
    await sante(null);
    await screen.findByText('Aucun envoi pour l’instant');
    expect(document.body.textContent).not.toContain('Apporteurs non protégés');
  });
});
