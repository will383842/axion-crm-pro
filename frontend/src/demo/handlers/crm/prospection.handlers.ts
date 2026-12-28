/**
 * Démo — file LinkedIn (« prêt à cliquer »), prospects apporteurs d'affaires et apporteurs du réseau.
 * Données fictives (domaines `.test`, références inventées). Lecture seule : aucun envoi, aucune suppression.
 */
import { http, HttpResponse, type HttpHandler } from 'msw';
import type { FileDuJour } from '@/features/prospection-linkedin/api';
import type { ProspectApporteur } from '@/features/prospects-apporteurs/ProspectsApporteursPage';
import type { FicheProposee, PropositionProspect } from '@/features/prospects-apporteurs/PropositionsProspectsPage';
import type { ValeurVue } from '@/features/prospects-apporteurs/origines';
import { ETAPES, type Apporteur, type Etape } from '@/features/apporteurs/types';
import { api, delai, erreur, filtrerTexte, lireRecherche, repondreEtatForce } from '../../outils';

const FILE: FileDuJour = {
  prospects: [
    { id: 'li-1', profil: 'https://profil-demo-1.example.test/', entreprise: 'Atelier Exemple', score: 82, texte: 'Bonjour, votre atelier m’a intéressé : échangeons si vous le souhaitez.' },
    { id: 'li-2', profil: 'https://profil-demo-2.example.test/', entreprise: 'Maison Modèle', score: 74, texte: 'Bonjour, je suis votre actualité avec intérêt. Seriez-vous ouvert à un échange ?' },
    { id: 'li-3', profil: 'https://profil-demo-3.example.test/', entreprise: null, score: 61, texte: null },
  ],
  raison: null,
  arret: false,
  restants: { jour: 12, semaine: 58 },
};

const SITES = [
  { id: 'site-1', domaine: 'commerciaux-exemple.test', total: 3 },
  { id: 'site-2', domaine: 'reseau-modele.test', total: 2 },
];

const PROSPECTS: Array<ProspectApporteur & { url: string }> = [
  { id: 'pa-1', site_id: 'site-1', url: 'https://commerciaux-exemple.test/fiche/1', nom: 'Camille Exemple', telephone: '01 00 00 00 01', code_postal: '75001', departement: '75', region: 'Île-de-France' },
  { id: 'pa-2', site_id: 'site-1', url: 'https://commerciaux-exemple.test/fiche/2', nom: 'Dominique Modèle', telephone: '01 00 00 00 02', code_postal: '69001', departement: '69', region: 'Auvergne-Rhône-Alpes' },
  { id: 'pa-3', site_id: 'site-1', url: 'https://commerciaux-exemple.test/fiche/3', nom: null, telephone: null, code_postal: '13001', departement: '13', region: 'Provence-Alpes-Côte d’Azur' },
  { id: 'pa-4', site_id: 'site-2', url: 'https://reseau-modele.test/agent/4', nom: 'Claude Démo', telephone: '01 00 00 00 04', code_postal: '33000', departement: '33', region: 'Nouvelle-Aquitaine' },
  { id: 'pa-5', site_id: 'site-2', url: 'https://reseau-modele.test/agent/5', nom: 'Sam Fictif', telephone: null, code_postal: null, departement: null, region: null },
];

