/** F6, F10, F11, F12 de la recette du 27/12 : les gestes. Données FICTIVES (dépôt public) ; aucun site n'est lu. */
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { toast } from 'sonner';

import { ABANDONNER } from '@/components/ui/useAvantDePerdre';
import { demoDb } from '@/demo/base';
import { handlers as demo } from '@/demo/handlers';
import { OngletEssai } from '@/features/collecte/sites/OngletEssai';
import { SiteDetailPage } from '@/features/collecte/sites/SiteDetailPage';
import type { SiteReglages } from '@/features/collecte/sites/types';
import { AffairesPage } from '@/features/crm/affaires/AffairesPage';
import { DoublonsPage } from '@/features/doublons/DoublonsPage';
import { SecteursPage } from '@/features/reglages/SecteursPage';
import { renderScreen } from '../helpers/renderScreen';
import { apiUrl, getJson, http, HttpResponse, type HttpHandler } from '../msw/handlers';

beforeEach(() => { demoDb.reinitialiser(); vi.restoreAllMocks(); });

const OWNER = getJson('/auth/me', { user: { id: 'u' }, roles: ['owner'], permissions: ['companies.view', 'companies.update', 'companies.delete', 'scraping.config', 'scraping.run', 'workspaces.manage'] });
const SITE = { id: 's1', domaine: 'zz.test', nom: null, statut: 'brouillon', delai_ms: 1000, plafond_passage: 100, respect_robots: true, plage_horaire: '09:00-19:00', reel_ouvert: false, analyse_refus: null, essai_refus: null };

describe('F6 — « Analyser le site » sur la fiche d’un site déjà ajouté', () => {
  const fiche = (site: object, extra: HttpHandler[] = []) => renderScreen(<SiteDetailPage />, {
    path: '/collecte/sites/$siteId', url: '/collecte/sites/s1',
    handlers: [...extra, getJson('/collecte/sites/s1', { data: site }), getJson('/collecte/sites/s1/recette', { data: null }), getJson('/collecte/sites/s1/passages', { data: [] }), OWNER, ...demo],
  });

  it('permis : un clic analyse ce site et dit le bilan', async () => {
    let appels = 0;
    await fiche(SITE, [http.post(apiUrl('/collecte/sites/s1/analyse'), () => { appels += 1; return HttpResponse.json({ data: { liens: { pages: 2, tel: 1, mailto: 0 } } }); })]);
    const bouton = await screen.findByRole('button', { name: 'Analyser le site' });
    await waitFor(() => { expect(bouton).toBeEnabled(); });
    fireEvent.click(bouton);
    fireEvent.click(bouton);
    expect(await screen.findByText(/Analyse terminée : 2 pages lues/)).toBeInTheDocument();
    expect(appels).toBe(1);
  });

  it('refusé par le serveur : grisé, avec le même message que dans la fenêtre d’ajout', async () => {
    await fiche({ ...SITE, analyse_refus: 'hors_plage' });
    expect(await screen.findByRole('button', { name: 'Analyser le site' })).toBeDisabled();
    expect(screen.getByText(/^Analyse impossible : /)).toBeInTheDocument();
  });

  it('sans le droit de lancer : grisé', async () => {
    await fiche(SITE, [getJson('/auth/me', { user: { id: 'u' }, roles: ['viewer'], permissions: ['companies.view'] })]);
    const bouton = await screen.findByRole('button', { name: 'Analyser le site' });
    await waitFor(() => { expect(bouton).toBeDisabled(); });
  });
});

