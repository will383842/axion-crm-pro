/**
 * Textes d'exemple HORS démo : sans `VITE_DEMO=1`, aucun champ n'est pré-rempli ni
 * ne suggère un domaine ou une adresse d'exemple.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { ServeursPage } from '@/features/envoi/infrastructure/ServeursPage';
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

  it('a) « Ajouter une adresse IP » s’ouvre avec un champ vide et sans texte de démonstration', async () => {
    const u = userEvent.setup();
    await renderScreen(<ServeursPage />, { path: '/envoi/serveurs', handlers });
    await screen.findByText('Serveur d’envoi 1 (démo)');
    await u.click(screen.getByRole('button', { name: 'Ajouter une adresse IP' }));
    const fenetre = await screen.findByRole('dialog');
    expect(within(fenetre).getByLabelText('Adresse IP')).toHaveValue('');
    expect(fenetre.textContent).not.toMatch(/démonstration/i);
    expect(fenetre.textContent).not.toContain('192.0.2');
    // Un champ vide est refusé : aucune adresse n'est ajoutée.
    await u.click(within(fenetre).getByRole('button', { name: 'Ajouter et appliquer' }));
    expect(demoDb.serveurs.trouver('srv-1')?.adresses_ip).toHaveLength(2);
  });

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
