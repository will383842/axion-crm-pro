/**
 * Faux serveur de la section « Technique » (DM1-TEC) : vivier Roumanie,
 * historique des collectes (annuler, relancer), santé du système, moteurs d'IA,
 * serveurs relais (tester), rotation des accès, registre de l'IA.
 *
 * Toutes les routes existent déjà sur le vrai serveur : la démo ne fait que les
 * servir. Seule la carte « Sauvegardes » est nouvelle ; elle ne s'affiche que
 * si le résumé de santé porte `sauvegardes` (ce que le vrai serveur n'envoie pas).
 *
 * Rien ne se supprime : annuler pose le statut `cancelled`, relancer ajoute un passage.
 */
import { http, HttpResponse, type HttpHandler } from 'msw';
import { demoDb } from '../../base';
import {
  genererTechniqueDemo,
  type CasUsageIa,
  type EntreeRegistreIa,
  type FournisseurRelais,
  type PassageCollecte,
  type RotationAcces,
  type ReperesSante,
} from '../../donnees/crm/technique';
import { decalage, ilYa, maintenant } from '../../horloge';
import type { PassageJournal, SystemeCollecte } from '@/features/collecte/types';
import { api, delai, erreur, paginer, repondreEtatForce } from '../../outils';

/** Branche la zone `technique` sur `demoDb` (une seule fois ; les gestes de session sont rejoués). */
function zone(): void {
  demoDb.etendre('technique', (alea) => genererTechniqueDemo(alea));
}
zone();

const passages = () => demoDb.zone<PassageCollecte>('technique', 'passages');
const casUsage = () => demoDb.zone<CasUsageIa>('technique', 'casUsage');
const relais = () => demoDb.zone<FournisseurRelais>('technique', 'relais');
const rotations = () => demoDb.zone<RotationAcces>('technique', 'rotations');
const registre = () => demoDb.zone<EntreeRegistreIa>('technique', 'registre');
const sante = () => demoDb.zone<ReperesSante & { id: number }>('technique', 'sante');

/** Les passages que l'onglet (`statut`) et la recherche (`q`) demandent, du plus récent au plus ancien. */
function passagesChoisis(request: Request): PassageCollecte[] {
  const params = new URL(request.url).searchParams;
  const statut = params.get('statut') ?? '';
  const q = (params.get('q') ?? '').toLowerCase();
  return passages().tous()
    .filter((p) => (statut === '' || p.status === statut) && (q === '' || `${p.source} ${p.id}`.toLowerCase().includes(q)))
    .sort((a, b) => b.id - a.id);
}

const SANS_ARCHIVAGE: ReperesSante['archivages'] = {};

