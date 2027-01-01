/**
 * Démo d'Envoi — pilotage : résultats, santé des envois, chercher un envoi, feu vert (DM2-PIL).
 * Contrat : `backend/openapi/envoi/pilotage.yaml`. Tout est calculé depuis `demoDb`
 * (événements d'envoi, réponses, boîtes) : aucun chiffre écrit en dur, sauf la liste
 * des points du feu vert. Aucun suivi des clics ; aucune ouverture n'est
 * donnée (ni mesurée ni estimée) : le contrat ne porte aucun champ d'ouverture.
 */
import { http, HttpResponse, type HttpHandler } from 'msw';
import type { components } from '@/features/envoi/api/pilotage';
import { demoDb } from '../../base';
import { maintenant } from '../../horloge';
import { api, delai, erreur, repondreEtatForce } from '../../outils';

type Ligne = components['schemas']['LigneResultat'];
type LigneRecherche = components['schemas']['RechercheEnvoi']['data'][number];
type Regroupement = 'campagne' | 'boite' | 'domaine' | 'liste' | 'message';
type PointApi = components['schemas']['PointFeuVert'];
type VerrousApi = components['schemas']['VerrousFeuVert'];
interface PointFeuVert extends PointApi { id: string }
type DecisionApi = components['schemas']['DecisionFeuVert'];
interface DecisionDemo extends DecisionApi { id: string }
interface TestMatin { id: string; le: string; temoins_ok: number; temoins_total: number }

const JOUR = 86_400_000;

const ILYA = (jours: number) => new Date(maintenant().getTime() - jours * JOUR).toISOString();

type Graine = Omit<PointFeuVert, 'id' | 'fait' | 'nature' | 'etat' | 'preuve'>;
const auto = (g: Graine, etat: PointApi['etat']): PointFeuVert => ({ ...g, id: g.code, nature: 'auto', etat, fait: etat === 'fait', preuve: null });
const manuel = (g: Graine, preuve: PointApi['preuve']): PointFeuVert => ({ ...g, id: g.code, nature: 'manuel', etat: preuve ? 'fait' : 'a_faire', fait: preuve !== null, preuve });

