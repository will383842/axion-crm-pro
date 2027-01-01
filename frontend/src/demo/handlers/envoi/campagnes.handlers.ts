/**
 * Démo d'Envoi — campagnes : liste, gestes (lancer, arrêter, pause, reprise, terminer, dupliquer,
 * changer la date), calendrier, suivi et état de chaque destinataire.
 * Contrat : `backend/openapi/envoi/campagnes.yaml`.
 *
 * Aucun suivi des clics, aucune ouverture ; les
 * réponses sont l'indicateur principal.
 *
 * Rien ne se supprime : terminer une campagne la fige, la dupliquer en crée une
 * autre en brouillon.
 */
import { http, HttpResponse, type HttpHandler } from 'msw';
import { gestesPermis } from '@/features/envoi/campagnes/composants/GestesCampagne';
import { demoDb } from '../../base';
import { decalage, FUSEAU_DEMO, maintenant } from '../../horloge';
import { api, delai, envoiFerme, erreur, etatForce, filtrerTexte, lireRecherche, paginer, repondreEtatForce } from '../../outils';
import { handlersLiens } from './liens-campagne';

import type { PageDestinataires } from '@/features/envoi/campagnes/api';
import type { Campagne, Destinataire, EvenementEnvoi } from '../../donnees/types';

/** Objets du test A/B (les deux versions du premier message). */
const OBJETS_AB = ['Une idée pour votre prochain salon', 'Salon des artisans : on en parle ?'] as const;
/** Délai, en jours, de chaque message de la séquence. */
const DELAIS = [0, 4, 11, 18] as const;
/** Campagne de démo mise en pause par le frein par campagne (fiche seulement, hors des listes). */
const FREIN_DEMO = 'cmp-frein';
const FREIN = {
  frein: { code: 'rebonds_durs' as const, message: 'Mise en pause par le frein : 3 adresses mortes sur 62 personnes. Vérifiez la liste avant de reprendre.', le: '2027-01-12T09:00:00.000Z' },
  pauses_frein: 2,
};
/** U1 — domaine des boîtes de la campagne ; sans boîte, celui de la première boîte de la démo. */
function domaineDemo(c: Campagne): { nom: string | null; origine: 'boites' | 'repli' } {
  const boite = demoDb.boites.trouver(c.boites[0] ?? '') ?? demoDb.boites.tous()[0];
  return { nom: boite?.adresse.split('@')[1] ?? null, origine: c.boites.length > 0 ? 'boites' : 'repli' };
}

/**
 * Forme `CampagneSuivi` du contrat (R09) : sans `ab_objet`, avec `envoi_ferme` et `version`. La démo simule un serveur dont l'envoi est ouvert,
 * sauf avec `?demo-envoi=ferme` : elle répond alors comme le vrai serveur au palier 0.
 */
function suivi(c: Campagne | undefined) {
  if (c === undefined) return null;
  const reste: Partial<Campagne> = { ...c };
  delete reste.ab_objet;
  delete reste.exclure_deja_recus;
  // Démo : un message par personne, sauf relances ; jamais plus de personnes touchées que d'inscrites.
  return { ...reste, touches: Math.min(c.envoyes, c.total), etapes: Math.min(3, c.etapes), domaine: domaineDemo(c), envoi_ferme: envoiFerme(), version: 1, blocage: BLOCAGES_DEMO[String(c.id)]?.blocage ?? null, ...(String(c.id) === FREIN_DEMO ? FREIN : { frein: null, pauses_frein: 0 }) };
}

/**
 * B8-B — une campagne de démo par code de blocage (B8-A). Elles ne figurent dans la liste que lorsqu'une
 * recherche est saisie (« blocage ») : les comptes et listes des autres écrans de démo ne bougent pas ;
 * la fiche s'ouvre toujours par son identifiant (`cmp-blq-<code>`).
 */
