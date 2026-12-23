/**
 * Démo — collectes lancées sur GitHub (V4-18). Comme un serveur neuf : interrupteur éteint, boutons gris.
 * Aucun geste d'écriture n'est servi. Données inventées.
 */
import { http, HttpResponse, type HttpHandler } from 'msw';
import type { CollecteGithubFiche, CollectesGithubReponse } from '@/features/collecte-github/types';
import { api, delai, repondreEtatForce } from '../../outils';

const MODE = { type: 'choix' as const, libelle: 'Mode', defaut: 'dry-run', choix: ['dry-run', 'apply'] };

const FICHES: CollecteGithubFiche[] = [
  {
    cle: 'prospection-find-websites', libelle: 'Sites web des entreprises', description: 'Recherche gratuite des sites web manquants.',
    duree_max_minutes: 3740, cout_estime: null, runs: [], erreur: null,
    parametres: { departments: { type: 'departements', libelle: 'Départements séparés par une espace (all = tous)', defaut: 'all' } },
  },
  {
    cle: 'pharmacies-sites', libelle: 'Pharmacies : sites web', description: 'Recherche gratuite des sites web manquants.',
    duree_max_minutes: 340, cout_estime: null, runs: [], erreur: null,
    parametres: { mode: MODE },
  },
];

export const handlers: HttpHandler[] = [
  http.get(api('/collecte/github'), async ({ request }) => {
    await delai();
    const force = await repondreEtatForce(request, { disponible: false, motif: 'eteint', explication: null, data: [] });
    if (force) return force;
    const reponse: CollectesGithubReponse = { disponible: false, motif: 'eteint', explication: 'Démonstration : le lancement est éteint.', data: FICHES };
    return HttpResponse.json(reponse);
  }),
];