export const handlers: HttpHandler[] = [
  // ── Roumanie : le vivier (`GET /companies?filter[country_code]=RO`) est servi par entreprises.handlers.ts ──
  // ── Historique des collectes ────────────────────────────────────────────
  http.get(api('/scraper-runs'), async ({ request }) => {
    await delai();
    const force = await repondreEtatForce(request, { data: [], meta: { total: 0 } });
    if (force) return force;
    const page = paginer(passagesChoisis(request), request, 25);
    const tous = passages().tous();
    const par_statut = Object.fromEntries(['running', 'pending', 'success', 'partial', 'failed', 'cancelled'].map((s) => [s, tous.filter((p) => p.status === s).length]));
    return HttpResponse.json({ data: page.data, meta: { par_statut, total: page.meta.total, per_page: page.meta.per_page, current_page: page.meta.current_page, last_page: page.meta.last_page } });
  }),

  http.get(api('/scraper-runs/export'), async ({ request }) => {
    await delai();
    const lignes = passagesChoisis(request).map((p) => [p.id, p.source, p.status, p.started_at].join(','));
    return new HttpResponse(['Numéro,Source,État,Démarré le', ...lignes].join('\n'), { headers: { 'Content-Type': 'text/csv; charset=UTF-8' } });
  }),

  http.post(api('/scraper-runs/:id/cancel'), async ({ params }) => {
    await delai();
    const passage = passages().trouver(String(params['id']));
    if (!passage) return erreur(404, 'introuvable', 'Ce passage n’existe pas.');
    if (passage.status !== 'pending' && passage.status !== 'running') {
      return erreur(409, 'deja_termine', 'Ce passage est déjà terminé : il ne peut plus être annulé.');
    }
    const modifie = passages().modifier(passage.id, { status: 'cancelled', finished_at: maintenant().toISOString() });
    return HttpResponse.json(modifie);
  }),

  http.post(api('/scraper-runs/:id/retry'), async ({ params }) => {
    await delai();
    const passage = passages().trouver(String(params['id']));
    if (!passage) return erreur(404, 'introuvable', 'Ce passage n’existe pas.');
    if (passage.status === 'pending' || passage.status === 'running') {
      return erreur(409, 'en_cours', 'Ce passage est encore en cours : rien à relancer.');
    }
    const nouveau = passages().ajouter({
      ...passage,
      id: passages().prochainId(),
      status: 'running',
      error: null,
      latency_ms: null,
      started_at: maintenant().toISOString(),
      finished_at: null,
      response_payload: { companies_created: 0, companies_target: passage.response_payload.companies_target },
    });
    return HttpResponse.json(nouveau, { status: 201 });
  }),

  // ── Santé du système (avec la carte Sauvegardes, annoncée par `sauvegardes`) ──
  http.get(api('/observability/summary'), async ({ request }) => {
    await delai();
    const vide = {
      data: {
        waterfall_errors_24h: 0,
        hunter_quota_month: { used: 0, soft_limit: 500, percent: 0 },
        google_places_quota: { used: 0, soft_limit: 12000, percent: 0, pending_companies: 0 },
        archive_reasons: SANS_ARCHIVAGE,
        audience_failures_7d: 0,
        recent_events: [],
      },
    };
    const force = await repondreEtatForce(request, vide);
    if (force) return force;
    const repere = sante().tous()[0];
    if (!repere) return HttpResponse.json(vide);
    return HttpResponse.json({
      data: {
        waterfall_errors_24h: repere.erreurs_24h,
        hunter_quota_month: repere.quota_hunter,
        google_places_quota: repere.quota_places,
        archive_reasons: repere.archivages,
        audience_failures_7d: repere.echecs_audience_7j,
        recent_events: repere.evenements,
        sauvegardes: repere.sauvegardes,
        // Carte « Échanges avec le site » : chiffres fictifs.
        site_sync: { ingested_today: 4, ingested_7d: 27, last_ingested_at: ilYa(0, 8, 45) },
        outbound: { pending: 1, gave_up: 0 },
      },
    });
  }),

  // ── Moteurs d'IA ────────────────────────────────────────────────────────
  http.get(api('/llm/use-cases'), async ({ request }) => {
    await delai();
    const force = await repondreEtatForce(request, { data: [] });
    if (force) return force;
    return HttpResponse.json({ data: casUsage().tous() });
  }),

  // Coûts d'enrichissement (contrat `backend/openapi/crm/depenses-enrichissement.yaml`) : montants fictifs.
  http.get(api('/enrichissement/depenses'), async ({ request }) => {
    await delai();
    const force = await repondreEtatForce(request, { data: { unite: 'micro', total: { appels: 0, compte_micro: 0, reel_micro: 0 }, lignes: [] } });
    if (force) return force;
    const ligne = { mois: '2026-12', poste: 'recherche-web', appels: 12, compte_micro: 1_500_000, reel_micro: 1_200_000 };
    return HttpResponse.json({ data: { unite: 'micro', total: { appels: ligne.appels, compte_micro: ligne.compte_micro, reel_micro: ligne.reel_micro }, lignes: [ligne] } });
  }),

  http.get(api('/llm/usage/summary'), async ({ request }) => {
    await delai();
    const force = await repondreEtatForce(request, { summary: { total_eur: 0, tokens_in: 0, tokens_out: 0, by_provider: {}, by_use_case: {} } });
    if (force) return force;
    const parCas: Record<string, { cost_eur: number; tokens_in: number; tokens_out: number; calls: number }> = {};
    const parFournisseur: Record<string, number> = {};
    let total = 0;
    let entree = 0;
    let sortie = 0;
    for (const u of casUsage().tous()) {
      if (!u.enabled) continue;
      const calls = 180 + u.id * 95;
      const cout = Math.round(u.cost_cap_eur * (0.35 + (u.id % 4) * 0.12) * 100) / 100;
      const tin = calls * 420;
      const tout = calls * 130;
      parCas[u.slug] = { cost_eur: cout, tokens_in: tin, tokens_out: tout, calls };
      parFournisseur[u.primary_provider] = Math.round(((parFournisseur[u.primary_provider] ?? 0) + cout) * 100) / 100;
      total += cout;
      entree += tin;
      sortie += tout;
    }
    return HttpResponse.json({ summary: { total_eur: Math.round(total * 100) / 100, tokens_in: entree, tokens_out: sortie, by_provider: parFournisseur, by_use_case: parCas } });
  }),

  // ── Serveurs relais ─────────────────────────────────────────────────────
  http.get(api('/proxy-providers'), async ({ request }) => {
    await delai();
    const force = await repondreEtatForce(request, { data: [] });
    if (force) return force;
    return HttpResponse.json({ data: relais().tous() });
  }),

  http.post(api('/proxy-providers/:id/test'), async ({ params }) => {
    await delai();
    const fournisseur = relais().trouver(String(params['id']));
    if (!fournisseur) return erreur(404, 'introuvable', 'Ce fournisseur n’existe pas.');
    // Le résultat est fixe : le mobile reste indisponible, les autres répondent.
    const sain = fournisseur.enabled && fournisseur.type !== 'mobile';
    relais().modifier(fournisseur.id, { last_health_check_at: maintenant().toISOString(), last_health_status: sain ? 'healthy' : 'unhealthy' });
    return HttpResponse.json({ healthy: sain });
  }),

  // ── Rotation des accès ──────────────────────────────────────────────────
  http.get(api('/rotations'), async ({ request }) => {
    await delai();
    const force = await repondreEtatForce(request, { data: [] });
    if (force) return force;
    return HttpResponse.json({ data: rotations().tous() });
  }),

  // ── Registre de l'IA ────────────────────────────────────────────────────
  http.get(api('/ai-act/register'), async ({ request }) => {
    await delai();
    const force = await repondreEtatForce(request, { data: [] });
    if (force) return force;
    return HttpResponse.json({ data: registre().tous() });
  }),

  http.post(api('/ai-act/register'), async ({ request }) => {
    await delai();
    const saisie = (await request.json()) as { system_name: string; purpose: string; risk_class: 'minimal'; provider?: string; model?: string };
    const id = Math.max(0, ...registre().tous().map((e) => Number(e.id))) + 1;
    registre().ajouter({ ...saisie, id, impact_assessment: {}, dpia_url: null } as never);
    return HttpResponse.json({ data: { id } }, { status: 201 });
  }),

  // ── Collecte (V1-27) : systèmes du registre et leurs passages (données inventées) ──
  http.get(api('/collecte/systemes'), async ({ request }) => {
    await delai();
    const force = await repondreEtatForce(request, { data: [], menu: { systemes: 0, en_marche: 0, anomalies: 0, fermes: 0 } });
    if (force) return force;
    return HttpResponse.json({ data: SYSTEMES_DEMO(), menu: { systemes: 4, en_marche: 1, anomalies: 1, fermes: 1 } });
  }),
  http.get(api('/collecte/systemes/:cle/passages'), async ({ params }) => {
    await delai();
    const cle = String(params['cle']);
    if (!SYSTEMES_DEMO().some((x) => x.cle === cle)) return erreur(404, 'systeme_inconnu', 'Système de collecte inconnu.');
    const passagesDemo: PassageJournal[] =
      cle === 'signaux'
        ? [{ id: 'demo-passage-1', mode: 'essai', moteur: 'http', declencheur: 'planifie', debut_le: decalage({ heures: -10 }), fin_le: decalage({ heures: -10, minutes: 5 }), issue: 'reussi', compteurs: { pages_lues: 12 }, motif_arret: null }]
        : [];
    return HttpResponse.json({ data: passagesDemo });
  }),
];