const BLOCAGES_DEMO: Record<string, { statut: Campagne['statut']; blocage: { code: string; message: string } }> = Object.fromEntries(
  (
    [
      ['reglage_non_applique', 'programmee', 'Boîtes ou plafond choisis : l’envoi ne sait pas encore les appliquer. Renvoyez la campagne à valider et recréez-la sans eux.'],
      ['preparation_bloquee', 'programmee', 'La préparation de la campagne est bloquée.'],
      ['aucun_destinataire', 'programmee', 'La préparation est terminée mais aucun destinataire n’est retenu : élargissez la cible.'],
      ['segment_incomplet', 'programmee', 'Le segment choisi est en cours de calcul : son nombre de membres est provisoire. La campagne attend et reprendra seule quand le segment sera complet.'],
      ['frein_arret_general', 'en_cours', 'L’arrêt général est armé pour cet espace : rien ne part tant qu’il n’est pas levé.'],
      ['frein_pause_automatique', 'en_cours', 'Une pause automatique est active (réputation ou chauffe) : rien ne part tant qu’elle n’est pas levée.'],
      ['domaine_non_regle', 'en_cours', 'Le domaine nouveau.exemple n’est pas réglé : il arrête l’envoi de tout l’espace. Terminez ses réglages DNS, puis relancez le contrôle (Envoi, Domaines).'],
      ['domaine_reserve_clients', 'en_cours', 'Tous vos domaines de prospection sont réservés aux clients : rien ne part, les destinataires attendent. Ajoutez un domaine de prospection (Envoi, Domaines) ou changez le réglage.'],
      ['sequence_en_pause', 'en_cours', 'La séquence de la campagne est en pause : reprenez la campagne pour relancer les envois.'],
      ['identite_incomplete', 'en_cours', 'Il manque le bloc d’information (art. 14) : rien ne part, les destinataires attendent. Complétez la page « Identité de l’expéditeur » (Envoi, Réglages).'],
      ['type_entreprises_ferme', 'en_cours', 'Le type « entreprises » est fermé : 12 personnes attendent, sans être abandonnées. La campagne reprendra seule pour elles à sa réouverture : demandez-la au responsable du serveur.'],
    ] as const
  ).map(([code, statut, message]) => [`cmp-blq-${code}`, { statut, blocage: { code, message } }]),
);

function campagnesBlocageDemo(): Campagne[] {
  const modele = demoDb.campagnes.tous()[0];
  if (modele === undefined) return [];
  return Object.entries(BLOCAGES_DEMO).map(([id, { statut }]) => ({
    ...modele,
    id,
    nom: `Démo blocage — ${id.slice('cmp-blq-'.length).replaceAll('_', ' ')}`,
    statut,
    envoyes: 0,
    reponses: 0,
    reponses_interessees: 0,
    prochain_envoi_le: null,
  }));
}

function campagneFreinDemo(): Campagne | undefined {
  const modele = demoDb.campagnes.tous()[0];
  return modele === undefined ? undefined : { ...modele, id: FREIN_DEMO, nom: 'Démo frein par campagne', statut: 'en_pause', prochain_envoi_le: null };
}

const trouverCampagne = (id: string): Campagne | undefined =>
  demoDb.campagnes.trouver(id) ?? (id === FREIN_DEMO ? campagneFreinDemo() : campagnesBlocageDemo().find((c) => String(c.id) === id));
/** Campagne de démo dont la préparation a écarté des personnes qui avaient déjà reçu le message. */
const DEJA_RECUS_DEMO: Readonly<Record<string, number>> = { 'cmp-11': 12 };
/** Limite de refus affichée à côté du taux (en %). */
const LIMITE_REFUS = 0.02;
/** Plafond de messages par jour pour une campagne, toutes boîtes comprises. */
const PLAFOND_CAMPAGNE_JOUR = 80;

type Groupe = 'en_file' | 'partis' | 'refuses' | 'ont_repondu' | 'arretes' | 'exclus';

const GROUPES: Record<Destinataire['etat'], Groupe> = {
  a_envoyer: 'en_file',
  envoye: 'partis',
  remis: 'partis',
  rebond_mou: 'refuses',
  rebond_dur: 'refuses',
  a_repondu: 'ont_repondu',
  relances_annulees: 'arretes',
  desinscrit: 'exclus',
  plainte: 'exclus',
  exclu: 'exclus',
};

// ── Dates (Paris) ─────────────────────────────────────────────────────────

const formatJour = new Intl.DateTimeFormat('en-CA', { timeZone: FUSEAU_DEMO, year: 'numeric', month: '2-digit', day: '2-digit' });
const formatJourSemaine = new Intl.DateTimeFormat('en-US', { timeZone: FUSEAU_DEMO, weekday: 'short' });

/** Jour calendaire (AAAA-MM-JJ) d'un instant, à l'heure de Paris. */
function jourParis(iso: string | Date): string {
  return formatJour.format(typeof iso === 'string' ? new Date(iso) : iso);
}

function ajouterJours(jour: string, n: number): string {
  const d = new Date(`${jour}T12:00:00.000Z`);
  d.setUTCDate(d.getUTCDate() + n);
  return d.toISOString().slice(0, 10);
}