describe('F10 — un double clic ne montre plus d’erreur', () => {
  /** La première demande réussit, une seconde serait refusée (comme le serveur). */
  const unSeul = (chemin: string, refus: string, appels: { n: number }) => http.post(apiUrl(chemin), () => {
    appels.n += 1;
    return appels.n === 1 ? HttpResponse.json({ fusion_id: 1 }) : HttpResponse.json({ message: refus }, { status: 422 });
  });

  it('secteur : une seule demande, aucune erreur', async () => {
    const erreur = vi.spyOn(toast, 'error');
    const appels = { n: 0 };
    await renderScreen(<SecteursPage />, { handlers: [unSeul('/reglages/secteurs', 'Ce secteur existe déjà.', appels), OWNER, ...demo] });
    await userEvent.type(await screen.findByLabelText('Nouveau secteur'), 'ZZ');
    const ajouter = screen.getByRole('button', { name: 'Ajouter' });
    fireEvent.click(ajouter);
    fireEvent.click(ajouter);
    await waitFor(() => { expect(screen.getByLabelText('Nouveau secteur')).toHaveValue(''); });
    expect(appels.n).toBe(1);
    expect(erreur).not.toHaveBeenCalled();
  });

  it('secteur : une vraie erreur reste dite, et on peut réessayer', async () => {
    const erreur = vi.spyOn(toast, 'error');
    const appels = { n: 1 };
    await renderScreen(<SecteursPage />, { handlers: [unSeul('/reglages/secteurs', 'Ce secteur existe déjà.', appels), OWNER, ...demo] });
    await userEvent.type(await screen.findByLabelText('Nouveau secteur'), 'ZZ');
    await userEvent.click(screen.getByRole('button', { name: 'Ajouter' }));
    await waitFor(() => { expect(erreur).toHaveBeenCalledWith('Ce secteur existe déjà.'); });
    await waitFor(() => { expect(screen.getByRole('button', { name: 'Ajouter' })).toBeEnabled(); });
    await userEvent.click(screen.getByRole('button', { name: 'Ajouter' }));
    await waitFor(() => { expect(appels.n).toBe(3); });
  });

  it('fusion de doublons : une seule demande, aucune erreur, bouton bloqué', async () => {
    const erreur = vi.spyOn(toast, 'error');
    const appels = { n: 0 };
    const fiche = (id: number) => ({ id, denomination: `ZZ ${id}`, siren: null, identifiant: null, code_postal: null, ville: null, site: null, source: null, nb_contacts: 0, protegee: false });
    await renderScreen(<DoublonsPage />, {
      handlers: [
        unSeul('/doublons/9/fusionner', 'Cette fiche est déjà à la corbeille.', appels),
        getJson('/doublons', { data: [{ id: 9, motif: 'nom', motif_libelle: 'Même nom', score: 90, fusion_auto: false, garde: fiche(1), absorbee: fiche(2) }], meta: { total: 1, page: 1, per_page: 50, par_motif: {}, adresses_partagees: {}, motifs: {} } }),
        OWNER, ...demo,
      ],
    });
    const question = vi.spyOn(window, 'confirm').mockReturnValue(true);
    const ligne = await screen.findByRole('button', { name: /^Fusionner/ });
    fireEvent.click(ligne);
    const bouton = within(await screen.findByRole('dialog')).getByRole('button', { name: 'Fusionner' });
    // Les deux clics partent avant que le bouton soit grisé (`userEvent.dblClick` laisse le temps de le griser).
    fireEvent.click(bouton);
    fireEvent.click(bouton);
    await waitFor(() => { expect(appels.n).toBeGreaterThan(0); });
    await waitFor(() => { expect(screen.queryByRole('dialog')).toBeNull(); });
    expect(ligne).toBeEnabled();
    expect(appels.n).toBe(1);
    expect(erreur).not.toHaveBeenCalled();
    expect(question).not.toHaveBeenCalledWith(ABANDONNER);
  });
});

describe('F11 — accords', () => {
  it.each([[1, '1 affaire ouverte ·'], [2, '2 affaires ouvertes ·']])('%i : « %s »', async (ouvertes, attendu) => {
    await renderScreen(<AffairesPage />, {
      handlers: [getJson('/crm/affaires', { data: Array.from({ length: ouvertes }, (_, i) => ({ id: i + 1, entreprise_id: 1, entreprise: 'ZZ', titre: null, etape: 'a_contacter', montant: null, chance: null, signature_prevue: null, raison_perte: null, close_le: null, updated_at: '2026-12-01T00:00:00Z', created_at: '2026-12-01T00:00:00Z' })), aujourdhui: '2026-12-27' }), OWNER, ...demo],
      consoleFeatures: 'open',
    });
    expect(await screen.findByText(new RegExp(`^${attendu}`))).toBeInTheDocument();
  });
});

describe('F12 — essai lancé pendant une autre lecture', () => {
  it('l’écran dit quoi faire, et le bouton est là pour le faire', async () => {
    await renderScreen(<OngletEssai site={SITE as unknown as SiteReglages} />, {
      handlers: [getJson('/collecte/sites/s1/passages', { data: [{ id: 'p', mode: 'essai', issue: 'pause', motif_arret: 'lecture_en_cours', debut_le: '2026-12-27T10:00:00Z', recette_version: 1, compteurs: {} }] }), OWNER, ...demo],
    });
    expect(await screen.findByText(/Rien n’a été lu\. Quand l’autre lecture est finie, cliquez de nouveau sur « Lancer un essai »\./)).toBeInTheDocument();
    await waitFor(() => { expect(screen.getByRole('button', { name: 'Lancer un essai' })).toBeEnabled(); });
  });
});
