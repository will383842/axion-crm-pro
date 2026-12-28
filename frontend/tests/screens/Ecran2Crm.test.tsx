/** Recette 2 par l'écran, hors Envoi (N2 à N7, N14 à N17, N19). Données FICTIVES (dépôt public). */
import { describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';

import { Avatar, DropdownMenu, GlobalSearch } from '@/components/ui';
import { CollecteAssistantPage } from '@/features/collectes/CollecteAssistantPage';
import { CollecteDetailPage } from '@/features/collectes/CollecteDetailPage';
import { CollectesListePage } from '@/features/collectes/CollectesListePage';
import { CompanyRow } from '@/features/companies/components/CompanyRow';
import { EvenementDetailPage } from '@/features/evenements/EvenementDetailPage';
import { contientCoordonnees } from '@/lib/coordonnees';
import { RgpdRequestsPage } from '@/features/rgpd/RgpdRequestsPage';
import { TagsManagerPage } from '@/features/tags/TagsManagerPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, FEATURES_ENVOI_SEUL, getJson, http, HttpResponse } from '../msw/handlers';

const OWNER = getJson('/auth/me', { user: { id: 'u', totp_enabled_at: '2026-12-01' }, roles: ['owner'], permissions: ['companies.view', 'companies.update', 'companies.delete', 'scraping.run', 'rgpd.handle', 'rgpd.view', 'workspaces.manage', 'users.manage'] });
const fenetre = () => within(screen.getByRole('dialog'));

describe('N2 — le menu d’une ligne ne montre que les gestes branchés', () => {
  it('sans gestionnaire : ni « Enrichir », ni « Exporter », ni « Supprimer »', async () => {
    await renderScreen(<CompanyRow company={{ id: 1, siren: '000000000', denomination: 'ZZ' }} />, { landingRoutes: ['/companies/$companyId'] });
    await userEvent.click(screen.getByRole('button', { name: 'Actions' }));
    expect(screen.getAllByRole('menuitem').map((m) => m.textContent)).toEqual(['Voir la fiche']);
  });
});

describe('N3 — supprimer une étiquette se confirme', () => {
  const tag = (companies_count: number | null) => ({ id: 1, slug: 'zz', name: 'ZZ', color: 'slate', category: 'custom', kind: 'manual', description: null, companies_count });

  it.each([[3, /3 fiches la portent/], [1, /1 fiche la porte/], [null, /retirée des fiches qui la portent/]])('nombre %s : rien ne part avant « Supprimer »', async (nombre, phrase) => {
    const recues = vi.fn();
    await renderScreen(<TagsManagerPage />, { path: '/tags', handlers: [OWNER, getJson('/tags', { data: [tag(nombre)] }),
      http.delete(apiUrl('/tags/1'), () => { recues(); return HttpResponse.json({}); })] });
    await userEvent.click(await screen.findByRole('button', { name: 'Supprimer l’étiquette ZZ' }));
    expect(screen.getByRole('dialog')).toHaveAccessibleDescription(phrase);
    await userEvent.keyboard('{Escape}');
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(recues).not.toHaveBeenCalled();
    await userEvent.click(screen.getByRole('button', { name: 'Supprimer l’étiquette ZZ' }));
    await userEvent.click(fenetre().getByRole('button', { name: 'Supprimer' }));
    await waitFor(() => { expect(recues).toHaveBeenCalledTimes(1); });
  });
});

describe('N4 — « Planification »', () => {
  it('un clic sur un texte ne change pas le choix, et le groupe est nommé', async () => {
    await renderScreen(<CollecteAssistantPage />, { path: '/collectes/new', handlers: [OWNER, getJson('/coverage', { cells: [] })] });
    const groupe = screen.getByRole('group', { name: 'Planification' });
    const plus = within(groupe).getByRole('tab', { name: 'Planifier plus tard' });
    expect(within(groupe).getByRole('tab', { name: 'Lancer maintenant' })).toHaveAccessibleName('Lancer maintenant');
    await userEvent.click(plus);
    await userEvent.click(screen.getByText('Démarrage automatique à la date choisie.'));
    await userEvent.click(screen.getByText('Planification'));
    expect(plus).toHaveAttribute('aria-selected', 'true');
    expect(screen.getByLabelText('Date et heure de démarrage')).toBeInTheDocument();
  });
});

describe('N5 — annuler une collecte se confirme', () => {
  const collecte = { id: 7, name: 'ZZ', status: 'draft', sources: [], zones: [], companies_created: 0, max_companies: 10, max_duration_minutes: 10, elapsed_minutes: 0, remaining_minutes: 10, can_cancel: true, can_start: false, can_pause: false, can_resume: false };

  it.each([
    ['fiche', <CollecteDetailPage key="d" />, '/collectes/$collecteId', '/collectes/7', async () => { await userEvent.click(await screen.findByRole('button', { name: 'Annuler' })); }],
    ['liste', <CollectesListePage key="l" />, '/collectes', '/collectes', async () => {
      await userEvent.click(await screen.findByRole('button', { name: /^Actions/ }));
      await userEvent.click(screen.getByRole('menuitem', { name: 'Annuler' }));
    }],
  ])('%s : « Garder » n’envoie rien, « Annuler la collecte » envoie', async (_nom, ecran, path, url, demander) => {
    const recues = vi.fn();
    await renderScreen(ecran, { path, url, handlers: [OWNER, getJson('/collectes/7', collecte), getJson('/collectes/7/stats', {}), getJson('/collectes', { data: [collecte] }),
      http.post(apiUrl('/collectes/7/cancel'), () => { recues(); return HttpResponse.json(collecte); })] });
    await demander();
    expect(fenetre().getByText('Annuler définitivement cette collecte ?')).toBeVisible();
    await userEvent.click(fenetre().getByRole('button', { name: 'Garder la collecte' }));
    expect(recues).not.toHaveBeenCalled();
    await demander();
    await userEvent.click(fenetre().getByRole('button', { name: 'Annuler la collecte' }));
    await waitFor(() => { expect(recues).toHaveBeenCalledTimes(1); });
    await waitFor(() => { expect(screen.queryByRole('dialog')).toBeNull(); });
  });
});

describe('N6 — « Envoi seul » : la recherche ne propose que les pages de l’offre', () => {
  it('ni Entreprises ni Collectes, mais les pages d’Envoi et les réglages communs', async () => {
    await renderScreen(<GlobalSearch />, { handlers: [OWNER, getJson('/config/features', FEATURES_ENVOI_SEUL)] });
    await userEvent.click(screen.getByRole('button', { name: 'Recherche globale' }));
    expect(await screen.findByText('Aller à Campagnes')).toBeVisible();
    for (const [saisie, page] of [['entreprises', 'Aller à Entreprises'], ['collectes', 'Aller à Collectes d’entreprises']]) {
      await userEvent.clear(screen.getByRole('combobox'));
      await userEvent.type(screen.getByRole('combobox'), saisie!);
      expect(screen.queryByText(page!)).toBeNull();
    }
    await userEvent.clear(screen.getByRole('combobox'));
    await userEvent.type(screen.getByRole('combobox'), 'utilisateurs');
    expect(screen.getByText('Aller à Utilisateurs')).toBeVisible();
  });
});

describe('N15 — coordonnées dans une note', () => {
  it.each(['écrire à zz@example.test', 'au 01 99 00 12 34', '+33 1 99 00 12 34', '0199001234'])('repérées : %s', (t) => {
    expect(contientCoordonnees(t)).toBe(true);
  });
  it.each(['Stand prévu le 12/01/2027, 3 000 €', 'SIREN 000 000 000', 'Relancer en 2027', ''])('pas de fausse alerte : %s', (t) => {
    expect(contientCoordonnees(t)).toBe(false);
  });
});

describe('N15 — l’avertissement ne bloque pas l’enregistrement', () => {
  const fiche = { id: 7, nom: 'ZZ Salon fictif', type: 'salon', date_debut: '2026-11-20', date_fin: null, ville: 'Lyon', participation: 'repere', intervention: 'aucune', prochaine_relance_at: null, demarche_note: null, notes: null, organisateurs: [], historique: [] };
  it('fiche événement', async () => {
    await renderScreen(<EvenementDetailPage />, { path: '/evenements/$eventId', url: '/evenements/7', handlers: [OWNER, getJson('/evenements/7', fiche)] });
    const note = await screen.findByLabelText(/^Note \(jamais de coordonnées/);
    await userEvent.type(note, 'Stand à revoir');
    expect(screen.queryByText(/semble contenir/)).toBeNull();
    await userEvent.type(note, ' : zz@example.test');
    expect(screen.getByText(/semble contenir une adresse e-mail ou un numéro/)).toHaveAttribute('role', 'status');
    expect(screen.getByRole('button', { name: 'Enregistrer' })).toBeEnabled();
  });
});

describe('N16 — nouvelle demande RGPD', () => {
  it('aucun type présélectionné, type obligatoire, adresse contrôlée à l’écran', async () => {
    await renderScreen(<RgpdRequestsPage />, { path: '/rgpd/requests', handlers: [OWNER, getJson('/rgpd/requests', { data: [] })] });
    await waitFor(() => { expect(screen.getByRole('button', { name: 'Nouvelle demande' })).toBeEnabled(); });
    await userEvent.click(screen.getByRole('button', { name: 'Nouvelle demande' }));
    const type = fenetre().getByLabelText('Type');
    const creer = fenetre().getByRole('button', { name: 'Créer' });
    expect(type).toHaveValue('');
    await userEvent.type(fenetre().getByLabelText('Adresse e-mail de la personne'), 'abc');
    await userEvent.selectOptions(type, 'access');
    expect(creer).toBeDisabled();
    await userEvent.tab();
    expect(fenetre().getByRole('alert')).toHaveTextContent(/adresse e-mail complète/i);
    await userEvent.type(fenetre().getByLabelText('Adresse e-mail de la personne'), '@example.test');
    expect(creer).toBeEnabled();
    await userEvent.selectOptions(type, '');
    expect(creer).toBeDisabled();
  });
});

describe('N17 — menus au clavier', () => {
  it('les flèches parcourent le menu, Échap rend le focus au bouton', async () => {
    render(<DropdownMenu trigger={<button type="button">Menu</button>} items={[{ id: 'a', label: 'Un' }, { id: 'x', label: 'Grisé', disabled: true }, { id: 'b', label: 'Deux' }]} />);
    const bouton = screen.getByRole('button', { name: 'Menu' });
    bouton.focus();
    await userEvent.keyboard('{Enter}');
    for (const [touche, nom] of [['{ArrowDown}', 'Un'], ['{ArrowDown}', 'Deux'], ['{ArrowDown}', 'Un'], ['{ArrowUp}', 'Deux'], ['{Home}', 'Un'], ['{End}', 'Deux']]) {
      await userEvent.keyboard(touche!);
      expect(screen.getByRole('menuitem', { name: nom! })).toHaveFocus();
    }
    await userEvent.keyboard('{Escape}');
    expect(screen.queryByRole('menu')).toBeNull();
    expect(bouton).toHaveFocus();
    await userEvent.keyboard('{Enter}');
    await userEvent.tab();
    await userEvent.keyboard('{Escape}');
    expect(bouton).toHaveFocus();
  });
});

describe('N19 — initiales sans ponctuation', () => {
  it.each([['Axion (démo)', 'AD'], ['— Société « Test »', 'ST'], ['( )', '?']])('%s → %s', (nom, attendu) => {
    render(<QueryClientProvider client={new QueryClient()}><Avatar name={nom} /></QueryClientProvider>);
    expect(screen.getByLabelText(nom)).toHaveTextContent(attendu);
  });
});