function estJourOuvre(jour: string): boolean {
  const j = formatJourSemaine.format(new Date(`${jour}T12:00:00.000Z`));
  return j !== 'Sat' && j !== 'Sun';
}

/** Lundi de la semaine du jour donné. */
function lundiDe(jour: string): string {
  const ordre = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
  const rang = ordre.indexOf(formatJourSemaine.format(new Date(`${jour}T12:00:00.000Z`)));
  return ajouterJours(jour, -Math.max(0, rang));
}

// ── Lecture de l'état d'un destinataire ───────────────────────────────────

function organisationsQuiOntRepondu(campagneId: string): Set<string> {
  const orgs = new Set<string>();
  for (const d of demoDb.destinataires.tous()) {
    if (d.campagne_id === campagneId && d.etat === 'a_repondu' && d.organisation) orgs.add(d.organisation);
  }
  return orgs;
}

function destinatairesAbsents(campagneId: string): Set<string> {
  return new Set(
    demoDb.reponses
      .filtrer((r) => r.campagne_id === campagneId && r.classement === 'absence' && r.destinataire_id !== null)
      .map((r) => String(r.destinataire_id)),
  );
}

/**
 * Ce que l'écran montre d'un destinataire :
 * · un contact dont une collègue de la même entreprise a déjà répondu est
 *   « arrêté pour l'entreprise » (ses relances sont annulées) ;
 * · une réponse « absent du bureau » met la suite en pause, sans l'arrêter ;
 */
function vue(d: Destinataire, campagne: Campagne, repondues: Set<string>, absents: Set<string>): Destinataire {
  const copie: Destinataire = { ...d };
  const reste = d.etat === 'a_envoyer' || ((d.etat === 'remis' || d.etat === 'envoye') && d.etape < campagne.etapes);
  if (reste && d.organisation && repondues.has(d.organisation)) {
    return { ...copie, etat: 'relances_annulees', motif: 'Un autre contact de l’entreprise a répondu' };
  }
  if (d.etat === 'a_repondu' && absents.has(d.id)) {
    return { ...copie, motif: 'Absent du bureau : la suite est en pause jusqu’au retour' };
  }
  return copie;
}

/** Le vrai serveur ne connaît pas « remis » (il dit « envoye ») : la démo rend les mêmes états. */
const commeLeServeur = (d: Destinataire): Destinataire => (d.etat === 'remis' ? { ...d, etat: 'envoye' } : d);

function destinatairesVus(campagne: Campagne): Destinataire[] {
  const repondues = organisationsQuiOntRepondu(campagne.id);
  const absents = destinatairesAbsents(campagne.id);
  return demoDb.destinataires.filtrer((d) => d.campagne_id === campagne.id).map((d) => vue(d, campagne, repondues, absents));
}

// ── Planning (calendrier, fin prévue) ─────────────────────────────────────

/** Messages prévus par jour ouvré, de la prochaine date d'envoi jusqu'à la fin de la liste. */
function planning(campagne: Campagne): Array<{ jour: string; prevus: number }> {
  if (campagne.statut !== 'en_cours' && campagne.statut !== 'programmee') return [];
  if (campagne.prochain_envoi_le === null) return [];
  const quota = campagne.boites.reduce((n, id) => n + (demoDb.boites.trouver(id)?.quota_jour ?? 0), 0);
  const parJour = Math.min(Math.max(quota, 0), PLAFOND_CAMPAGNE_JOUR);
  if (parJour === 0) return [];
  let reste = Math.max(0, campagne.total - campagne.envoyes);
  let jour = jourParis(campagne.prochain_envoi_le);
  const aujourdhui = jourParis(maintenant());
  if (jour < aujourdhui) jour = aujourdhui;
  const plan: Array<{ jour: string; prevus: number }> = [];
  for (let garde = 0; reste > 0 && garde < 120; garde += 1) {
    if (estJourOuvre(jour)) {
      const n = Math.min(parJour, reste);
      plan.push({ jour, prevus: n });
      reste -= n;
    }
    jour = ajouterJours(jour, 1);
  }
  return plan;
}

// ── Calculs de la fiche de suivi ──────────────────────────────────────────

const arrondi1 = (n: number) => Math.round(n * 10) / 10;
/** Part de 0 à 1, comme le vrai serveur (`CompteursCampagne::forme`). */
const part = (a: number, b: number) => (b === 0 ? 0 : Math.round((a / b) * 10_000) / 10_000);
const pourcent = (a: number, b: number) => (b === 0 ? 0 : arrondi1((a / b) * 100));

