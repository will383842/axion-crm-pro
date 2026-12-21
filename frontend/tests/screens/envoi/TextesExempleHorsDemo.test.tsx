/**
 * Textes d'exemple : réservés à la démonstration (`VITE_DEMO=1`).
 * Hors démo, aucun champ n'est pré-rempli ni ne suggère un domaine ou une adresse d'exemple.
 * Données fictives (dépôt public) : aucune donnée réelle, aucun envoi réel.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

import { ServeursPage } from '@/features/envoi/infrastructure/ServeursPage';
import { DomainesPage } from '@/features/envoi/infrastructure/DomainesPage';
import { ChercherEnvoiPage } from '@/features/envoi/pilotage/ChercherEnvoiPage';
import { ReglagesAlertesPage } from '@/features/envoi/reglages/ReglagesAlertesPage';
import { PuisJeEcrire } from '@/features/envoi/conformite/composants/PuisJeEcrire';
import { demoDb } from '@/demo/base';
import { handlers as handlersInfra } from '@/demo/handlers/envoi/infrastructure.handlers';
import { handlers as handlersPilotage } from '@/demo/handlers/envoi/pilotage.handlers';
import { handlers as handlersConformite } from '@/demo/handlers/envoi/conformite.handlers';
import { renderScreen } from '../../helpers/renderScreen';

function placeholders(conteneur: HTMLElement): string[] {
  return Array.from(conteneur.querySelectorAll('[placeholder]')).map((e) => e.getAttribute('placeholder') ?? '');
}

describe('Textes d’exemple hors démonstration', () => {
  beforeEach(() => {
    vi.stubEnv('VITE_DEMO', '');
    demoDb.reinitialiser();
  });
  afterEach(() => vi.unstubAllEnvs());

  it('« Ajouter une adresse IP » s’ouvre avec un champ vide, sans texte de démonstration', async () => {
    const u = userEvent.setup();
    await renderScreen(<ServeursPage />, { path: '/envoi/serveurs', handlers: handlersInfra });
    await screen.findByText('Serveur d’envoi 1 (démo)');
    await u.click(screen.getByRole('button', { name: 'Ajouter une adresse IP' }));
    const fenetre = await screen.findByRole('dialog');
    expect(within(fenetre).getByLabelText('Adresse IP')).toHaveValue('');
    expect(fenetre.textContent ?? '').not.toMatch(/démonstration|192\.0\.2/i);
    // Un champ vide n'est jamais envoyé : une erreur s'affiche, la liste des adresses ne bouge pas.
    await u.click(within(fenetre).getByRole('button', { name: 'Ajouter et appliquer' }));
    expect(await within(fenetre).findByRole('alert')).toBeInTheDocument();
    expect(demoDb.serveurs.trouver('srv-1')?.adresses_ip).toHaveLength(2);
  });

  it('« Ajouter un domaine » : aucun placeholder d’exemple, aucun texte de démonstration', async () => {
    const u = userEvent.setup();
    await renderScreen(<DomainesPage />, { path: '/envoi/domaines', handlers: handlersInfra });
    await u.click(await screen.findByRole('button', { name: /Ajouter un domaine/ }));
    const fenetre = await screen.findByRole('dialog');
    await waitFor(() => expect(within(fenetre).getByLabelText('Nom du domaine')).toBeInTheDocument());
    for (const p of placeholders(fenetre)) expect(p).not.toMatch(/\.example/i);
    expect(fenetre.textContent ?? '').not.toMatch(/démonstration|\.example/i);
  });

  it('Chercher un envoi : aucun placeholder d’exemple', async () => {
    const { container } = await renderScreen(<ChercherEnvoiPage />, { path: '/envoi/sante/chercher', handlers: handlersPilotage });
    await screen.findByRole('searchbox', { name: 'Adresse e-mail' });
    for (const p of placeholders(container)) expect(p).not.toMatch(/example/i);
  });

  it('Alertes et avis : aucun placeholder d’exemple', async () => {
    const { container } = await renderScreen(<ReglagesAlertesPage />, { path: '/envoi/reglages/alertes', url: '/envoi/reglages/alertes', handlers: handlersConformite });
    await screen.findByRole('table', { name: /type et canal/i });
    for (const p of placeholders(container)) expect(p).not.toMatch(/example/i);
  });

  it('« Puis-je écrire ? » : aucun placeholder d’exemple', async () => {
    const { container } = await renderScreen(<PuisJeEcrire />, { path: '/envoi/conformite/desinscriptions', handlers: handlersConformite });
    await screen.findByText('Adresse ou domaine');
    for (const p of placeholders(container)) expect(p).not.toMatch(/example/i);
  });
});