function SYSTEMES_DEMO(): SystemeCollecte[] {
  return [
    { cle: 'signaux', libelle: 'Signaux (balayage de nuit)', executeur: 'laravel', etat: 'en_marche', dernier_contact: decalage({ minutes: -3 }), version: '1.0.0', ferme_par_drapeau: false, anomalie: false, dernier_passage: { debut_le: decalage({ heures: -10 }), fin_le: decalage({ heures: -10, minutes: 5 }), issue: 'reussi', mode: 'essai' }, prochain_passage: decalage({ heures: 14 }) },
    { cle: 'presse', libelle: 'Presse et médias', executeur: 'laravel', etat: 'arrete', dernier_contact: decalage({ jours: -2 }), version: null, ferme_par_drapeau: false, anomalie: true, dernier_passage: { debut_le: decalage({ jours: -2 }), fin_le: decalage({ jours: -2, minutes: 1 }), issue: 'echec', mode: 'essai' }, prochain_passage: decalage({ heures: 20 }) },
    { cle: 'google_places', libelle: 'Google Places (reprise)', executeur: 'laravel', etat: 'arrete', dernier_contact: null, version: null, ferme_par_drapeau: true, anomalie: false, dernier_passage: null, prochain_passage: null },
    { cle: 'navigateur', libelle: 'Exécuteur navigateur (Playwright)', executeur: 'navigateur', etat: 'arrete', dernier_contact: null, version: null, ferme_par_drapeau: false, anomalie: false, dernier_passage: null, prochain_passage: null },
  ];
}