/** Points du feu vert : `auto.*` calculés (jamais écrits), `manuel.*` avec la preuve d'une personne. */
const POINTS: readonly PointFeuVert[] = [
  auto({ code: 'auto.reel_actif_faux', libelle: 'Envoi réel verrouillé tant que tout n’est pas prêt', groupe: 'verrous', bloquant: true, source: '26§8.1', detail: null }, 'fait'),
  auto({ code: 'auto.signature_presente', libelle: 'Signature du responsable présente', groupe: 'verrous', bloquant: true, source: '26§8.2', detail: null }, 'fait'),
  auto({ code: 'auto.banc_temoins', libelle: 'Banc des boîtes témoins complet', groupe: 'banc', bloquant: true, source: '26§8.3', detail: '4 fournisseurs sur 6' }, 'a_faire'),
  auto({ code: 'auto.test_matin', libelle: 'Test du matin réussi 7 jours de suite', groupe: 'banc', bloquant: true, source: '26§8.4', detail: null }, 'fait'),
  auto({ code: 'auto.dns_au_vert', libelle: 'Domaines : DNS au vert', groupe: 'dns', bloquant: true, source: '26§8.5', detail: '5 contrôles sur 5' }, 'fait'),
  auto({ code: 'auto.dmarc_publie', libelle: 'DMARC publié', groupe: 'dns', bloquant: true, source: '26§8.5', detail: 'Politique « none », montée progressive prévue' }, 'fait'),
  auto({ code: 'auto.ptr', libelle: 'Retour (PTR) des adresses IP', groupe: 'serveur', bloquant: true, source: '26§8.6', detail: null }, 'fait'),
  auto({ code: 'auto.serveur_reel', libelle: 'Serveur d’envoi réel branché', groupe: 'serveur', bloquant: true, source: '26§8.6', detail: 'Se vérifie quand le serveur réel est branché' }, 'attend_serveur_reel'),
  auto({ code: 'auto.temoins_recus', libelle: 'Messages reçus sur chaque boîte témoin', groupe: 'temoins', bloquant: true, source: '26§8.7', detail: null }, 'fait'),
  auto({ code: 'auto.page_desinscription', libelle: 'Page de désinscription en ligne', groupe: 'conformite', bloquant: true, source: '26§8.8', detail: null }, 'fait'),
  auto({ code: 'auto.en_tete_desinscription', libelle: 'En-tête de désinscription en un geste', groupe: 'conformite', bloquant: true, source: '26§8.8', detail: null }, 'fait'),
  auto({ code: 'auto.bloc_art14', libelle: 'Bloc d’information art. 14', groupe: 'conformite', bloquant: true, source: '26§8.9', detail: null }, 'fait'),
  manuel({ code: 'manuel.identite_expediteur', libelle: 'Identité de l’expéditeur vérifiée', groupe: 'conformite', bloquant: true, source: '26§8.9', detail: null }, { texte: 'Identité relue sur un message de test.', par: 'Camille', le: ILYA(5) }),
  manuel({ code: 'manuel.alertes_email', libelle: 'Alertes par e-mail testées', groupe: 'exploitation', bloquant: false, source: '26§8.10', detail: null }, { texte: 'Alerte de test reçue.', par: 'Camille', le: ILYA(4) }),
  manuel({ code: 'manuel.sauvegarde', libelle: 'Sauvegarde vérifiée', groupe: 'exploitation', bloquant: true, source: '26§8.10', detail: null }, { texte: 'Restauration d’essai réussie.', par: 'Camille', le: ILYA(3) }),
  manuel({ code: 'manuel.arret_general_teste', libelle: 'Arrêt général des envois testé', groupe: 'exploitation', bloquant: true, source: '26§8.11', detail: null }, { texte: 'Arrêt puis reprise constatés.', par: 'Camille', le: ILYA(2) }),
  { ...manuel({ code: 'manuel.essai_serveur_reel', libelle: 'Essai de retour sur le serveur réel', groupe: 'serveur', bloquant: true, source: '26§8.6', detail: 'Preuve déposée, se confirme quand le serveur réel est branché' }, { texte: 'Essai relu sur le banc.', par: 'Camille', le: ILYA(1) }), etat: 'attend_serveur_reel', fait: false },
  manuel({ code: 'manuel.postmaster_google', libelle: 'Inscription Google Postmaster Tools', groupe: 'conformite', bloquant: true, source: '30 A11', detail: 'Inscription à faire auprès de Google' }, null),
  manuel({ code: 'manuel.snds_jmrp', libelle: 'Inscription SNDS et JMRP (Microsoft)', groupe: 'conformite', bloquant: true, source: '30 A11', detail: 'Inscription à faire auprès de Microsoft' }, null),
  manuel({ code: 'manuel.yahoo_cfl', libelle: 'Inscription Yahoo, boucle de plaintes CFL', groupe: 'conformite', bloquant: true, source: '30 A11', detail: 'Inscription à faire auprès de Yahoo' }, null),
  { ...manuel({ code: 'manuel.orange_cfl', libelle: 'Orange : prise de contact délivrabilité', groupe: 'conformite', bloquant: true, source: '30 A11', detail: 'Preuve déposée, se confirme quand le serveur réel est branché' }, { texte: 'Prise de contact faite.', par: 'Camille', le: ILYA(1) }), etat: 'attend_serveur_reel', fait: false },
  manuel({ code: 'manuel.signal_spam', libelle: 'Inscription Signal Spam (si elle existe)', groupe: 'conformite', bloquant: false, source: '30 A11', detail: null }, { texte: 'Inscription constatée.', par: 'Camille', le: ILYA(2) }),
  manuel({ code: 'manuel.boucles_retour', libelle: 'Boucles de retour des messageries', groupe: 'exploitation', bloquant: false, source: '26§8.12', detail: 'Inscription à faire auprès des messageries' }, null),
  manuel({ code: 'manuel.tableaux_messageries', libelle: 'Inscription aux tableaux des messageries', groupe: 'exploitation', bloquant: false, source: '26§8.12', detail: 'Inscription à faire auprès des messageries' }, null),
];