function evenementsDe(campagneId: string): EvenementEnvoi[] {
  return demoDb.evenementsEnvoi.filtrer((e) => e.campagne_id === campagneId);
}

/** Exportée pour les tests de l'écran (un test remplace la lecture de la fiche pour y poser `preparation` ou `envoi_ferme`). */
export function ficheDemo(campagne: Campagne) {
  return fiche(campagne);
}

/** Partition des destinataires de démo, même priorité que le serveur : chacun dans une seule case. */
function issuesDe(dests: Destinataire[], campagneFinie: boolean) {
  const issues = { opposition: 0, rebond_dur: 0, reponse: 0, rebond_mou: 0, arretee_autre: 0, terminee: 0, active: 0 };
  for (const d of dests) {
    if (d.etat === 'desinscrit' || d.etat === 'plainte') issues.opposition += 1;
    else if (d.etat === 'rebond_dur') issues.rebond_dur += 1;
    else if (d.etat === 'a_repondu') issues.reponse += 1;
    else if (d.etat === 'rebond_mou') issues.rebond_mou += 1;
    else if (d.etat === 'relances_annulees' || d.etat === 'exclu') issues.arretee_autre += 1;
    else if (campagneFinie) issues.terminee += 1;
    else issues.active += 1;
  }
  return issues;
}

/** « Visés, Retenus, Partis, Écartés » et la cible gardée ; rien avant la validation. */
function tableauDemo(campagne: Campagne, dests: Destinataire[], dejaRecus: number) {
  if (campagne.statut === 'brouillon' || campagne.statut === 'a_valider') return { bilan: null, cible_figee: null };
  const retenus = dests.length;
  const motifs = [
    { cle: 'opposition', libelle: 'Opposition ou refus', nombre: 2 },
    { cle: 'adresse_non_verifiee', libelle: 'Adresse non vérifiée', nombre: 7 },
    { cle: 'deja_contactee', libelle: 'Déjà contactée', nombre: dejaRecus + 3 },
    { cle: 'protegee', libelle: 'Cliente ou protégée (presse comprise)', nombre: 1 },
    { cle: 'sans_adresse', libelle: 'Pas d’adresse utilisable', nombre: 4 },
    { cle: 'type_non_ouvert', libelle: 'Type d’entreprise non ouvert, ou hors de votre choix', nombre: 0 },
  ];
  const ecartes = motifs.reduce((n, m) => n + m.nombre, 0);
  return {
    bilan: { vises: retenus + ecartes, retenus, partis: dests.filter((d) => d.etat !== 'a_envoyer').length, ecartes, motifs, provisoire: false },
    cible_figee: {
      type: 'audience' as const,
      nom: campagne.cible.libelle,
      membres: retenus + ecartes,
      delai_entreprise_jours: 90,
      delai_personne_jours: 90,
      calcule_le: campagne.cree_le,
      cree_le: campagne.cree_le,
    },
  };
}

