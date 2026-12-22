/**
 * Démo — file LinkedIn (« prêt à cliquer »), prospects apporteurs d'affaires et apporteurs sous contrat.
 * Données fictives (domaines `.test`, références inventées). Lecture seule : aucun envoi, aucune suppression.
 */
import { http, HttpResponse, type HttpHandler } from 'msw';
import type { FileDuJour } from '@/features/prospection-linkedin/api';
import type { ProspectApporteur } from '@/features/prospects-apporteurs/ProspectsApporteursPage';
import type { Apporteur } from '@/features/apporteurs/types';
import { api, delai, erreur, filtrerTexte, lireRecherche, repondreEtatForce } from '../../outils';

const FILE: FileDuJour = {
  prospects: [
    { id: 'li-1', profil: 'https://www.linkedin.com/in/demo-profil-1/', entreprise: 'Atelier Exemple', score: 82, texte: 'Bonjour, votre atelier m’a intéressé : échangeons si vous le souhaitez.' },
    { id: 'li-2', profil: 'https://www.linkedin.com/in/demo-profil-2/', entreprise: 'Maison Modèle', score: 74, texte: 'Bonjour, je suis votre actualité avec intérêt. Seriez-vous ouvert à un échange ?' },
    { id: 'li-3', profil: 'https://www.linkedin.com/in/demo-profil-3/', entreprise: null, score: 61, texte: null },
  ],
  raison: null,
  arret: false,
  restants: { jour: 12, semaine: 58 },
};

const SITES = [
  { id: 'site-1', domaine: 'commerciaux-exemple.test', total: 3 },
  { id: 'site-2', domaine: 'reseau-modele.test', total: 2 },
];

const PROSPECTS: ProspectApporteur[] = [
  { id: 'pa-1', site_id: 'site-1', url: 'https://commerciaux-exemple.test/fiche/1', nom: 'Camille Exemple', telephone: '01 00 00 00 01', code_postal: '75001', departement: '75', region: 'Île-de-France' },
  { id: 'pa-2', site_id: 'site-1', url: 'https://commerciaux-exemple.test/fiche/2', nom: 'Dominique Modèle', telephone: '01 00 00 00 02', code_postal: '69001', departement: '69', region: 'Auvergne-Rhône-Alpes' },
  { id: 'pa-3', site_id: 'site-1', url: 'https://commerciaux-exemple.test/fiche/3', nom: null, telephone: null, code_postal: '13001', departement: '13', region: 'Provence-Alpes-Côte d’Azur' },
  { id: 'pa-4', site_id: 'site-2', url: 'https://reseau-modele.test/agent/4', nom: 'Claude Démo', telephone: '01 00 00 00 04', code_postal: '33000', departement: '33', region: 'Nouvelle-Aquitaine' },
  { id: 'pa-5', site_id: 'site-2', url: 'https://reseau-modele.test/agent/5', nom: 'Sam Fictif', telephone: null, code_postal: null, departement: null, region: null },
];

const APPORTEURS: Apporteur[] = [
  { id: 'ap-1', reference_externe: 'APP-DEMO-001', type: 'societe', statut: 'actif', contrat_signe_le: '2026-01-15T00:00:00Z', contrat_fin_le: '2027-01-14T00:00:00Z', emis_le: '2026-01-10T09:00:00Z', derniere_synchro_le: '2026-12-20T06:00:00Z', cree_le: '2026-01-10T09:00:00Z' },
  { id: 'ap-2', reference_externe: 'APP-DEMO-002', type: 'particulier', statut: 'actif', contrat_signe_le: '2026-03-02T00:00:00Z', contrat_fin_le: null, emis_le: '2026-02-27T09:00:00Z', derniere_synchro_le: '2026-12-20T06:00:00Z', cree_le: '2026-02-27T09:00:00Z' },
  { id: 'ap-3', reference_externe: 'APP-DEMO-003', type: 'particulier', statut: 'en_attente', contrat_signe_le: null, contrat_fin_le: null, emis_le: null, derniere_synchro_le: null, cree_le: '2026-11-05T09:00:00Z' },
  { id: 'ap-4', reference_externe: 'APP-DEMO-004', type: 'societe', statut: 'suspendu', contrat_signe_le: '2025-06-01T00:00:00Z', contrat_fin_le: '2026-05-31T00:00:00Z', emis_le: '2025-05-20T09:00:00Z', derniere_synchro_le: '2026-06-01T06:00:00Z', cree_le: '2025-05-20T09:00:00Z' },
];

export const handlers: HttpHandler[] = [
  http.get(api('/prospection-linkedin/file'), async ({ request }) => {
    await delai();
    const force = await repondreEtatForce(request, { ...FILE, prospects: [] });
    if (force) return force;
    return HttpResponse.json(FILE);
  }),

  http.get(api('/prospects-apporteurs'), async ({ request }) => {
    await delai();
    const force = await repondreEtatForce(request, { data: [], sites: [], page: 1, limite: 50, total: 0 });
    if (force) return force;
    const url = new URL(request.url);
    const site = url.searchParams.get('site_id') ?? '';
    const liste = filtrerTexte(PROSPECTS.filter((p) => site === '' || p.site_id === site), lireRecherche(request), ['nom', 'telephone', 'url']);
    return HttpResponse.json({ data: liste, sites: SITES, page: 1, limite: 50, total: liste.length });
  }),

  http.get(api('/crm/reseau-apporteurs'), async ({ request }) => {
    await delai();
    const force = await repondreEtatForce(request, { data: [], meta: { total: 0 } });
    if (force) return force;
    const statut = new URL(request.url).searchParams.get('statut') ?? '';
    const liste = filtrerTexte(APPORTEURS.filter((a) => statut === '' || a.statut === statut), lireRecherche(request), ['reference_externe']);
    return HttpResponse.json({ data: liste, meta: { total: liste.length } });
  }),

  http.get(api('/crm/reseau-apporteurs/:id'), async ({ params }) => {
    await delai();
    const a = APPORTEURS.find((x) => x.id === params['id']);
    return a ? HttpResponse.json({ data: a }) : erreur(404, 'introuvable', 'Apporteur introuvable.');
  }),
];