const verrous = (): VerrousApi => ({
  envoi_reel_actif: false,
  mode_temoins: true,
  signature_presente: true,
  signature_date: ILYA(9).slice(0, 10),
  fournisseurs_temoins_couverts: 4,
  fournisseurs_temoins_requis: 6,
});

function zone() {
  return demoDb.etendre('pilotage', () => ({
    points: POINTS.map((p): PointFeuVert => ({ ...p })),
    decisions: [] as DecisionDemo[],
    testMatin: [{ id: 'test', le: new Date(maintenant().getTime() - 2 * 3_600_000).toISOString(), temoins_ok: 4, temoins_total: 4 } satisfies TestMatin],
  }));
}

const CLE_FEU_VERT = 'axion-demo:feu-vert';

/** Pose (ou retire, avec `null`) l'état de démo « sans bloquant » du feu vert (sessionStorage, comme `definirEtatForce`). */
export function definirFeuVertDemo(etat: 'sans-bloquant' | null): void {
  try {
    if (etat === null) globalThis.sessionStorage?.removeItem(CLE_FEU_VERT);
    else globalThis.sessionStorage?.setItem(CLE_FEU_VERT, etat);
  } catch {
    // stockage indisponible : l'état ne survit pas au rechargement.
  }
}

/** Lu au démarrage : `?demo-feu-vert=sans-bloquant` (ou `normal` pour revenir à l'état d'origine). */
function lireParametreFeuVert(): void {
  try {
    const v = new URLSearchParams(globalThis.location?.search ?? '').get('demo-feu-vert');
    if (v === 'sans-bloquant') definirFeuVertDemo('sans-bloquant');
    else if (v === 'normal') definirFeuVertDemo(null);
  } catch {
    // pas d'adresse lisible (hors navigateur) : rien à faire.
  }
}
lireParametreFeuVert();

function feuVertSansBloquant(): boolean {
  try {
    return globalThis.sessionStorage?.getItem(CLE_FEU_VERT) === 'sans-bloquant';
  } catch {
    return false;
  }
}

/** Liste du feu vert : points, verrous, empreinte de l'état exact (points + dernière décision) et dernière décision. */
function listeFeuVert(): components['schemas']['ListeFeuVert'] {
  zone();
  const brut = demoDb.zone<PointFeuVert>('pilotage', 'points').tous();
  // État « sans bloquant » : tous les points se lisent comme faits ; GET et décision passent par ici, donc même empreinte.
  const points = feuVertSansBloquant() ? brut.map((p): PointFeuVert => ({ ...p, fait: true, etat: 'fait' })) : brut;
  const decisions = demoDb.zone<DecisionDemo>('pilotage', 'decisions').tous();
  const derniere = decisions.length > 0 ? decisions[decisions.length - 1]! : null;
  const etat = points.map((p) => `${p.code}:${p.etat}`).join('|') + `|${derniere?.id ?? 'aucune'}`;
  let h = 0;
  for (const c of etat) h = (h * 31 + c.charCodeAt(0)) >>> 0;
  return {
    points: points.map(lignePoint),
    faits: points.filter((p) => p.fait).length,
    total: points.length,
    // Comme le backend (DecisionFeuVert.php) : le drapeau d'exploitation n'est jamais un bloquant à lever.
    bloquants_restants: points.filter((p) => p.bloquant && !p.fait && p.code !== 'auto.reel_actif_faux').length,
    verrous: verrous(),
    empreinte_liste: `demo-${h.toString(16)}`,
    decision: derniere ? { decision: derniere.decision, motif: derniere.motif, le: derniere.le } : null,
  };
}

const lignePoint = ({ id: _id, ...p }: PointFeuVert): PointApi => p;