// V2-04 — informations à vérifier : les décisions vivent en mémoire, le temps de la page.
const vue = (valeur: string | null, page: string, le: string): ValeurVue => ({ valeur, origine: 'collecte', site: new URL(page).hostname, url: page, passage_id: null, passage_le: le, vu_le: le, revu_le: le });
const aMain = (valeur: string, le: string): ValeurVue => ({ valeur, origine: 'manuelle', site: null, url: null, passage_id: null, passage_le: null, vu_le: le, revu_le: le });
const [VU_ANCIEN, VU_RECENT] = ['2026-10-12T07:30:00Z', '2026-12-18T07:30:00Z'];
const ficheDemo = (id: string): FicheProposee => {
  const p = PROSPECTS.find((x) => x.id === id)!;
  const champ = (v: string | null) => (v === null ? null : vue(v, p.url, VU_ANCIEN));
  return { id, site: new URL(p.url).hostname, url: p.url, premiere_vue_le: VU_ANCIEN, champs: { nom: champ(p.nom), telephone: champ(p.telephone), code_postal: champ(p.code_postal) }, oppositions: id === 'pa-4' ? ['appel', 'sms'] : [] };
};
const question = { reporte_le: null, recue_le: VU_RECENT, empreinte: 'demo', decidable: true, motif: null, champ: null };
let aVerifier: PropositionProspect[] = [
  { ...question, id: 1, type: 'conflit', champ: 'code_postal', fiches: [ficheDemo('pa-1')], proposee: vue('75002', 'https://reseau-modele.test/agent/1', VU_RECENT) },
  { ...question, id: 2, type: 'conflit', champ: 'telephone', fiches: [ficheDemo('pa-2')], proposee: vue('01 00 00 00 09', 'https://commerciaux-exemple.test/fiche/2', VU_RECENT) },
  { ...question, id: 3, type: 'fusion', motif: 'meme_telephone', fiches: [ficheDemo('pa-4'), ficheDemo('pa-5')] },
];

