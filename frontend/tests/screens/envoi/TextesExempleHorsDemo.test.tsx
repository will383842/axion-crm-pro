/**
 * Textes d'exemple HORS démo : sans `VITE_DEMO=1`, aucun champ n'est pré-rempli ni
 * ne suggère un domaine ou une adresse d'exemple.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { screen } from '@testing-library/react';

import { DialogueAjouterDomaine } from '@/features/envoi/infrastructure/composants/DialogueAjouterDomaine';
import { ChercherEnvoiPage } from '@/features/envoi/pilotage/ChercherEnvoiPage';
import { ReglagesAlertesPage } from '@/features/envoi/reglages/ReglagesAlertesPage';
import { PuisJeEcrire } from '@/features/envoi/conformite/composants/PuisJeEcrire';
import { demoDb } from '@/demo/base';
import { handlers as infra } from '@/demo/handlers/envoi/infrastructure.handlers';
import { handlers as pilotage } from '@/demo/handlers/envoi/pilotage.handlers';
import { handlers as conformite } from '@/demo/handlers/envoi/conformite.handlers';
import { renderScreen } from '../../helpers/renderScreen';

const handlers = [...infra, ...pilotage, ...conformite];

function placeholders(conteneur: HTMLElement): string[] {
  return Array.from(conteneur.querySelectorAll('[placeholder]')).map((e) => e.getAttribute('placeholder') ?? '');
}

describe('Textes d’exemple hors démonstration', () => {
  beforeEach(() => {
    vi.stubEnv('VITE_DEMO', '');
    demoDb.reinitialiser();
  });
  afterEach(() => vi.unstubAllEnvs());

  it('b) « Ajouter un domaine » : placeholder neutre, sans « .example » ni « démonstration »', async () => {
    const { container } = await renderScreen(<DialogueAjouterDomaine ouvert fermer={() => {}} />, { path: '/envoi/domaines', handlers });
    const fenetre = await screen.findByRole('dialog');
    expect(fenetre.textContent).not.toMatch(/démonstration/i);
    for (const p of [...placeholders(container), ...placeholders(document.body)]) expect(p).not.toMatch(/\.example/i);
  });

  it('c) recherche, alertes et « Puis-je écrire » : aucun placeholder « example »', async () => {
    for (const [page, path] of [
      [<ChercherEnvoiPage key="c" />, '/envoi/sante/chercher'],
      [<ReglagesAlertesPage key="r" />, '/envoi/reglages/alertes'],
      [<PuisJeEcrire key="p" />, '/envoi/conformite'],
    ] as const) {
      const { container, unmount } = await renderScreen(page, { path, url: path, handlers });
      await screen.findAllByRole('heading');
      for (const p of placeholders(container)) expect(p).not.toMatch(/example/i);
      unmount();
    }
  });
});