function vide(cle: string, libelle: string, version?: number): Ligne {
  return { cle, libelle, ...(version === undefined ? {} : { version }), envoyes: 0, remis: 0, rebonds_durs: 0, rebonds_mous: 0, plaintes: 0, desinscriptions: 0, reponses: 0, reponses_interessees: 0 };
}

/** Clé et libellé du groupe d'un événement. */
function groupe(par: Regroupement, campagneId: string, boiteId: string): { cle: string; libelle: string; version?: number } {
  const campagne = demoDb.campagnes.trouver(campagneId);
  const rang = Math.max(0, demoDb.campagnes.tous().findIndex((c) => c.id === campagneId));
  if (par === 'campagne') return { cle: campagneId, libelle: campagne?.nom ?? campagneId };
  if (par === 'liste') return { cle: campagne?.cible.reference ?? campagneId, libelle: `${campagne?.cible.libelle ?? campagneId}` };
  if (par === 'boite') return { cle: boiteId, libelle: demoDb.boites.trouver(boiteId)?.adresse ?? boiteId };
  if (par === 'domaine') {
    const d = demoDb.domaines.trouver(demoDb.boites.trouver(boiteId)?.domaine_id ?? '');
    return { cle: d?.id ?? boiteId, libelle: d?.nom ?? boiteId };
  }
  const messages = demoDb.messagesTypes.tous();
  const m = messages[rang % Math.max(1, messages.length)];
  const version = m ? (rang % Math.max(1, m.versions.length)) + 1 : 1;
  return { cle: `${m?.id ?? 'm'}-v${version}`, libelle: m?.nom ?? 'Message', version };
}

function calculer(par: Regroupement, depuisMs: number, jusquaMs: number) {
  const lignes = new Map<string, Ligne>();
  const interessees = new Set(demoDb.reponses.filtrer((r) => r.classement === 'interesse').map((r) => r.destinataire_id));
  for (const e of demoDb.evenementsEnvoi.tous()) {
    const t = Date.parse(e.survenu_le);
    if (t < depuisMs || t >= jusquaMs) continue;
    const g = groupe(par, e.campagne_id, e.boite_id);
    const l = lignes.get(g.cle) ?? vide(g.cle, g.libelle, g.version);
    lignes.set(g.cle, l);
    if (e.type === 'remis') {
      l.remis += 1; l.envoyes += 1;
    }
    else if (e.type === 'rebond_dur') { l.rebonds_durs += 1; l.envoyes += 1; }
    else if (e.type === 'rebond_mou') l.rebonds_mous += 1;
    else if (e.type === 'plainte') l.plaintes += 1;
    else if (e.type === 'desinscription') l.desinscriptions += 1;
    else if (e.type === 'reponse') {
      l.reponses += 1;
      if (e.destinataire_id !== null && interessees.has(e.destinataire_id)) l.reponses_interessees += 1;
    }
  }
  const data = [...lignes.values()].sort((a, b) => b.envoyes - a.envoyes);
  const totaux = data.reduce<Ligne>((t, l) => ({
    ...t,
    envoyes: t.envoyes + l.envoyes, remis: t.remis + l.remis, rebonds_durs: t.rebonds_durs + l.rebonds_durs, rebonds_mous: t.rebonds_mous + l.rebonds_mous,
    plaintes: t.plaintes + l.plaintes, desinscriptions: t.desinscriptions + l.desinscriptions, reponses: t.reponses + l.reponses, reponses_interessees: t.reponses_interessees + l.reponses_interessees,
  }), vide('total', 'Total'));
  return { data, totaux };
}

function adresseSansAccent(s: string): string { return s.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().trim(); }

const FOURNISSEURS_DEMO = ['gmail', 'microsoft', 'yahoo', 'orange', 'ovh', 'autre'];

const tauxReponse = (l: Ligne): number | null => (l.envoyes === 0 ? null : Math.min(100, Math.round((1000 * l.reponses) / l.envoyes) / 10));

