/**
 * DM2-INF — « Domaines » : au-delà du repère anti-dispersion, tous les domaines restent affichés.
 */
import { beforeEach, describe, expect, it } from 'vitest';
import { screen } from '@testing-library/react';

import { DomainesPage } from '@/features/envoi/infrastructure/DomainesPage';
import { demoDb } from '@/demo/base';
import { handlers } from '@/demo/handlers/envoi/infrastructure.handlers';
import { renderScreen } from '../../helpers/renderScreen';

describe('DomainesPage', () => {
  beforeEach(() => demoDb.reinitialiser());

  it('quinze_domaines_affiches', async () => {
    const modele = demoDb.domaines.tous()[0]!;
    for (let i = demoDb.domaines.compter() + 1; i <= 15; i++) {
      demoDb.domaines.ajouter({ ...modele, id: `dom-essai-${i}`, nom: `essai-${i}.example` });
    }
    const noms = demoDb.domaines.tous().map((d) => d.nom);
    expect(noms).toHaveLength(15);

    await renderScreen(<DomainesPage />, { path: '/envoi/domaines', url: '/envoi/domaines', handlers });
    await screen.findByText('essai-15.example');
    for (const nom of noms) expect(screen.getByText(nom)).toBeInTheDocument();
    expect(screen.getByText('repère, ne bloque rien')).toBeInTheDocument();
  });
});
