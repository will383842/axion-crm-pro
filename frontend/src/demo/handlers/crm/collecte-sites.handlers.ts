/**
 * Démo — sites de collecte (liste, fiche, recette, versions, passages, dépense). Lecture seule, données fictives
 * (domaines `.test`). Deux gestes seulement sont servis, en mémoire : l'essai (réussi) et la pause d'un site actif.
 */
import { http, HttpResponse, type HttpHandler } from 'msw';
import type { DepenseClaude, Passage, Recette, SiteReglages, SiteResume, VersionRecette } from '@/features/collecte/sites/types';
import { api, delai, erreur, filtrerTexte, lireRecherche, repondreEtatForce } from '../../outils';

const REGLAGES_DEFAUT = { clic_autorise: false, respect_robots: true, plafond_jour: 500, plafond_passage: 200, delai_ms: 1500, concurrence: 1, plage_horaire: '08:00-20:00', reel_ouvert: false, essai_refus: null, activation_refus: 'la collecte réelle est fermée' };

const SITES: SiteReglages[] = [
  { id: 'site-1', domaine: 'commerciaux-exemple.test', nom: 'Commerciaux Exemple', reseau: 'Réseau Exemple', statut: 'actif', ...REGLAGES_DEFAUT },
  { id: 'site-2', domaine: 'reseau-modele.test', nom: 'Réseau Modèle', reseau: null, statut: 'essai', ...REGLAGES_DEFAUT, plafond_jour: null },
  { id: 'site-3', domaine: 'annuaire-fictif.test', nom: null, reseau: null, statut: 'brouillon', ...REGLAGES_DEFAUT },
];

const resume = (s: SiteReglages): SiteResume => ({
  id: s.id, domaine: s.domaine, nom: s.nom, reseau: s.reseau, statut: s.statut, cree_le: '2026-09-01T08:00:00Z', modifie_le: '2026-12-01T08:00:00Z',
});

const RECETTE: Recette = {
  id: 'recette-1',
  version: 2, etat: 'active', moteur: 'http', origine: 'ecran', cree_le: '2026-11-10T09:00:00Z',
  definition: { liste: { selecteur: 'a.fiche' }, champs: { nom: 'h1', telephone: '.tel' } },
};
const VERSIONS: VersionRecette[] = [
  { version: 2, etat: 'active', moteur: 'http', origine: 'ecran', auteur: 'Démo', cout_claude_micro: 0, cree_le: '2026-11-10T09:00:00Z' },
  { version: 1, etat: 'remplacee', moteur: 'http', origine: 'developpeur', auteur: 'Démo', cout_claude_micro: 0, cree_le: '2026-10-02T09:00:00Z' },
];
const PASSAGES: Passage[] = [
  { id: 'pas-1', systeme: 'sites', recette_version: 2, mode: 'reel', moteur: 'http', declencheur: 'planifie', debut_le: '2026-12-20T02:00:00Z', fin_le: '2026-12-20T02:12:00Z', issue: 'reussi', compteurs: { fiches: 48 }, motif_arret: null },
  { id: 'pas-2', systeme: 'sites', recette_version: 1, mode: 'essai', moteur: 'http', declencheur: 'manuel', debut_le: '2026-10-03T10:00:00Z', fin_le: '2026-10-03T10:01:00Z', issue: 'arrete_plafond_passage', compteurs: { fiches: 10 }, motif_arret: 'Plafond du passage atteint' },
];
const DEPENSE: DepenseClaude = { mois: '2026-12', unite: 'micro', total_micro: 1_250_000 };

const trouver = (id: unknown) => SITES.find((s) => s.id === id);

export const handlers: HttpHandler[] = [
  http.get(api('/collecte/sites'), async ({ request }) => {
    await delai();
    const force = await repondreEtatForce(request, { data: [], page: 1, limite: 25, total: 0 });
    if (force) return force;
    const url = new URL(request.url);
    const archives = url.searchParams.get('archives') === '1';
    const liste = filtrerTexte(SITES.filter((s) => archives || s.statut !== 'archive').map(resume), lireRecherche(request), ['domaine', 'nom']);
    return HttpResponse.json({ data: liste, page: 1, limite: 25, total: liste.length });
  }),
  http.get(api('/collecte/sites/:id'), async ({ params }) => {
    await delai();
    const s = trouver(params['id']);
    return s ? HttpResponse.json({ data: s }) : erreur(404, 'introuvable', 'Site introuvable.');
  }),
  http.get(api('/collecte/sites/:id/recette'), async ({ params }) => {
    await delai();
    return trouver(params['id']) ? HttpResponse.json({ data: RECETTE }) : erreur(404, 'introuvable', 'Site introuvable.');
  }),
  http.get(api('/collecte/recettes/:id/reparation'), async () => {
    await delai();
    return HttpResponse.json({ data: { disponible: false, motif: 'la réparation avec Claude n’est pas ouverte dans la démonstration', a_reparer: false, depense_micro: 1_250_000, plafond_micro: 20_000_000, proposition: null } });
  }),
  http.get(api('/collecte/sites/:id/recettes'), async ({ params }) => {
    await delai();
    return trouver(params['id']) ? HttpResponse.json({ data: VERSIONS }) : erreur(404, 'introuvable', 'Site introuvable.');
  }),
  http.get(api('/collecte/sites/:id/passages'), async ({ params }) => {
    await delai();
    return trouver(params['id']) ? HttpResponse.json({ data: PASSAGES }) : erreur(404, 'introuvable', 'Site introuvable.');
  }),
  http.post(api('/collecte/sites/:id/passages'), async ({ params }) => {
    await delai();
    if (!trouver(params['id'])) return erreur(404, 'introuvable', 'Site introuvable.');
    const maintenant = new Date().toISOString();
    const essai: Passage = { id: `pas-essai-${PASSAGES.length}`, systeme: 'sites', recette_version: 2, mode: 'essai', moteur: 'http', declencheur: 'ecran', debut_le: maintenant, fin_le: maintenant, issue: 'reussi', compteurs: { fiches: 5 }, motif_arret: null };
    PASSAGES.unshift(essai);
    return HttpResponse.json({ data: { id: essai.id, mode: 'essai', issue: 'en_cours' } }, { status: 202 });
  }),
  http.put(api('/collecte/sites/:id/reglages'), async ({ params, request }) => {
    await delai();
    const s = trouver(params['id']);
    const { statut } = (await request.json()) as { statut?: string };
    if (!s) return erreur(404, 'introuvable', 'Site introuvable.');
    if (statut !== 'en_pause') return erreur(422, 'demo', 'Geste non servi par la démonstration.');
    s.statut = 'en_pause';
    return HttpResponse.json({ statut: 'modifie', data: s, audit_id: 1 });
  }),
  http.get(api('/collecte/depense-claude'), async () => {
    await delai();
    return HttpResponse.json({ data: DEPENSE });
  }),
];