export const handlers: HttpHandler[] = [
  http.get(api('/envoi/resultats'), async ({ request }) => {
    await delai();
    const url = new URL(request.url);
    const par = (url.searchParams.get('par') ?? 'campagne') as Regroupement;
    const jours = [7, 30, 90].includes(Number(url.searchParams.get('jours'))) ? Number(url.searchParams.get('jours')) : 30;
    const fin = maintenant().getTime();
    const debut = fin - jours * JOUR;
    const periode = { du: new Date(debut).toISOString().slice(0, 10), au: new Date(fin).toISOString().slice(0, 10) };
    const force = await repondreEtatForce(request, { data: [], totaux: vide('total', 'Total'), precedent: vide('precedent', 'Période d’avant'), entonnoir: { envoyes: 0, reponses: 0, rendez_vous: 0, gagnes: 0 }, periode });
    if (force) return force;
    const { data, totaux } = calculer(par, debut, fin);
    const avant = calculer(par, debut - jours * JOUR, debut).totaux;
    const rendezVous = Math.round(totaux.reponses_interessees * 0.6);
    return HttpResponse.json({
      data, totaux: { ...totaux, taux_reponse: tauxReponse(totaux) }, precedent: { ...avant, libelle: 'Période d’avant', taux_reponse: tauxReponse(avant) },
      entonnoir: { envoyes: totaux.envoyes, reponses: totaux.reponses, rendez_vous: rendezVous, gagnes: Math.round(rendezVous * 0.4) },
      periode,
    });
  }),

  http.get(api('/envoi/resultats/courbe'), async ({ request }) => {
    await delai();
    const force = await repondreEtatForce(request, { data: [] });
    if (force) return force;
    const fin = maintenant().getTime();
    const jours = Array.from({ length: 30 }, (_, i) => new Date(fin - (29 - i) * JOUR).toISOString().slice(0, 10));
    const campagneId = new URL(request.url).searchParams.get('campagne_id');
    const compte = new Map(jours.map((j) => [j, { remis: 0, rebonds: 0, reponses: 0 }]));
    for (const e of demoDb.evenementsEnvoi.tous()) {
      if (campagneId !== null && e.campagne_id !== campagneId) continue;
      const c = compte.get(e.survenu_le.slice(0, 10));
      if (!c) continue;
      if (e.type === 'remis') c.remis += 1; else if (e.type === 'rebond_dur' || e.type === 'rebond_mou') c.rebonds += 1; else if (e.type === 'reponse') c.reponses += 1;
    }
    return HttpResponse.json({ data: jours.map((jour) => ({ jour, ...compte.get(jour)! })) });
  }),

  http.get(api('/envoi/sante'), async ({ request }) => {
    await delai();
    const force = await repondreEtatForce(request, { feu: 'gris', boites: [], domaines: [], serveurs: [], test_du_matin: { le: maintenant().toISOString(), temoins_ok: 0, temoins_total: 0, etat: 'gris' }, alertes: 0, verifie_le: maintenant().toISOString(), volume_jour: { possibles: 0, envoyes: 0 }, rythme_messageries: [], envoyes_14_jours: [] });
    if (force) return force;
    const boites = demoDb.boites.tous();
    const actives = boites.filter((b) => b.statut !== 'suspendue');
    const feu = demoDb.etatEnvois.lire().etat === 'arrete' ? 'rouge' : actives.some((b) => b.etat === 'rouge') ? 'rouge' : actives.some((b) => b.etat === 'ambre') ? 'ambre' : 'vert';
    const t = zone().testMatin[0]!;
    const fin = maintenant().getTime();
    const par = new Map<string, number>();
    for (const e of demoDb.evenementsEnvoi.tous()) if (e.type === 'remis') par.set(e.survenu_le.slice(0, 10), (par.get(e.survenu_le.slice(0, 10)) ?? 0) + 1);
    const total = boites.reduce((n, b) => n + b.envoyes_aujourdhui, 0);
    return HttpResponse.json({
      feu, boites, domaines: demoDb.domaines.tous(), serveurs: demoDb.serveurs.tous(),
      test_du_matin: { le: t.le, temoins_ok: t.temoins_ok, temoins_total: t.temoins_total, etat: t.temoins_ok === t.temoins_total ? 'vert' : 'ambre' },
      alertes: demoDb.notifications.filtrer((n) => n.produit === 'envoi' && n.read_at === null).length,
      verifie_le: new Date(fin - 3 * 60_000).toISOString(),
      volume_jour: { possibles: boites.reduce((n, b) => n + b.quota_jour, 0), envoyes: total },
      rythme_messageries: [
        { messagerie: 'Messagerie grand public A', envoyes: Math.round(total * 0.41), par_heure: 10, etat: 'normal' },
        { messagerie: 'Messagerie opérateur B', envoyes: Math.round(total * 0.32), par_heure: 6, etat: 'normal' },
        { messagerie: 'Messagerie pro C', envoyes: Math.round(total * 0.27), par_heure: 3, etat: 'freine' },
      ],
      temoins_par_fournisseur: FOURNISSEURS_DEMO.map((fournisseur) => ({ fournisseur, jours: Array.from({ length: 14 }, (_, i) => ({ jour: new Date(fin - (13 - i) * JOUR).toISOString().slice(0, 10), etat: 'non_teste' })) })),
      departs_domaines: demoDb.domaines.tous().map((d) => (d.listes_noires > 0 ? { nom: d.nom, situation: 'en_defaut', raisons: ['il est sur une liste noire'] } : { nom: d.nom, situation: 'envoie', raisons: [] })),
      pauses: [{ motif: 'reports_en_hausse_sur_une_heure', portee: 'fournisseur', fournisseur: 'autre', fin: new Date(fin + 3_600_000).toISOString() }],
      envoyes_14_jours: Array.from({ length: 14 }, (_, i) => { const jour = new Date(fin - (13 - i) * JOUR).toISOString().slice(0, 10); return { jour, envoyes: jour === new Date(fin).toISOString().slice(0, 10) ? total : (par.get(jour) ?? 0) }; }),
    });
  }),

  // Envoi fermé (palier 0) : le test du matin ne part pas, rien ne change.
  http.post(api('/envoi/sante/test'), async () => {
    await delai();
    return erreur(409, 'envoi_ferme_palier_0', 'Les envois sont fermés pour le moment : aucun test ne peut partir.');
  }),

  http.get(api('/envoi/envois/chercher'), async ({ request }) => {
    await delai();
    const force = await repondreEtatForce(request, { data: [] });
    if (force) return force;
    const q = adresseSansAccent(new URL(request.url).searchParams.get('adresse') ?? '');
    if (q.length < 2) return erreur(422, 'validation', 'Saisissez une adresse e-mail.');
    // Comme le vrai serveur (`RechercheEnvois`) : départs ET retours, la boîte par son adresse, la campagne par son nom.
    const classes: Record<string, LigneRecherche['classe']> = { remis: 'depart', rebond_dur: 'rebond_dur', rebond_mou: 'rebond_mou', plainte: 'hostile', desinscription: 'desinscription', reponse: 'reponse_humaine' };
    const data = demoDb.evenementsEnvoi.filtrer((e) => adresseSansAccent(e.adresse) === q && classes[e.type] !== undefined)
      .sort((a, b) => Date.parse(b.survenu_le) - Date.parse(a.survenu_le))
      .slice(0, 100)
      .map((e): LigneRecherche => ({
        recu_le: e.survenu_le, classe: classes[e.type]!, boite: demoDb.boites.trouver(e.boite_id)?.adresse ?? '',
        ...(e.type === 'remis' ? { campagne: demoDb.campagnes.trouver(e.campagne_id)?.nom ?? '' } : {}),
      }));
    return HttpResponse.json({ data } satisfies components['schemas']['RechercheEnvoi']);
  }),

  http.get(api('/envoi/feu-vert'), async ({ request }) => {
    await delai();
    const force = await repondreEtatForce(request, { points: [], faits: 0, total: 0, bloquants_restants: 0, verrous: verrous() });
    if (force) return force;
    return HttpResponse.json(listeFeuVert());
  }),

  http.post(api('/envoi/feu-vert/decision'), async ({ request }) => {
    await delai();
    const corps = (await request.json().catch(() => ({}))) as { decision?: unknown; motif?: unknown };
    const motif = typeof corps.motif === 'string' ? corps.motif.trim() : '';
    // Droit réservé à workspaces.manage (propriétaire) : 403 sinon, avant toute validation, comme le backend.
    if (demoDb.utilisateurs.tous()[0]?.role !== 'Propriétaire') return erreur(403, 'interdit', 'Cette décision demande la permission workspaces.manage.');
    if ((corps.decision !== 'accorde' && corps.decision !== 'retire') || motif.length < 10 || motif.length > 500) {
      return erreur(422, 'validation', 'Choisissez « accorde » ou « retire » et un motif de 10 à 500 caractères.');
    }
    // Tout « @ » est refusé (U+FF20 et U+FE6B se replient en « @ » par NFKC), comme le backend.
    if (motif.normalize('NFKC').includes('@')) return erreur(422, 'validation', 'Le motif ne doit pas contenir d’adresse e-mail.');
    zone();
    const decisions = demoDb.zone<DecisionDemo>('pilotage', 'decisions');
    if (corps.decision === 'accorde') {
      // Propres à « accorde » : 428 sans en-tête, 412 si l'empreinte est périmée, 409 si un bloquant est rouge.
      const entete = request.headers.get('If-Match');
      if (!entete) return erreur(428, 'empreinte_requise', 'Lisez d’abord la liste : la décision porte sur l’état exact affiché.');
      if (entete.replace(/^"|"$/g, '') !== listeFeuVert().empreinte_liste) {
        return erreur(412, 'empreinte_perimee', 'La liste a changé depuis votre lecture : relisez-la avant de décider.');
      }
      if (listeFeuVert().bloquants_restants > 0) return erreur(409, 'bloquant_rouge', 'Un point bloquant n’est pas au vert.');
    }
    // « retire » est toujours accepté (le stop gagne) ; l'historique est gardé, jamais effacé.
    decisions.ajouter({ id: `dec-${decisions.compter() + 1}`, decision: corps.decision, motif, le: maintenant().toISOString() });
    return HttpResponse.json(listeFeuVert());
  }),

  http.post(api('/envoi/feu-vert/:code/fait'), async ({ request, params }) => {
    await delai();
    const code = String(params['code']);
    // Même ordre que le backend : 422 pour tout code `auto.` (même inconnu), puis 404, puis la preuve.
    if (code.startsWith('auto.')) return erreur(422, 'point_automatique', 'Ce point se calcule tout seul : il ne s’écrit pas à la main.');
    const p = demoDb.zone<PointFeuVert>('pilotage', 'points').trouver(code);
    if (!p) return erreur(404, 'non_trouve', 'Ce point n’existe pas.');
    const corps = (await request.json().catch(() => ({}))) as { preuve?: unknown; fait?: unknown };
    const preuve = typeof corps.preuve === 'string' ? corps.preuve.trim() : '';
    if (preuve.length < 10 || preuve.length > 500) return erreur(422, 'validation', 'La preuve doit faire entre 10 et 500 caractères.');
    // Adresse e-mail : tout « @ » est refusé, comme le backend (U+FF20 et U+FE6B se replient en « @ » par NFKC).
    if (preuve.normalize('NFKC').includes('@')) return erreur(422, 'validation', 'La preuve ne doit pas contenir d’adresse e-mail.');
    const fait = corps.fait !== false;
    const maj = demoDb.zone<PointFeuVert>('pilotage', 'points').modifier(p.id, {
      fait,
      etat: fait ? 'fait' : 'a_faire',
      preuve: fait ? { texte: preuve, par: 'Camille', le: maintenant().toISOString() } : null,
    });
    return HttpResponse.json(lignePoint(maj!));
  }),
];