function fiche(campagne: Campagne) {
  const dests = destinatairesVus(campagne);
  const compte = (groupe: Groupe) => dests.filter((d) => GROUPES[d.etat] === groupe).length;
  const partis = dests.filter((d) => d.etat !== 'a_envoyer');
  const refuses = compte('refuses');
  const desinscrits = dests.filter((d) => d.etat === 'desinscrit').length;
  const messages = demoDb.messagesTypes.tous();
  const reponses = demoDb.reponses.filtrer((r) => r.campagne_id === campagne.id);
  const events = evenementsDe(campagne.id);
  const envoyes = campagne.envoyes;
  const dejaRecus = DEJA_RECUS_DEMO[String(campagne.id)] ?? 0;

  const sequence = Array.from({ length: campagne.etapes }, (_, i) => {
    const etape = i + 1;
    const atteints = partis.filter((d) => d.etape >= etape || (etape === 1 && d.etat !== 'a_envoyer'));
    return {
      etape,
      message_id: messages[i % Math.max(1, messages.length)]?.id ?? 'msg-1',
      delai_jours: DELAIS[i] ?? 0,
      envoyes: atteints.length,
      reponses: dests.filter((d) => d.etat === 'a_repondu' && Math.max(1, d.etape) === etape).length,
      rebonds: dests.filter((d) => (d.etat === 'rebond_dur' || d.etat === 'rebond_mou') && Math.max(1, d.etape) === etape).length,
      refus: 0,
    };
  });

  const aujourdhui = jourParis(maintenant());
  const parJour = Array.from({ length: 7 }, (_, k) => {
    const jour = ajouterJours(aujourdhui, k - 6);
    return { jour, envoyes: events.filter((e) => e.type === 'remis' && jourParis(e.survenu_le) === jour).length };
  });

  const parBoite = campagne.boites.map((id) => {
    const boite = demoDb.boites.trouver(id);
    return {
      boite_id: id,
      adresse: boite?.adresse ?? String(id),
      envoyes: events.filter((e) => e.type === 'remis' && e.boite_id === id).length,
      reponses: reponses.filter((r) => r.boite_id === id).length,
      rebonds: events.filter((e) => (e.type === 'rebond_dur' || e.type === 'rebond_mou') && e.boite_id === id).length,
      plaintes: events.filter((e) => e.type === 'plainte' && e.boite_id === id).length,
      refus: 0,
    };
  });

  let ab: unknown = null;
  if (campagne.ab_objet) {
    const versions = (['A', 'B'] as const).map((version, rang) => {
      const siens = partis.filter((_, i) => i % 2 === rang);
      const rep = siens.filter((d) => d.etat === 'a_repondu').length;
      return { version, objet: OBJETS_AB[rang], envoyes: siens.length, reponses: rep, taux_reponse: pourcent(rep, siens.length), en_tete: false };
    });
    const premiere = versions[0]!;
    const seconde = versions[1]!;
    const enTete = premiere.taux_reponse >= seconde.taux_reponse ? premiere : seconde;
    enTete.en_tete = true;
    const fini = campagne.statut === 'terminee' || campagne.statut === 'arretee';
    ab = {
      versions,
      gagnant: fini ? enTete.version : null,
      choix_automatique_le: fini ? null : decalage({ heures: 22 }),
    };
  }

  const plan = planning(campagne);
  const dernierJour = plan[plan.length - 1]?.jour ?? null;

  return {
    maintenant: maintenant().toISOString(),
    campagne: suivi(campagne),
    ...tableauDemo(campagne, dests, dejaRecus),
    sequence,
    derniers_evenements: events
      .filter((e) => e.type !== 'remis')
      .sort((a, b) => b.survenu_le.localeCompare(a.survenu_le))
      .slice(0, 8),
    compteurs: {
      en_file: compte('en_file'),
      partis: compte('partis'),
      refuses,
      ont_repondu: compte('ont_repondu'),
      exclus: compte('exclus'),
      desinscrits,
      arretes_entreprise: compte('arretes'),
      en_pause_absence: dests.filter((d) => d.etat === 'a_repondu' && d.motif?.startsWith('Absent du bureau')).length,
      taux_refus: part(refuses, envoyes + refuses),
      limite_refus: LIMITE_REFUS,
      desinscriptions: partis.filter((d) => d.etat === 'desinscrit' || d.etat === 'plainte').length,
      taux_desinscription: part(partis.filter((d) => d.etat === 'desinscrit' || d.etat === 'plainte').length, partis.length),
      // L6-C : compteurs réels. Chaque destinataire tombe dans UNE seule case des issues (Σ issues = inscrits).
      inscrits: dests.length,
      envoyes,
      touches: partis.length,
      ouverts: null,
      reponses: dests.filter((d) => d.etat === 'a_repondu').length,
      rebonds_durs: dests.filter((d) => d.etat === 'rebond_dur').length,
      rebonds_mous: dests.filter((d) => d.etat === 'rebond_mou').length,
      oppositions: dests.filter((d) => d.etat === 'desinscrit' || d.etat === 'plainte').length,
      arretes_campagne: 0,
      exclus_preparation: compte('exclus') + dejaRecus,
      issues: issuesDe(dests, campagne.statut === 'terminee'),
    },
    // Démo : la préparation est toujours finie pour une campagne qui a dépassé « à valider » ; sans séquence, elle n'a pas démarré.
    preparation: campagne.statut === 'brouillon' || campagne.statut === 'a_valider' ? null : { etat: 'terminee', motif: null, inscrits: campagne.cible.total, membres: campagne.cible.total + dejaRecus, ...(dejaRecus > 0 ? { deja_recu: dejaRecus } : {}) },
    par_boite: parBoite,
    par_jour: parJour,
    ab,
    fin_prevue_le: dernierJour === null ? null : `${dernierJour}T17:00:00.000Z`,
  };
}

// ── Gestes ────────────────────────────────────────────────────────────────

function prochainIdentifiant(): string {
  const n = demoDb.campagnes.tous().reduce((max, c) => Math.max(max, Number(/^cmp-(\d+)$/.exec(String(c.id))?.[1] ?? 0)), 0);
  return `cmp-${String(n + 1).padStart(2, '0')}`;
}

