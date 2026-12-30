/** Aperçu avant l'envoi : 6 lignes simples, détail au clic, 20 exemples à la demande. Données fictives. */
import { describe, expect, it } from 'vitest';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';

import { Retraits } from '@/features/envoi/creation/Retraits';
import { RAISONS, lignesDeRetrait } from '@/features/envoi/creation/motifs';
import { renderScreen } from '../../helpers/renderScreen';

const CIBLE = { type: 'liste' as const, reference: '4', libelle: 'fictive' };

describe('lignes de retrait', () => {
  it('toutes les raisons tiennent en 6 lignes, et la somme tombe juste', () => {
    const tout = Object.fromEntries(Object.keys(RAISONS).map((c) => [c, 1]));
    const lignes = lignesDeRetrait({ ...tout, client: 1, client_console: 1, saisies: 9, sans_contact_generique_disponible: 9, motif_nouveau: 2 });
    expect(lignes).toHaveLength(6);
    expect(lignes.reduce((n, l) => n + l.total, 0)).toBe(Object.keys(RAISONS).length + 2 + 2);
    expect(lignes.flatMap((l) => l.raisons).filter((r) => r.cle === 'autres')).toEqual([{ cle: 'autres', libelle: 'autres raisons', total: 2, exemples: null }]);
  });

  it('une ligne vide n’est pas affichée', () => {
    expect(lignesDeRetrait({ opposition: 0, deja_recu: 3 }).map((l) => l.libelle)).toEqual(['Déjà contactée ou déjà comptée']);
  });

  it('le détail est au clic ; les exemples ne sont lus qu’à la demande, pour la raison choisie', async () => {
    const user = userEvent.setup();
    const demandes: unknown[] = [];
    await renderScreen(<Retraits exclusions={{ deja_recu: 2 }} brouillonId="bro-1" cible={CIBLE} version="1" />, {
      path: '/envoi/campagnes/nouvelle',
      url: '/envoi/campagnes/nouvelle',
      handlers: [
        http.post('*/envoi/brouillons/bro-1/cible/exemples', async ({ request }) => {
          demandes.push(await request.json());
          return HttpResponse.json({ data: [{ entreprise: 'Atelier fictif', ville: 'Grenoble', personne: 'Alix Fictif', adresse: 'a***@exemple.test' }] });
        }),
      ],
    });
    await user.click(await screen.findByText(/Déjà contactée ou déjà comptée :/));
    expect(screen.getByText('ont déjà reçu ce message (2)')).toBeVisible();
    expect(demandes).toHaveLength(0);
    await user.click(screen.getByRole('button', { name: 'Voir 20 exemples : ont déjà reçu ce message' }));
    const liste = await screen.findByRole('list', { name: 'Exemples : ont déjà reçu ce message' });
    expect(within(liste).getByRole('listitem')).toHaveTextContent('Atelier fictif · Grenoble · Alix Fictif · a***@exemple.test');
    expect(demandes).toEqual([{ type: 'liste', reference: '4', motif: 'deja_recu' }]);
  });
});