const SYNCHRO = { emis_le: '2026-12-20T05:55:00Z', derniere_synchro_le: '2026-12-20T06:00:00Z', cree_le: '2026-11-05T09:00:00Z' };
const candidat = (id: string, nom: string, etape: Etape, etape_le: string): Apporteur => ({ ...SYNCHRO, id, reference_externe: `site:candidat:demo-${id}`, prenom: 'Demo', nom, type: null, statut: 'en_attente', etape, etape_le, contrat_signe_le: null, contrat_fin_le: null });
const APPORTEURS: Apporteur[] = [
  { ...SYNCHRO, id: 'ap-1', reference_externe: 'APP-DEMO-001', type: 'societe', statut: 'actif', etape: 'actif', contrat_signe_le: '2026-01-15', contrat_fin_le: '2027-01-14' }, // sans nom : la référence
  { ...SYNCHRO, id: 'ap-2', reference_externe: 'APP-DEMO-002', prenom: 'Demo', nom: 'Érable', type: 'particulier', statut: 'actif', etape: 'actif', etape_le: '2026-03-02', contrat_signe_le: '2026-03-02', contrat_fin_le: null },
  { ...SYNCHRO, id: 'ap-4', reference_externe: 'APP-DEMO-004', prenom: 'Demo', nom: 'Tilleul', type: 'societe', statut: 'suspendu', etape: 'suspendu', etape_le: '2026-06-01', contrat_signe_le: '2025-06-01', contrat_fin_le: null },
  { ...SYNCHRO, id: 'ap-5', reference_externe: 'APP-DEMO-005', prenom: 'Demo', nom: 'Bouleau', type: 'particulier', statut: 'termine', etape: 'termine', etape_le: '2026-05-31', contrat_signe_le: '2025-06-01', contrat_fin_le: '2026-05-31' },
  candidat('ap-6', 'Chêne', 'contrat_signe', '2026-12-18'),
  candidat('ap-7', 'Hêtre', 'contrat_envoye', '2026-12-15'),
  candidat('ap-8', 'Noisetier', 'rendez_vous', '2026-12-22'),
  candidat('ap-3', 'Saule', 'prospect', '2026-12-10'),
  candidat('ap-9', 'Platane', 'sans_suite', '2026-11-30'),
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
    return HttpResponse.json({ data: liste, sites: SITES, page: 1, limite: 50, total: liste.length, a_decider: aVerifier.filter((p) => p.reporte_le === null).length });
  }),

  // AVANT `/prospects-apporteurs/:id`, comme sur le serveur.
  http.get(api('/prospects-apporteurs/propositions'), async ({ request }) => {
    await delai();
    const force = await repondreEtatForce(request, { data: [], totaux: { a_decider: 0, plus_tard: 0 }, page: 1, pages: 1 });
    if (force) return force;
    const url = new URL(request.url);
    const fiche = url.searchParams.get('prospect');
    const file = aVerifier.filter((p) => fiche === null || p.fiches.some((f) => f.id === fiche));
    const tard = file.filter((p) => p.reporte_le !== null);
    const maintenant = file.filter((p) => p.reporte_le === null);
    return HttpResponse.json({ data: url.searchParams.get('vue') === 'plus_tard' ? tard : maintenant, totaux: { a_decider: maintenant.length, plus_tard: tard.length }, page: 1, pages: 1 });
  }),

  http.post(api('/prospects-apporteurs/propositions/:id/decision'), async ({ params, request }) => {
    await delai();
    const { choix } = (await request.json()) as { choix: string };
    const p = aVerifier.find((x) => String(x.id) === params['id']);
    if (!p) return erreur(409, 'deja_tranchee', 'Cette question est déjà tranchée : rien n’a été changé une seconde fois.');
    aVerifier = choix === 'plus_tard' ? aVerifier.map((x) => (x === p ? { ...x, reporte_le: new Date().toISOString() } : x)) : aVerifier.filter((x) => x !== p);
    return HttpResponse.json({ data: { id: p.id } });
  }),

  http.get(api('/prospects-apporteurs/export'), async () => {
    await delai();
    return new HttpResponse(['Nom,Département', ...PROSPECTS.map((p) => `${p.nom ?? ''},${p.departement ?? ''}`)].join('\n'), { headers: { 'Content-Type': 'text/csv; charset=utf-8' } });
  }),

  http.get(api('/prospects-apporteurs/:id'), async ({ params }) => {
    await delai();
    const p = PROSPECTS.find((x) => x.id === params['id']);
    if (!p) return erreur(404, 'introuvable', 'Fiche introuvable.');
    const f = ficheDemo(p.id);
    const origines = [
      ...(['nom', 'telephone', 'code_postal'] as const).flatMap((champ) => (f.champs[champ] === null ? [] : [{ champ, retenue: true, ...f.champs[champ] }])),
      ...(p.region === null ? [] : [{ champ: 'region' as const, retenue: true, ...aMain(p.region, VU_RECENT) }]),
      ...aVerifier.flatMap((x) => (x.fiches[0]?.id === p.id && x.champ !== null && x.proposee ? [{ champ: x.champ, retenue: false, ...x.proposee }] : [])),
    ];
    return HttpResponse.json({ data: { ...p, vu_sur_sites: 1, oppositions: f.oppositions, sources: [], updated_at: VU_RECENT, origines, a_decider: aVerifier.filter((x) => x.fiches.some((y) => y.id === p.id)).length } });
  }),

  http.get(api('/crm/reseau-apporteurs'), async ({ request }) => {
    await delai();
    const force = await repondreEtatForce(request, { data: [], meta: { total: 0 } });
    if (force) return force;
    const etape = new URL(request.url).searchParams.get('etape');
    const trouves = filtrerTexte(APPORTEURS, lireRecherche(request), ['reference_externe', 'prenom', 'nom']);
    const liste = trouves.filter((a) => (etape === null ? a.etape !== 'sans_suite' : a.etape === etape));
    return HttpResponse.json({ data: liste, meta: { total: liste.length, par_etape: Object.fromEntries(ETAPES.map((e) => [e, trouves.filter((a) => a.etape === e).length])) } });
  }),

  http.get(api('/crm/reseau-apporteurs/:id'), async ({ params }) => {
    await delai();
    const a = APPORTEURS.find((x) => x.id === params['id']);
    return a ? HttpResponse.json({ data: a }) : erreur(404, 'introuvable', 'Apporteur introuvable.');
  }),

  // V2-31b — le lien de la console du site : un seul uuid est connu en démo (`00000000-0000-4000-8000-000000000001`).
  http.get(api('/crm/reseau/lien/:uuid'), async ({ params, request }) => {
    await delai();
    const force = await repondreEtatForce(request, null);
    if (force) return force;
    return params['uuid'] === '00000000-0000-4000-8000-000000000001'
      ? HttpResponse.json({ data: { id: 'ap-1' } })
      : HttpResponse.json({ erreur: 'introuvable' }, { status: 404 });
  }),
];