function introuvable() {
  return erreur(404, 'campagne_introuvable', 'Cette campagne n’existe pas.');
}

const STATUTS: readonly Campagne['statut'][] = ['brouillon', 'a_valider', 'programmee', 'en_cours', 'en_pause', 'terminee', 'arretee'];
const GESTES_CLES = ['lancer', 'pause', 'reprise', 'terminer', 'arreter', 'date'] as const;
// Même règle que l'écran, par construction : dérivée de `gestesPermis` (aucune seconde liste à tenir à jour).
const GESTES_OUVERTS: Record<string, readonly Campagne['statut'][]> = Object.fromEntries(
  GESTES_CLES.map((g) => [g, STATUTS.filter((s) => gestesPermis(s)[g])]),
);

export const handlers: HttpHandler[] = [
  ...handlersLiens,
  http.get(api('/envoi/campagnes'), async ({ request }) => {
    await delai();
    const forcee = await repondreEtatForce(request, { data: [], meta: paginer([], request).meta, par_statut: {}, maintenant: maintenant().toISOString() });
    if (forcee) return forcee;
    const url = new URL(request.url);
    const statut = url.searchParams.get('statut');
    const recherche = lireRecherche(request);
    const toutes = [...demoDb.campagnes.tous(), ...(recherche.trim() !== '' ? campagnesBlocageDemo() : [])];
    const par_statut: Record<string, number> = {};
    for (const c of toutes) par_statut[c.statut] = (par_statut[c.statut] ?? 0) + 1;
    let liste = filtrerTexte(toutes, recherche, ['nom']);
    if (statut) liste = liste.filter((c) => c.statut === statut);
    return HttpResponse.json({ ...paginer(liste.map(suivi), request, 50), par_statut, maintenant: maintenant().toISOString() });
  }),

  // Avant `/:id` : « calendrier » ne doit pas être pris pour un identifiant.
  http.get(api('/envoi/campagnes/calendrier'), async ({ request }) => {
    await delai();
    const url = new URL(request.url);
    const du = url.searchParams.get('du') ?? lundiDe(jourParis(maintenant()));
    const au = url.searchParams.get('au') ?? ajouterJours(du, 6);
    const forcee = await repondreEtatForce(request, { maintenant: maintenant().toISOString(), du, au, data: [] });
    if (forcee) return forcee;

    const aujourdhui = jourParis(maintenant());
    const lignes = new Map<string, { jour: string; campagne_id: string; nom: string; statut: Campagne['statut']; prevus: number; envoyes: number }>();
    const ligne = (c: Campagne, jour: string) => {
      const cle = `${jour}|${c.id}`;
      let l = lignes.get(cle);
      if (!l) {
        l = { jour, campagne_id: String(c.id), nom: c.nom, statut: c.statut, prevus: 0, envoyes: 0 };
        lignes.set(cle, l);
      }
      return l;
    };
    for (const c of demoDb.campagnes.tous()) {
      for (const e of evenementsDe(String(c.id))) {
        if (e.type !== 'remis') continue;
        const jour = jourParis(e.survenu_le);
        if (jour < du || jour > au) continue;
        const l = ligne(c, jour);
        l.envoyes += 1;
        l.prevus += 1;
      }
      for (const p of planning(c)) {
        if (p.jour < du || p.jour > au) continue;
        if (p.jour < aujourdhui) continue;
        const l = ligne(c, p.jour);
        // Aujourd'hui, ce qui est déjà parti compte dans le quota du jour : on ne l'ajoute pas deux fois.
        l.prevus += p.jour === aujourdhui ? Math.max(0, p.prevus - l.envoyes) : p.prevus;
      }
    }
    const data = [...lignes.values()].sort((a, b) => a.jour.localeCompare(b.jour) || a.nom.localeCompare(b.nom, 'fr'));
    return HttpResponse.json({ maintenant: maintenant().toISOString(), du, au, data });
  }),

  http.get(api('/envoi/campagnes/:id'), async ({ request, params }) => {
    await delai();
    const etat = etatForce(request);
    if (etat === 'erreur' || etat === 'chargement') {
      const forcee = await repondreEtatForce(request, null);
      if (forcee) return forcee;
    }
    const campagne = trouverCampagne(String(params['id']));
    if (!campagne) return introuvable();
    return HttpResponse.json(fiche(campagne));
  }),

  http.get(api('/envoi/campagnes/:id/passages'), async ({ params }) => {
    await delai();
    const c = trouverCampagne(String(params['id']));
    if (!c) return introuvable();
    const f = tableauDemo(c, destinatairesVus(c), DEJA_RECUS_DEMO[String(c.id)] ?? 0);
    return HttpResponse.json({ data: [{ id: String(c.id), nom: c.nom, statut: c.statut, cree_le: c.cree_le, retenus: f.bilan?.retenus ?? 0, partis: f.bilan?.partis ?? 0, courant: true }] });
  }),

  http.get(api('/envoi/campagnes/:id/nouveaux'), async ({ params }) => {
    await delai();
    const c = trouverCampagne(String(params['id']));
    if (!c) return introuvable();
    return HttpResponse.json({ nombre: 24, complet: true, depuis: c.cree_le });
  }),

  http.get(api('/envoi/campagnes/:id/journal'), async ({ params }) => {
    await delai();
    const c = trouverCampagne(String(params['id']));
    if (!c) return introuvable();
    const data = c.statut === 'brouillon'
      ? []
      : [
          { le: c.cree_le, phrase: `Préparation commencée sur le public « ${c.cible.libelle} ». Délai entre deux campagnes : 90 jours par entreprise, 90 jours par personne.` },
          { le: c.cree_le, phrase: 'Camille Démo a validé la campagne.' },
        ];
    return HttpResponse.json({ data });
  }),

  http.get(api('/envoi/campagnes/:id/destinataires/export'), async ({ params }) => {
    await delai();
    const c = trouverCampagne(String(params['id']));
    if (!c) return introuvable();
    const lignes = destinatairesVus(c)
      .filter((d) => d.etat !== 'desinscrit')
      .map((d) => [d.prenom ?? '', d.nom ?? '', d.adresse, d.organisation ?? ''].join(';'));
    return new HttpResponse(['Prénom;Nom;Adresse;Organisation', ...lignes].join('\n'), { headers: { 'Content-Type': 'text/csv; charset=UTF-8' } });
  }),

  http.get(api('/envoi/campagnes/:id/destinataires'), async ({ request, params }) => {
    await delai();
    const campagne = demoDb.campagnes.trouver(String(params['id']));
    const forcee = await repondreEtatForce(request, { data: [], meta: paginer([], request).meta, groupes: { en_file: 0, partis: 0, refuses: 0, ont_repondu: 0, arretes: 0, exclus: 0 }, non_affichees: 0 } satisfies PageDestinataires);
    if (forcee) return forcee;
    if (!campagne) return introuvable();
    const url = new URL(request.url);
    const groupe = url.searchParams.get('groupe');
    const etat = url.searchParams.get('etat');
    let liste = destinatairesVus(campagne).map(commeLeServeur);
    const groupes = Object.fromEntries((['en_file', 'partis', 'refuses', 'ont_repondu', 'arretes', 'exclus'] as const).map((g) => [g, liste.filter((d) => GROUPES[d.etat] === g).length])) as PageDestinataires['groupes'];
    if (groupe) liste = liste.filter((d) => GROUPES[d.etat] === groupe);
    if (etat) liste = liste.filter((d) => d.etat === etat);
    const q = lireRecherche(request);
    if (q.trim() !== '') {
      const enrichis = liste.map((d) => ({ d, texte: `${d.prenom ?? ''} ${d.nom ?? ''} ${d.organisation ?? ''} ${d.adresse}` }));
      liste = filtrerTexte(enrichis, q, ['texte']).map((x) => x.d);
    }
    liste.sort((a, b) => (b.dernier_evenement_le ?? '').localeCompare(a.dernier_evenement_le ?? ''));
    // Même enveloppe que `DestinatairesCampagne::page` : les nombres par groupe ne dépendent pas du filtre.
    const page: PageDestinataires = { ...paginer(liste, request, 25), groupes, non_affichees: 0 };
    return HttpResponse.json(page);
  }),

  http.post(api('/envoi/campagnes/:id/lancer'), async ({ params }) => {
    await delai();
    const c = demoDb.campagnes.trouver(String(params['id']));
    if (!c) return introuvable();
    if (!GESTES_OUVERTS['lancer']!.includes(c.statut)) return erreur(409, 'transition_refusee', 'Seule une campagne programmée peut être lancée.');
    return HttpResponse.json(suivi(demoDb.campagnes.modifier(c.id, { statut: 'en_cours', prochain_envoi_le: decalage({ heures: 1 }) })));
  }),

  http.post(api('/envoi/campagnes/:id/arreter'), async ({ params }) => {
    await delai();
    const c = demoDb.campagnes.trouver(String(params['id']));
    if (!c) return introuvable();
    if (!GESTES_OUVERTS['arreter']!.includes(c.statut)) return erreur(409, 'transition_refusee', 'Cette campagne ne peut pas être arrêtée.');
    return HttpResponse.json(suivi(demoDb.campagnes.modifier(c.id, { statut: 'arretee', prochain_envoi_le: null })));
  }),

  http.post(api('/envoi/campagnes/:id/pause'), async ({ params }) => {
    await delai();
    const c = demoDb.campagnes.trouver(String(params['id']));
    if (!c) return introuvable();
    if (!GESTES_OUVERTS['pause']!.includes(c.statut)) return erreur(409, 'statut_incompatible', 'Seule une campagne en cours peut être mise en pause.');
    return HttpResponse.json(suivi(demoDb.campagnes.modifier(c.id, { statut: 'en_pause', prochain_envoi_le: null })));
  }),

  http.post(api('/envoi/campagnes/:id/reprise'), async ({ params }) => {
    await delai();
    const c = demoDb.campagnes.trouver(String(params['id']));
    if (!c) return introuvable();
    if (!GESTES_OUVERTS['reprise']!.includes(c.statut)) return erreur(409, 'statut_incompatible', 'Seule une campagne en pause peut reprendre.');
    return HttpResponse.json(suivi(demoDb.campagnes.modifier(c.id, { statut: 'en_cours', prochain_envoi_le: decalage({ heures: 1 }) })));
  }),

  http.post(api('/envoi/campagnes/:id/terminer'), async ({ params }) => {
    await delai();
    const c = demoDb.campagnes.trouver(String(params['id']));
    if (!c) return introuvable();
    if (!GESTES_OUVERTS['terminer']!.includes(c.statut)) return erreur(409, 'statut_incompatible', 'Cette campagne ne peut pas être terminée.');
    return HttpResponse.json(suivi(demoDb.campagnes.modifier(c.id, { statut: 'terminee', prochain_envoi_le: null })));
  }),

  http.post(api('/envoi/campagnes/:id/dupliquer'), async ({ request, params }) => {
    await delai();
    const c = demoDb.campagnes.trouver(String(params['id']));
    if (!c) return introuvable();
    const corps = (await request.json().catch(() => ({}))) as { nom?: unknown; garder_cible?: unknown; garder_messages?: unknown; exclure_deja_recus?: unknown; meme_campagne?: unknown };
    const nom = typeof corps.nom === 'string' && corps.nom.trim() !== '' ? corps.nom.trim() : `${c.nom} (copie)`;
    const exclure = corps.exclure_deja_recus !== false;
    // « La même campagne » : ceux qui l’ont reçue sont écartés, quelle que soit la case.
    const retires = exclure || (corps.meme_campagne ?? corps.garder_cible !== false) !== false;
    const copie: Campagne = {
      ...structuredClone(c),
      id: prochainIdentifiant(),
      nom,
      statut: 'brouillon',
      envoyes: 0,
      reponses: 0,
      reponses_interessees: 0,
      prochain_envoi_le: null,
      cree_le: maintenant().toISOString(),
      etapes: corps.garder_messages === false ? 1 : c.etapes,
      cible: retires ? { ...c.cible, total: Math.max(0, c.cible.total - c.envoyes) } : { ...c.cible },
      total: retires ? Math.max(0, c.total - c.envoyes) : c.total,
      exclure_deja_recus: exclure,
    };
    return HttpResponse.json(suivi(demoDb.campagnes.ajouter(copie)), { status: 201 });
  }),

  http.post(api('/envoi/campagnes/:id/date'), async ({ request, params }) => {
    await delai();
    const c = demoDb.campagnes.trouver(String(params['id']));
    if (!c) return introuvable();
    const corps = (await request.json().catch(() => ({}))) as { le?: unknown };
    const le = typeof corps.le === 'string' ? new Date(corps.le) : null;
    if (le === null || Number.isNaN(le.getTime())) return erreur(422, 'date_invalide', 'Cette date n’est pas valide.');
    if (le.getTime() <= maintenant().getTime()) return erreur(422, 'date_passee', 'Choisissez une date à venir.');
    if (!GESTES_OUVERTS['date']!.includes(c.statut)) return erreur(409, 'statut_incompatible', 'La date de cette campagne ne peut plus changer.');
    // Comme le serveur : 90 jours au plus.
    if (le.getTime() > maintenant().getTime() + 90 * 86_400_000) return erreur(422, 'validation', 'La date doit tomber dans les 90 prochains jours.');
    return HttpResponse.json(suivi(demoDb.campagnes.modifier(c.id, { prochain_envoi_le: le.toISOString() })));
  }),
];
