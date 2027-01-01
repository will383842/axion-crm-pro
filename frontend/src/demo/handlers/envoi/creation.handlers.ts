/**
 * Démo d'Envoi — création de campagne en 5 étapes, messages types et éditeur
 * (lot DM2-ASS). Contrat : `backend/openapi/envoi/creation.yaml`.
 *
 * Le même tableau `handlers` sert à la démo, aux tests Vitest et à l'e2e.
 * Rien ne part : « M'envoyer un test » ne contacte personne, la validation ne
 * crée qu'une ligne dans `demoDb.campagnes`. Rien ne se supprime (règle n° 2) :
 * un message type s'archive, une validation s'annule en remettant en brouillon.
 *
 * Données propres à la zone (brouillons, état de validation des messages) :
 * `demoDb.etendre('creation', …)`, donc rejouées après rechargement.
 */
import { http, HttpResponse, type HttpHandler } from 'msw';
import type { components } from '@/features/envoi/api/creation';
import { demoDb } from '../../base';
import { IDENTIFIANTS_DEMO } from '../../donnees';
import { MAINTENANT_ISO, decalage } from '../../horloge';
import { ajouterSequenceDeCampagne } from './sequences.handlers';
import { api, delai, envoiFerme, erreur, etatForce, lireRecherche, filtrerTexte, normaliser, repondreEtatForce } from '../../outils';
import { nomEtiquette } from '@/lib/etiquettes';

type S = components['schemas'];
type Cible = S['Cible'];
type Brouillon = S['Brouillon'];
type ContenuEtape = S['ContenuEtape'];
type EtapeSequence = S['EtapeSequence'];
type SaisieMessage = S['SaisieMessage'];
type ControleContenu = S['ControleContenu'];
type Controle = S['Controle'];
type MessageTypeEtat = S['MessageTypeEtat'];
type CibleProposee = S['CibleProposee'];
type ChampUtilise = S['ChampUtilise'];
type BlocReutilisable = S['BlocReutilisable'];

// ── Données de la zone ────────────────────────────────────────────────────

/** État de validation d'un message type (le contrat commun n'en porte pas). */
interface EtatMessage {
  id: string;
  /** Statut hors archivage : on archive sans rien perdre, on peut désarchiver. */
  base: 'brouillon' | 'a_relire' | 'valide';
  archive: boolean;
  version_validee: number | null;
  bloc_information: boolean;
}

type BrouillonDemo = Brouillon;

interface ZoneCreation {
  brouillons: BrouillonDemo[];
  etats: EtatMessage[];
  blocs: BlocReutilisable[];
}

function fabriquerZone(): ZoneCreation {
  return {
    brouillons: [],
    // Les autres messages (créés plus tard) sont « valides » tant qu'aucun état
    // n'est noté : voir `etatDe`.
    etats: [
      { id: 'msg-1', base: 'valide', archive: false, version_validee: 3, bloc_information: true },
      { id: 'msg-2', base: 'valide', archive: false, version_validee: 2, bloc_information: true },
      { id: 'msg-3', base: 'a_relire', archive: false, version_validee: null, bloc_information: true },
      { id: 'msg-4', base: 'brouillon', archive: false, version_validee: null, bloc_information: true },
    ],
    blocs: [
      { id: 'bloc-signature', nom: 'Signature', texte: '{{signature|L’équipe}}', utilise: 12 },
      { id: 'bloc-appel', nom: 'Appel : 15 minutes au téléphone', texte: 'Seriez-vous disponible 15 minutes au téléphone cette semaine ?', utilise: 5 },
      { id: 'bloc-rdv', nom: 'Lien de rendez-vous', texte: 'Choisissez un créneau qui vous convient : https://rdv.example.test/claire', utilise: 4 },
      { id: 'bloc-revenir', nom: 'Retour en douceur', texte: 'Je me permets de revenir vers vous.', utilise: 7 },
      { id: 'bloc-merci', nom: 'Remerciement', texte: 'Merci d’avance pour votre retour.', utilise: 6 },
      { id: 'bloc-salon', nom: 'Date du salon', texte: 'Le salon des artisans de Vienne ouvre le 12 mars.', utilise: 3 },
    ],
  };
}

function zone() {
  demoDb.etendre('creation', fabriquerZone);
  return {
    brouillons: demoDb.zone<BrouillonDemo>('creation', 'brouillons'),
    etats: demoDb.zone<EtatMessage>('creation', 'etats'),
    blocs: demoDb.etendre('creation', fabriquerZone).blocs,
  };
}

function etatDe(id: string): EtatMessage {
  const connu = zone().etats.trouver(id);
  if (connu) return connu;
  const message = demoDb.messagesTypes.trouver(id);
  return { id, base: 'valide', archive: false, version_validee: message?.version_courante ?? 1, bloc_information: true };
}

function statutDe(e: EtatMessage): S['StatutMessage'] {
  return e.archive ? 'archive' : e.base;
}

function avecEtat(m: { id: string }): MessageTypeEtat {
  const message = demoDb.messagesTypes.trouver(m.id)!;
  const e = etatDe(m.id);
  return structuredClone({
    id: message.id,
    nom: message.nom,
    version_courante: message.version_courante,
    versions: message.versions,
    utilise_par: message.utilise_par,
    statut: statutDe(e),
    version_validee: e.version_validee,
    bloc_information: e.bloc_information,
    a_corriger: (() => { const v = message.versions.at(-1); return v ? champsACorriger(v.objet, v.objet_b ?? '', v.corps) : []; })(),
  });
}

function noterEtat(id: string, patch: Partial<EtatMessage>): void {
  const { etats } = zone();
  if (etats.trouver(id)) etats.modifier(id, patch);
  else etats.ajouter({ ...etatDe(id), ...patch });
}

// ── Cibles et comptes ─────────────────────────────────────────────────────

/** Retraits d'office : oppositions, clients et affaires en cours, adresses partagées. */
function retraitsDOffice(joignables: number): { opposition: number; clients: number; adresses_partagees: number } {
  return {
    opposition: Math.round(joignables * 0.0567),
    clients: Math.round(joignables * 0.0464),
    adresses_partagees: Math.round(joignables * 0.0155),
  };
}

function toutesLesCibles(entreprise: string | null): CibleProposee[] {
  const cibles: CibleProposee[] = [];
  const ajouter = (type: CibleProposee['type'], reference: string, libelle: string, joignables: number) => {
    const r = retraitsDOffice(joignables);
    cibles.push({ type, reference, libelle, joignables, total: joignables + r.opposition + r.clients + r.adresses_partagees });
  };
  if (entreprise !== null) {
    const e = demoDb.entreprises.trouver(entreprise);
    if (e) {
      const nb = Math.max(1, demoDb.contacts.filtrer((c) => c.company_id === e.id).length);
      ajouter('carnet', `entreprise-${e.id}`, `Entreprise · ${e.denomination}`, nb);
    }
  }
  for (const t of demoDb.etiquettes.tous()) if (t.usage_count > 0) ajouter('etiquette', t.slug, t.slug, t.usage_count);
  for (const a of demoDb.audiences.tous()) ajouter('audience', String(a.id), a.name, a.member_count);
  for (const l of demoDb.listes.tous()) ajouter('liste', String(l.id), l.nom, l.personnes);
  return cibles;
}

function trouverCible(cible: Cible): CibleProposee | undefined {
  const entreprise = cible.type === 'carnet' && cible.reference.startsWith('entreprise-') ? cible.reference.slice('entreprise-'.length) : null;
  return toutesLesCibles(entreprise).find((c) => c.type === cible.type && c.reference === cible.reference);
}

/** Comme le serveur (`ExclusionsLibres`), en plus simple : un élément illisible bloque, il n'est jamais ignoré. */
const EXCLUSIONS_ILLISIBLES = 'Un élément de « Exclure aussi » est illisible : écrivez des noms d’organisation (2 caractères au moins) ou des domaines comme exemple.fr, séparés par une virgule, jamais une adresse e-mail (100 éléments au plus).';
const MOTS_SOCIETE = /^(sas?|sasu|sarl|eurl|groupe|france)$/;
/** Une étoile ailleurs qu'en tête, ou un domaine mêlé à d'autres mots (sauf un nom de société, « Essai.com SAS »). */
function domaineMalEcrit(e: string): boolean {
  const mots = normaliser(e).trim().replace(/^\*\./, '').split(/\s+/);
  const domaines = mots.filter((m) => /[a-z0-9-]\.[a-z]{2,}/.test(m)).length;
  return mots.some((m) => m.includes('*')) || (mots.length > 1 && domaines > 0 && (domaines > 1 || mots.filter((m) => MOTS_SOCIETE.test(m)).length !== mots.length - 1));
}
function exclusionsIllisibles(cible: Cible | undefined): boolean {
  const liste = cible?.exclusions_libres ?? [];
  return liste.length > 100 || liste.some((e) => e.includes('@') || domaineMalEcrit(e) || normaliser(e).replace(/[^a-z0-9]/g, '').length < 2);
}

/** Comme le serveur (`DateDepart`) : le motif d'une date de départ passée, à l'heure de Paris. */
function departPasse(c: ContenuEtape): string | null {
  if (c.depart_immediat === true || !c.debut_le || Date.parse(c.debut_le) > Date.parse(MAINTENANT_ISO)) return null;
  const le = new Date(c.debut_le);
  const dit = (o: Intl.DateTimeFormatOptions) => new Intl.DateTimeFormat('fr-FR', { timeZone: 'Europe/Paris', ...o }).format(le);
  return `La date de départ est passée (${dit({ day: '2-digit', month: '2-digit', year: 'numeric' })} à ${dit({ hour: '2-digit', minute: '2-digit' })}, heure de Paris) : choisissez une nouvelle date, ou le départ au clic sur « Lancer ».`;
}

/** Combien de personnes retire chaque exclusion saisie à la main : 6 par domaine, 4 par organisation, aucune pour « introuvable ». */
function retraitsSaisis(jetons: readonly string[] | undefined, joignables: number): { element: string; ecartees: number; restent_contactees: number }[] {
  return (jetons ?? []).map((j) => j.trim()).filter((j) => j !== '')
    .map((element) => ({ element, ecartees: normaliser(element) === 'introuvable' ? 0 : Math.min(joignables, /^\S+\.[a-z]{2,}\.?$/i.test(element) ? 6 : 4), restent_contactees: 0 }));
}

function estimer(cible: Cible): { total: number; exclus: number; restant: number; exclusions: Record<string, number>; exclusions_evaluees: boolean; complet: boolean; a_informer: { ecartees: number; attendront: number }; exclusions_par_element?: { element: string; ecartees: number; restent_contactees: number }[] } {
  const trouvee = trouverCible(cible);
  const joignables = trouvee?.joignables ?? 0;
  const r = retraitsDOffice(joignables);
  const parElement = retraitsSaisis(cible.exclusions_libres, joignables);
  const saisies = Math.min(joignables, parElement.reduce((n, x) => n + x.ecartees, 0));
  const exclus = r.opposition + r.clients + r.adresses_partagees + saisies;
  return {
    total: (trouvee?.total ?? 0),
    exclus,
    restant: Math.max(0, joignables - saisies),
    exclusions: { opposition: r.opposition, clients: r.clients, adresses_partagees: r.adresses_partagees, saisies },
    exclusions_evaluees: true,
    complet: true,
    a_informer: { ecartees: 0, attendront: 0 },
    ...(parElement.length > 0 ? { exclusions_par_element: parElement } : {}),
  };
}

// ── Champs de fusion, rendu et contrôleur de contenu ──────────────────────

/** Copie de `VariablesMessage::pourEcran()`, tenue égale au serveur par `backend/tests/fixtures/envoi/champs-ecran.json` (test vitest et test PHP). */
export const CHAMPS_DEMO: S['ChampFusion'][] = [
  { nom: 'prenom', libelle: 'Prénom', insertion: '{{prenom|Madame, Monsieur}}' },
  { nom: 'nom', libelle: 'Nom', insertion: '{{nom|Madame, Monsieur}}' },
  { nom: 'organisation', libelle: 'Entreprise', insertion: '{{organisation|votre entreprise}}' },
  { nom: 'ville', libelle: 'Ville', insertion: '{{ville|votre ville}}' },
  { nom: 'fonction', libelle: 'Fonction', insertion: '{{fonction|votre fonction}}' },
  { nom: 'signature', libelle: 'Signature', insertion: '{{signature|L’équipe}}' },
];
export const CORPS_PROPOSE_DEMO = `Bonjour ${CHAMPS_DEMO[0]!.insertion},\n\n\n\n${CHAMPS_DEMO[5]!.insertion}`;
/** Part des personnes de la démo sans cette valeur. */
const PART_MANQUANTE: Record<string, number> = { prenom: 0.03, ville: 0.1, fonction: 0.2 };

interface ChampTrouve { nom: string; repli: string | null }

function champsDe(texte: string): ChampTrouve[] {
  return [...texte.matchAll(/\{\{([^{}|]*)(?:\|([^{}]*))?\}\}/gu)].map((m) => ({ nom: m[1]!.trim(), repli: (m[2] ?? '').trim() || null }));
}

/** Comme le serveur (`VariablesMessage::refus`, en plus simple) : champ inconnu, sans repli, ou accolade seule. */
export function champsACorriger(...textes: string[]): string[] {
  const motifs = textes.flatMap((texte) => [
    ...champsDe(texte).filter((c) => !CHAMPS_DEMO.some((x) => x.nom === c.nom) || c.repli === null).map((c) => `{{${c.nom}}}`),
    ...(texte.replace(/\{\{[^{}]*\}\}/gu, ' ').match(/[{}]+(?:[^{}\n]{0,60}[{}]+)?/gu) ?? []),
  ]).map((extrait) => {
    const mot = normaliser(extrait.split('|')[0]!).replace(/[^a-z_]/g, '');
    const champ = CHAMPS_DEMO.find((c) => c.nom === mot || (c.nom === 'organisation' && ['entreprise', 'societe'].includes(mot)));
    return `Champ à corriger : “${extrait}”. ${champ ? `Écrivez ${champ.insertion} à la place.` : `Retirez les accolades, ou choisissez un champ : ${CHAMPS_DEMO.map((c) => c.nom).join(', ')}.`}`;
  });
  return [...new Set(motifs)];
}

const contenuRefuse = (motifs: string[]) => HttpResponse.json({ error: 'contenu_refuse', message: 'Le contenu est refusé : corrigez les points ci-dessous.', details: { contenu: motifs } }, { status: 422 });

const MOTS_INTERDITS = ['gratuit', 'gagnez', 'urgent', 'dernière chance', 'cliquez ici', 'offre exclusive', 'promo', '100 %'];
const RACCOURCISSEURS = ['bit.ly', 'tinyurl.com', 't.co', 'goo.gl', 'ow.ly', 'lnkd.in', 'is.gd'];

export function controlerContenu(saisie: Pick<SaisieMessage, 'objet' | 'corps'> & { objet_b?: string | null; bloc_information?: boolean }): ControleContenu[] {
  const texte = `${saisie.objet}\n${saisie.objet_b ?? ''}\n${saisie.corps}`;
  const normal = normaliser(texte);
  const controles: ControleContenu[] = [];

  const interdits = MOTS_INTERDITS.filter((mot) => {
    const m = normaliser(mot).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    return new RegExp(`(^|[^a-z0-9])${m}`).test(normal);
  });
  controles.push(
    interdits.length === 0
      ? { code: 'mots_interdits', libelle: 'Aucun mot interdit', etat: 'ok', detail: null }
      : { code: 'mots_interdits', libelle: `Mot interdit : « ${interdits.join(' », « ')} »`, etat: 'bloquant', detail: 'Ces mots font classer les messages en indésirables. Reformulez.' },
  );

  const liens = texte.match(/(https?:\/\/[^\s)>\]]+|www\.[^\s)>\]]+)/gi) ?? [];
  const courts = liens.filter((l) => RACCOURCISSEURS.some((r) => normaliser(l).includes(r)));
  controles.push(
    courts.length > 0
      ? { code: 'liens', libelle: `Lien raccourci : ${courts[0]!}`, etat: 'bloquant', detail: 'Les liens raccourcis sont refusés : utilisez l’adresse complète.' }
      : liens.length > 2
        ? { code: 'liens', libelle: `${liens.length} liens dans le message`, etat: 'attention', detail: 'Deux liens au plus : au-delà, le message risque d’être filtré.' }
        : { code: 'liens', libelle: 'Aucun lien raccourci', etat: 'ok', detail: null },
  );

  controles.push(
    saisie.bloc_information === false
      ? { code: 'bloc_information', libelle: 'Bloc d’information absent (art. 14 du RGPD)', etat: 'bloquant', detail: 'Il est obligatoire en prospection : il dit qui écrit, pourquoi, et comment se désinscrire.' }
      : { code: 'bloc_information', libelle: 'Bloc d’information présent (art. 14 du RGPD)', etat: 'ok', detail: null },
  );

  controles.push(
    /<\/?[a-z][^>]*>/i.test(texte)
      ? { code: 'texte_simple', libelle: 'Texte simple exigé', etat: 'bloquant', detail: 'Retirez les balises : la prospection se fait en texte simple, sans pièce jointe.' }
      : { code: 'texte_simple', libelle: 'Texte simple, sans pièce jointe', etat: 'ok', detail: null },
  );

  const motifs = champsACorriger(texte);
  controles.push(
    motifs.length > 0
      ? { code: 'valeurs_repli', libelle: 'Champ mal écrit', etat: 'bloquant', detail: motifs.join(' ') }
      : { code: 'valeurs_repli', libelle: 'Champs bien écrits, avec leur valeur de repli', etat: 'ok', detail: null },
  );
  return controles;
}

export interface Exemple { id: string; libelle: string; prenom: string | null; organisation: string | null }

function exemples(): Exemple[] {
  const paul = demoDb.contacts.filtrer((c) => c.first_name === 'Paul' && c.last_name === 'Morin')[0];
  const organisationDe = (id: number | undefined) => (id === undefined ? null : demoDb.entreprises.trouver(id)?.denomination ?? null);
  const lea = demoDb.contacts.filtrer((c) => c.first_name === 'Léa' && c.last_name === 'Fournier')[0];
  const liste: Exemple[] = [
    { id: 'ex-paul', libelle: `Paul Morin (${organisationDe(paul?.company_id) ?? 'Boulangerie des Tilleuls'})`, prenom: 'Paul', organisation: organisationDe(paul?.company_id) ?? 'Boulangerie des Tilleuls' },
  ];
  if (lea) liste.push({ id: 'ex-lea', libelle: `Léa Fournier (${organisationDe(lea.company_id) ?? 'Le Courrier du Rhône'})`, prenom: 'Léa', organisation: organisationDe(lea.company_id) ?? 'Le Courrier du Rhône' });
  liste.push({ id: 'ex-sans-prenom', libelle: 'Sans prénom (valeur de repli)', prenom: null, organisation: 'Imprimerie du Lac' });
  return liste;
}

const SIGNATURE = 'Claire';

/** Comme le serveur (`ComposeurMessage::rendre`) : la valeur, sinon le repli écrit dans le message. Rien n'est arrangé. */
export function rendre(texte: string, exemple: Exemple): string {
  const valeurs: Record<string, string | null> = { prenom: exemple.prenom, organisation: exemple.organisation, ville: 'Vienne', signature: SIGNATURE };
  return texte.replace(/\{\{([^{}|]*)\|([^{}]*)\}\}/gu, (_tout, nom: string, repli: string) => valeurs[nom.trim()] ?? repli.trim());
}

// ── Brouillons ────────────────────────────────────────────────────────────

/**
 * Un brouillon de l'assistant, ou la campagne au statut « brouillon » de la
 * liste (y compris la copie créée par « Dupliquer ») : elle devient alors un
 * brouillon de l'assistant, au même identifiant, avec sa cible.
 */
function lireBrouillon(id: string): BrouillonDemo | undefined {
  const trouve = zone().brouillons.trouver(id);
  if (trouve) return trouve;
  const campagne = demoDb.campagnes.trouver(id);
  if (!campagne || campagne.statut !== 'brouillon') return undefined;
  const cible = campagne.cible;
  const b: BrouillonDemo = {
    id: String(campagne.id),
    nom: campagne.nom,
    version: 1,
    etape_courante: 1,
    etapes_faites: [],
    contenu: { nom: campagne.nom, cible: { type: cible.type, reference: cible.reference, libelle: cible.libelle }, ...(campagne.exclure_deja_recus === false ? { exclure_deja_recus: false } : {}) },
    mis_a_jour_le: MAINTENANT_ISO,
    campagne_id: null,
    annulable_jusqua: null,
  };
  return zone().brouillons.ajouter(b);
}

function versionValidee(messageId: string): S['MessageTypeEtat']['versions'][number] | undefined {
  const message = demoDb.messagesTypes.trouver(messageId);
  if (!message) return undefined;
  const e = etatDe(messageId);
  const numero = e.version_validee ?? message.version_courante;
  return message.versions.find((v) => v.numero === numero) ?? message.versions[message.versions.length - 1];
}

/** Objets et textes de la séquence, tels qu'ils partiraient. */
function textesDe(sequence: readonly EtapeSequence[]): string[] {
  return sequence.flatMap((e) => {
    const v = versionValidee(e.message_id);
    return v ? [v.objet, e.objet_b ?? v.objet_b ?? '', v.corps] : [];
  });
}

function analyserLesChamps(cible: Cible, sequence: readonly EtapeSequence[]): ChampUtilise[] {
  const restant = estimer(cible).restant;
  const parNom = new Map(champsDe(textesDe(sequence).join('\n')).reverse().map((c) => [c.nom, c.repli]));
  return [...parNom].map(([nom, repli]) => ({ nom, obligatoire: false, manquants: Math.round(restant * (PART_MANQUANTE[nom] ?? 0)), repli, bloquant: !CHAMPS_DEMO.some((c) => c.nom === nom) }));
}

/** Aucune boîte choisie : une boîte active de l'espace suffit, le contrôle est à surveiller, jamais bloquant (règle du vrai serveur). */
function sansBoiteChoisie(): Controle {
  const n = demoDb.boites.tous().filter((b) => b.statut !== 'suspendue').length;
  return n === 0
    ? { code: 'boites_pretes', libelle: 'Boîtes d’envoi prêtes', etat: 'bloquant', detail: 'Aucune boîte active dans cet espace : ajoutez une boîte ou reprenez celle qui est en pause, dans « Boîtes d’envoi ».' }
    : { code: 'boites_pretes', libelle: 'Boîtes d’envoi prêtes', etat: 'attention', detail: `Aucune boîte choisie : au moment du départ, l’envoi prendra une boîte active de cet espace (${n} ${n > 1 ? 'boîtes actives' : 'boîte active'} aujourd’hui).` };
}

function controlesDuBrouillon(b: BrouillonDemo): { controles: Controle[]; bloquants: number } {
  const c = b.contenu;
  const cible = c.cible;
  const estimation: Pick<ReturnType<typeof estimer>, 'restant' | 'exclusions' | 'exclusions_par_element'> = cible ? estimer(cible) : { restant: 0, exclusions: { opposition: 0, clients: 0 } };
  const sequence = c.sequence ?? [];
  const boites = (c.boites ?? []).map((id) => demoDb.boites.trouver(id)).filter((x): x is NonNullable<typeof x> => x !== undefined);
  const controles: Controle[] = [];

  controles.push(
    estimation.restant > 0
      ? { code: 'cible_non_vide', libelle: 'La cible n’est pas vide', etat: 'ok', detail: `Liste figée (${estimation.restant})` }
      : { code: 'cible_non_vide', libelle: 'La cible est vide', etat: 'bloquant', detail: 'Choisissez une étiquette, un segment ou une liste qui contient des adresses joignables.' },
  );
  controles.push({ code: 'opposition_retiree', libelle: 'Oppositions et clients retirés', etat: 'ok', detail: `Oppositions (${estimation.exclusions['opposition'] ?? 0}), clients et affaires en cours (${estimation.exclusions['clients'] ?? 0}).` });

  const sansBloc = sequence.filter((e) => !etatDe(e.message_id).bloc_information);
  controles.push(
    sansBloc.length > 0
      ? { code: 'lien_desinscription', libelle: 'Bloc d’information absent', etat: 'bloquant', detail: `Ajoutez-le au message « ${demoDb.messagesTypes.trouver(sansBloc[0]!.message_id)?.nom ?? ''} » : il porte la désinscription en un clic.` }
      : { code: 'lien_desinscription', libelle: 'Bloc d’information et désinscription en un clic', etat: 'ok', detail: null },
  );
  controles.push({ code: 'identite_expediteur', libelle: 'Identité de l’expéditeur', etat: 'ok', detail: 'Nom, société et adresse figurent dans le bloc d’information.' });

  const mal = champsACorriger(...textesDe(sequence));
  if (mal.length > 0) controles.push({ code: 'champs_a_corriger', libelle: 'Champs des messages', etat: 'bloquant', detail: mal.join(' ') });

  const vraiesBoites = boites.length;
  const suspendues = boites.filter((x) => x.statut === 'suspendue');
  const prudentes = boites.filter((x) => x.statut === 'en_chauffe' || x.statut === 'ralentie');
  controles.push(
    vraiesBoites === 0
      ? sansBoiteChoisie()
      : suspendues.length > 0
        ? { code: 'boites_pretes', libelle: `Boîtes prêtes : ${suspendues.length} suspendue${suspendues.length > 1 ? 's' : ''}`, etat: 'bloquant', detail: `${suspendues[0]!.adresse} ne peut pas envoyer.` }
        : prudentes.length > 0
          ? { code: 'boites_pretes', libelle: `Boîtes prêtes (${vraiesBoites - prudentes.length} sur ${vraiesBoites})`, etat: 'attention', detail: `${prudentes[0]!.adresse} est ${prudentes[0]!.statut === 'en_chauffe' ? 'en chauffe' : 'ralentie'} : son plafond sera réduit.` }
          : { code: 'boites_pretes', libelle: `Boîtes prêtes (${vraiesBoites} sur ${vraiesBoites})`, etat: 'ok', detail: null },
  );

  // Sans boîte choisie, rien à vérifier côté domaines ni capacité : aucune ligne « En règle » sur 0 boîte.
  if (boites.length > 0) {
    const domaines = [...new Set(boites.map((x) => x.domaine_id))].map((id) => demoDb.domaines.trouver(id ?? '')).filter((d): d is NonNullable<typeof d> => d !== undefined);
    const rouge = domaines.find((d) => d.etat === 'rouge');
    const ambre = domaines.find((d) => d.etat === 'ambre');
    controles.push(
      rouge
        ? { code: 'domaines_sains', libelle: 'Domaines sains : un domaine est arrêté', etat: 'bloquant', detail: rouge.nom }
        : ambre
          ? { code: 'domaines_sains', libelle: 'Domaines sains : un domaine demande attention', etat: 'attention', detail: `${ambre.nom} figure sur une liste de surveillance.` }
          : { code: 'domaines_sains', libelle: `Domaines sains (${domaines.length} sur ${domaines.length})`, etat: 'ok', detail: null },
    );

    const capacite = boites.reduce((n, x) => n + x.quota_jour, 0);
    const plafond = c.plafond_jour ?? 0;
    controles.push(
      plafond > capacite
        ? { code: 'plafond_respecte', libelle: 'Plafond non respecté', etat: 'bloquant', detail: `${plafond} par jour demandés, ${capacite} possibles avec ces boîtes.` }
        : { code: 'plafond_respecte', libelle: 'Plafond respecté', etat: 'ok', detail: `${plafond} par jour, ${capacite} possibles.` },
    );
  }
  if (c.depart_immediat === false && !c.debut_le) {
    controles.push({ code: 'depart_a_choisir', libelle: 'Jour de départ', etat: 'bloquant', detail: 'Choisissez le jour de départ, ou le départ au clic sur « Lancer ».' });
  }
  const passee = departPasse(c);
  if (passee !== null) controles.push({ code: 'depart_passe', libelle: 'Date de départ', etat: 'bloquant', detail: passee });
  const parElement = estimation.exclusions_par_element ?? [];
  if (parElement.length > 0) {
    const detail = parElement.map((x) => (x.ecartees > 0 ? `« ${x.element} » : ${x.ecartees}.` : `« ${x.element} » n’écarte personne : vérifiez son écriture.`)).join(' ');
    controles.push({ code: 'exclusions_saisies', libelle: 'Vos exclusions (« Exclure aussi »)', etat: parElement.some((x) => x.ecartees === 0) ? 'attention' : 'ok', detail: `${estimation.exclusions['saisies'] ?? 0} personne(s) écartée(s) de plus. ${detail}` });
  }
  return { controles, bloquants: controles.filter((x) => x.etat === 'bloquant').length };
}

/** Comme le serveur (`AssistantCreation::CLES`) : une clé d'une autre étape est refusée, jamais ignorée. */
const CLES_ETAPE: Record<number, readonly string[]> = {
  1: ['nom', 'cible', 'reseau', 'exclure_deja_recus', 'exclure_campagnes'],
  2: ['sequence', 'repli'],
  3: ['depart_immediat', 'debut_le', 'jours', 'heures', 'boites', 'plafond_jour'],
};

/** `If-Match` comme le serveur : 428 sans version (sauf si facultative), 409 si elle est périmée. */
function refusVersion(request: Request, b: BrouillonDemo, obligatoire = true) {
  const lue = request.headers.get('If-Match');
  if (lue === null) return obligatoire ? erreur(428, 'version_requise', 'L’en-tête If-Match (version du brouillon lue) est obligatoire.') : null;
  return lue.replaceAll('"', '') === String(b.version ?? 1) ? null : erreur(409, 'conflit_version', 'Ce brouillon a changé depuis que vous l’avez ouvert : rechargez-le.');
}

function nouvelIdBrouillon(): string {
  return `bro-${String(zone().brouillons.compter() + 1).padStart(4, '0')}`;
}

const lire = async <T>(request: Request): Promise<T> => (await request.json()) as T;

// ── Handlers ──────────────────────────────────────────────────────────────

export const handlers: HttpHandler[] = [
  // Cibles proposables.
  http.get(api('/envoi/creation/cibles'), async ({ request }) => {
    await delai();
    const force = await repondreEtatForce(request, { data: [] });
    if (force) return force;
    const url = new URL(request.url);
    // Comme le serveur : recherche sur le nom et sur le libellé affiché, un seul type au besoin, la cible choisie toujours rendue.
    const q = lireRecherche(request);
    const type = url.searchParams.get('type');
    const toutes = toutesLesCibles(url.searchParams.get('entreprise')).filter((c) => type === null || c.type === type);
    const estChoisie = (c: CibleProposee) => url.searchParams.get(c.type) === c.reference;
    const avecLibelle = toutes.map((c) => ({ c, nom: c.libelle, affiche: c.type === 'etiquette' ? nomEtiquette(c.reference, c.libelle) : c.libelle }));
    const trouvees = new Set(filtrerTexte(avecLibelle, q, ['nom', 'affiche']).map((x) => x.c));
    return HttpResponse.json({ data: [...toutes.filter(estChoisie), ...toutes.filter((c) => !estChoisie(c) && trouvees.has(c))] });
  }),

  // Boîtes choisissables.
  http.get(api('/envoi/creation/boites'), async ({ request }) => {
    await delai();
    const force = await repondreEtatForce(request, { data: [] });
    if (force) return force;
    return HttpResponse.json({
      data: demoDb.boites.tous().map((b) => ({ id: b.id, adresse: b.adresse, statut: b.statut, quota_jour: b.quota_jour })),
    });
  }),

  http.get(api('/envoi/creation/contexte'), async () => {
    await delai();
    // La démo simule un envoi qui sait tout appliquer (comportement d'avant B8-F) ; le vrai serveur rend faux tant qu'il refuse ces réglages.
    return HttpResponse.json({ maintenant: MAINTENANT_ISO, fuseau: 'Europe/Paris', capacites: { ab: !envoiFerme(), boites: !envoiFerme(), plafond: !envoiFerme() }, champs: CHAMPS_DEMO, corps_propose: CORPS_PROPOSE_DEMO, rythme: { domaine: 'prospection-a.example', par_jour: 80, jours: Array<number>(20).fill(80) } });
  }),

  http.get(api('/envoi/creation/destinataires-exemples'), async () => {
    await delai();
    return HttpResponse.json({ data: exemples() });
  }),

  http.post(api('/envoi/creation/champs'), async ({ request }) => {
    await delai();
    const corps = await lire<{ cible: Cible; sequence: EtapeSequence[] }>(request);
    const champs = analyserLesChamps(corps.cible, corps.sequence);
    return HttpResponse.json({ champs, bloquants: champs.filter((c) => c.bloquant).length, a_corriger: champsACorriger(...textesDe(corps.sequence)) });
  }),

  // Brouillons.
  http.post(api('/envoi/brouillons'), async ({ request }) => {
    await delai();
    const { nom } = await lire<{ nom: string }>(request);
    const b: BrouillonDemo = {
      id: nouvelIdBrouillon(),
      nom: nom.trim() === '' ? 'Nouvelle campagne' : nom.trim(),
      version: 1,
      etape_courante: 1,
      etapes_faites: [],
      contenu: {},
      mis_a_jour_le: MAINTENANT_ISO,
      campagne_id: null,
      annulable_jusqua: null,
    };
    return HttpResponse.json(zone().brouillons.ajouter(b), { status: 201 });
  }),

  http.get(api('/envoi/brouillons/:id'), async ({ params }) => {
    await delai();
    const id = String(params['id']);
    // Sur le serveur, brouillon et campagne ont le même identifiant : la démo retrouve aussi par campagne.
    const parCampagne = zone().brouillons.filtrer((x) => x.campagne_id === id)[0];
    const b = lireBrouillon(id) ?? (parCampagne ? lireBrouillon(parCampagne.id) : undefined);
    if (!b) return erreur(404, 'non_trouve', 'Ce brouillon n’existe pas.');
    // « À valider » : comme le serveur, on rouvre après la dernière étape faite, pas sur la dernière enregistrée.
    return HttpResponse.json(b.statut === 'a_valider' ? { ...b, etape_courante: Math.min(5, Math.max(0, ...b.etapes_faites) + 1) } : b);
  }),

  http.put(api('/envoi/brouillons/:id/etapes/:etape'), async ({ params, request }) => {
    await delai();
    const b = lireBrouillon(String(params['id']));
    if (!b) return erreur(404, 'non_trouve', 'Ce brouillon n’existe pas.');
    const etape = Number(params['etape']);
    // Comme le serveur : figée pendant la validation, sauf si sa date de départ est passée (elle redevient alors un brouillon).
    if (b.statut === 'programmee' || (b.statut === 'a_valider' && departPasse(b.contenu) === null)) return erreur(409, 'campagne_figee', 'Seul un brouillon se modifie : cette campagne est en cours de validation.');
    const refus = refusVersion(request, b);
    if (refus) return refus;
    const corps = await lire<ContenuEtape>(request);
    const etrangeres = Object.keys(corps).filter((cle) => !(CLES_ETAPE[etape] ?? []).includes(cle));
    if (etrangeres.length > 0) return erreur(422, 'validation', `Réglage inconnu à l’étape ${etape} : ${etrangeres.join(', ')}. Rien n’a été enregistré.`);
    if (exclusionsIllisibles(corps.cible)) return erreur(422, 'exclusions_illisibles', `${EXCLUSIONS_ILLISIBLES} Rien n’a été enregistré.`);
    if (JSON.stringify(corps.cible ?? null).includes('@')) return erreur(422, 'validation', 'La cible ne contient aucune adresse e-mail : choisissez une liste, un segment ou une étiquette.');
    if (etape === 2 && corps.sequence !== undefined && corps.sequence.length === 0) {
      return erreur(422, 'validation', 'Choisissez au moins un message.');
    }
    if (etape === 2 && corps.sequence?.some((s, i) => i > 0 && s.delai_jours < 1)) {
      return erreur(422, 'validation', 'Une relance part au moins 1 jour ouvré après le message précédent. Rien n’a été enregistré.');
    }
    const contenu: ContenuEtape = { ...b.contenu, ...corps };
    // V2-36e : comme le serveur, public réseau et cible du CRM s'excluent ; `reseau: null` seul ne laisse aucune cible.
    if (corps.cible !== undefined || corps.reseau === null) delete contenu.reseau;
    if (corps.reseau || (corps.reseau === null && corps.cible === undefined)) delete contenu.cible;
    // `origine` absente : le filtre déjà enregistré reste.
    const filtre = b.contenu.cible?.origine;
    if (corps.cible !== undefined && !('origine' in corps.cible) && filtre) contenu.cible = { ...corps.cible, origine: filtre };
    if (contenu.exclure_deja_recus === true) delete contenu.exclure_deja_recus; // comme le serveur : rendu seulement à `false`
    if (contenu.exclure_campagnes?.length === 0) delete contenu.exclure_campagnes;
    // Date effacée, ou départ immédiat : celle d'avant ne reste pas.
    if (contenu.debut_le === null || contenu.depart_immediat === true) delete contenu.debut_le;
    const passee = etape === 3 ? departPasse(contenu) : null;
    if (passee !== null) return erreur(422, 'depart_passe', `${passee} Rien n’a été enregistré.`);
    const nom = corps.nom !== undefined && corps.nom.trim() !== '' ? corps.nom.trim() : b.nom;
    const faites = [...new Set([...b.etapes_faites, etape])].sort();
    const maj = zone().brouillons.modifier(b.id, { nom, contenu, statut: 'brouillon', version: (b.version ?? 1) + (b.statut === 'a_valider' ? 2 : 1), etape_courante: etape, etapes_faites: faites, mis_a_jour_le: MAINTENANT_ISO });
    return HttpResponse.json(maj);
  }),

  http.post(api('/envoi/brouillons/:id/cible/estimation'), async ({ params, request }) => {
    await delai();
    // Un calcul pur : l'identifiant peut être « nouveau » tant que rien n'est enregistré.
    void params;
    return HttpResponse.json(estimer(await lire<Cible>(request)));
  }),

  http.get(api('/envoi/brouillons/:id/controles'), async ({ params }) => {
    await delai();
    const b = lireBrouillon(String(params['id']));
    if (!b) return erreur(404, 'non_trouve', 'Ce brouillon n’existe pas.');
    return HttpResponse.json(controlesDuBrouillon(b));
  }),

  // Exemples à la demande : fiches fictives, adresses masquées comme pour un compte sans le droit aux coordonnées ; comme le serveur, aucune
  // adresse pour une fiche écartée par la sélection (elle peut être opposée).
  http.post(api('/envoi/brouillons/:id/cible/exemples'), async ({ request }) => {
    await delai();
    const { motif } = (await request.json()) as { motif: string };
    const avecAdresse = ['retenus', 'deja_recu', 'adresse_invalide', 'adresse_risquee', 'adresse_a_verifier'].includes(motif);
    return HttpResponse.json({
      data: [
        { entreprise: 'Boulangerie des Tilleuls', ville: 'Ville-Test', personne: 'Camille Exemple', adresse: 'c***@tilleuls.example.test' },
        { entreprise: 'Atelier du Verger', ville: 'Bourg-Essai', personne: 'Alix Modèle', adresse: 'a***@verger.example.test' },
        { entreprise: 'Menuiserie des Cimes', ville: 'Val-Fictif', personne: null, adresse: null },
      ].map((x) => (avecAdresse ? x : { ...x, adresse: null })),
    });
  }),

  http.post(api('/envoi/brouillons/:id/apercu'), async ({ params, request }) => {
    await delai();
    const b = lireBrouillon(String(params['id']));
    if (!b) return erreur(404, 'non_trouve', 'Ce brouillon n’existe pas.');
    const corps = await lire<{ etape: number; variante?: 'a' | 'b'; destinataire_id?: string }>(request);
    const e = b.contenu.sequence?.find((s) => s.etape === corps.etape);
    const v = e ? versionValidee(e.message_id) : undefined;
    if (!e || !v) return erreur(404, 'non_trouve', 'Ce message n’existe pas.');
    const exemple = exemples().find((x) => x.id === corps.destinataire_id) ?? exemples()[0]!;
    const objet = corps.variante === 'b' ? e.objet_b ?? v.objet_b ?? v.objet : v.objet;
    return HttpResponse.json({ objet: rendre(objet, exemple), corps: rendre(v.corps, exemple), de: 'Claire · Axion (démo)' });
  }),

  // « M'envoyer un test » depuis l'assistant : aucun envoi réel.
  http.post(api('/envoi/brouillons/:id/test'), async ({ params }) => {
    await delai();
    if (!lireBrouillon(String(params['id']))) return erreur(404, 'non_trouve', 'Ce brouillon n’existe pas.');
    return HttpResponse.json({ ok: true, message: 'Test envoyé à vos adresses de test (démonstration : rien n’est parti).' });
  }),

  http.post(api('/envoi/brouillons/:id/validation/code'), async ({ params, request }) => {
    await delai();
    const b = lireBrouillon(String(params['id']));
    if (!b) return erreur(404, 'non_trouve', 'Ce brouillon n’existe pas.');
    const refus = refusVersion(request, b, false);
    if (refus) return refus;
    if (controlesDuBrouillon(b).bloquants > 0) return erreur(422, 'controles_bloquants', 'Corrigez d’abord les contrôles en rouge.');
    zone().brouillons.modifier(b.id, { statut: 'a_valider' });
    return HttpResponse.json({ envoye_a: IDENTIFIANTS_DEMO.email, expire_le: decalage({ minutes: 10 }) });
  }),

  http.post(api('/envoi/brouillons/:id/valider'), async ({ params, request }) => {
    await delai();
    const b = lireBrouillon(String(params['id']));
    if (!b) return erreur(404, 'non_trouve', 'Ce brouillon n’existe pas.');
    const { code } = await lire<{ code: string }>(request);
    if (code !== IDENTIFIANTS_DEMO.code) return erreur(422, 'code_incorrect', 'Ce code n’est pas le bon. Vérifiez le dernier e-mail reçu.');
    if (controlesDuBrouillon(b).bloquants > 0) return erreur(422, 'controles_bloquants', 'Corrigez d’abord les contrôles en rouge.');

    const c = b.contenu;
    const cible = trouverCible(c.cible!);
    const estimation = estimer(c.cible!);
    const sequence = c.sequence ?? [];
    const idCampagne = `cmp-${String(demoDb.campagnes.compter() + 1).padStart(2, '0')}`;
    const annulable = decalage({ minutes: 5 });
    const campagne = demoDb.campagnes.ajouter({
      id: idCampagne,
      nom: b.nom,
      statut: 'programmee',
      cible: { type: c.cible!.type, reference: c.cible!.reference, libelle: cible?.libelle ?? c.cible!.reference, total: estimation.restant },
      envoyes: 0,
      total: estimation.restant,
      reponses: 0,
      reponses_interessees: 0,
      ab_objet: sequence.some((s) => s.objet_b !== undefined && s.objet_b !== null && s.objet_b !== ''),
      prochain_envoi_le: c.debut_le ?? decalage({ minutes: 5 }),
      cree_le: MAINTENANT_ISO,
      boites: c.boites ?? [],
      etapes: Math.min(4, Math.max(1, sequence.length)),
    });
    ajouterSequenceDeCampagne({ id: idCampagne, nom: b.nom, total: estimation.restant, etapes: sequence.length });
    zone().brouillons.modifier(b.id, { statut: 'programmee', campagne_id: idCampagne, annulable_jusqua: annulable, etape_courante: 5, mis_a_jour_le: MAINTENANT_ISO });
    return HttpResponse.json({ campagne, annulable_jusqua: annulable });
  }),

  http.post(api('/envoi/campagnes/:id/annuler-validation'), async ({ params }) => {
    await delai();
    const id = String(params['id']);
    // Code demandé, pas encore validé : retour au brouillon (sur le serveur, le brouillon et la campagne ont le même identifiant).
    const attente = zone().brouillons.trouver(id);
    if (attente?.statut === 'a_valider') return HttpResponse.json(zone().brouillons.modifier(id, { statut: 'brouillon', version: (attente.version ?? 1) + 1 }));
    const campagne = demoDb.campagnes.trouver(id);
    const b = zone().brouillons.filtrer((x) => x.campagne_id === id)[0];
    if (!campagne || !b) return erreur(404, 'non_trouve', 'Cette campagne n’existe pas.');
    if (campagne.statut !== 'programmee' || campagne.envoyes > 0) {
      return erreur(409, 'trop_tard', 'La campagne est déjà partie : elle ne peut plus être annulée d’un clic. Mettez-la en pause depuis son suivi.');
    }
    demoDb.campagnes.modifier(id, { statut: 'brouillon', prochain_envoi_le: null });
    const maj = zone().brouillons.modifier(b.id, { statut: 'brouillon', campagne_id: null, annulable_jusqua: null, etape_courante: 5, mis_a_jour_le: MAINTENANT_ISO });
    return HttpResponse.json(maj);
  }),

  // Messages types.
  http.get(api('/envoi/messages'), async ({ request }) => {
    await delai();
    const force = await repondreEtatForce(request, { data: [], blocs: [] });
    if (force) return force;
    const avecArchives = new URL(request.url).searchParams.get('archives') === 'true';
    const liste = filtrerTexte(demoDb.messagesTypes.tous(), lireRecherche(request), ['nom'])
      .map((m) => avecEtat(m))
      .filter((m) => avecArchives || m.statut !== 'archive');
    return HttpResponse.json({ data: liste, blocs: zone().blocs });
  }),

  http.post(api('/envoi/messages'), async ({ request }) => {
    await delai();
    const s = await lire<SaisieMessage>(request);
    const motifs = champsACorriger(s.objet, s.objet_b ?? '', s.corps);
    if (motifs.length > 0) return contenuRefuse(motifs);
    const id = `msg-${demoDb.messagesTypes.compter() + 1}`;
    demoDb.messagesTypes.ajouter({
      id,
      nom: s.nom.trim() === '' ? 'Nouveau message' : s.nom.trim(),
      version_courante: 1,
      utilise_par: 0,
      versions: [{ numero: 1, objet: s.objet, objet_b: s.objet_b ?? null, corps: s.corps, modifie_le: MAINTENANT_ISO }],
    });
    noterEtat(id, { base: 'brouillon', archive: false, version_validee: null, bloc_information: s.bloc_information !== false });
    return HttpResponse.json(avecEtat({ id }), { status: 201 });
  }),

  http.post(api('/envoi/messages/controler'), async ({ request }) => {
    await delai();
    const controles = controlerContenu(await lire<SaisieMessage>(request));
    return HttpResponse.json({ controles, bloquants: controles.filter((c) => c.etat === 'bloquant').length });
  }),

  http.post(api('/envoi/messages/apercu'), async ({ request }) => {
    await delai();
    const s = await lire<{ objet: string; corps: string; destinataire_exemple_id?: string }>(request);
    const exemple = exemples().find((x) => x.id === s.destinataire_exemple_id) ?? exemples()[0]!;
    const motifs = champsACorriger(s.objet, s.corps);
    if (motifs.length > 0) return contenuRefuse(motifs);
    return HttpResponse.json({
      objet: rendre(s.objet, exemple),
      corps: rendre(s.corps, exemple),
      de: 'Claire · Axion (démo)',
      pied: 'Société de démonstration SAS\n1 rue de l’Exemple, 00000 Ville-Test\n\nVos coordonnées viennent de sources publiques. Vous pouvez vous y opposer à tout moment.\n\nSe désinscrire : (lien propre à chaque personne, créé au départ)',
    });
  }),

  http.post(api('/envoi/messages/test'), async ({ request }) => {
    await delai();
    const s = await lire<{ a_moi?: boolean; boites_temoins?: boolean }>(request);
    // Aucun envoi réel : on compte seulement les adresses de test qui auraient reçu.
    const adresses = (s.a_moi === false ? 0 : 1) + (s.boites_temoins === false ? 0 : 4);
    return HttpResponse.json({ ok: true, adresses });
  }),

  http.post(api('/envoi/messages/suggestion'), async () => {
    await delai();
    return HttpResponse.json({
      suggestion: true,
      messages: [
        { delai_jours: 0, objet: 'Une idée pour votre prochain salon', corps: 'Bonjour {{prenom|Madame, Monsieur}},\n\nNous aidons les organisateurs comme {{organisation|le vôtre}} à remplir leurs allées. Auriez-vous dix minutes cette semaine ?\n\n{{signature|L’équipe}}' },
        { delai_jours: 4, objet: 'Suite à mon message', corps: 'Bonjour {{prenom|Madame, Monsieur}},\n\nJe me permets de revenir vers vous. Est-ce le bon moment pour en parler ?\n\n{{signature|L’équipe}}' },
        { delai_jours: 7, objet: 'Dernier mot', corps: 'Bonjour {{prenom|Madame, Monsieur}},\n\nSans retour de votre part, je ne vous écrirai plus à ce sujet. Merci de votre attention.\n\n{{signature|L’équipe}}' },
      ],
    });
  }),

  http.get(api('/envoi/messages/:id'), async ({ params, request }) => {
    await delai();
    // État « vide » : ce message n'existe pas (404) ; « erreur » et « chargement » comme ailleurs.
    if (etatForce(request) === 'vide') return erreur(404, 'non_trouve', 'Ce message n’existe pas.');
    const force = await repondreEtatForce(request, {});
    if (force) return force;
    const id = String(params['id']);
    return demoDb.messagesTypes.trouver(id) ? HttpResponse.json(avecEtat({ id })) : erreur(404, 'non_trouve', 'Ce message n’existe pas.');
  }),

  http.put(api('/envoi/messages/:id'), async ({ params, request }) => {
    await delai();
    const id = String(params['id']);
    const m = demoDb.messagesTypes.trouver(id);
    if (!m) return erreur(404, 'non_trouve', 'Ce message n’existe pas.');
    const s = await lire<SaisieMessage>(request);
    const motifs = champsACorriger(s.objet, s.objet_b ?? '', s.corps);
    if (motifs.length > 0) return contenuRefuse(motifs);
    const numero = m.version_courante + 1;
    // On n'écrase jamais : la nouvelle version s'ajoute, les anciennes restent.
    demoDb.messagesTypes.modifier(id, {
      nom: s.nom.trim() === '' ? m.nom : s.nom.trim(),
      version_courante: numero,
      versions: [...m.versions, { numero, objet: s.objet, objet_b: s.objet_b ?? null, corps: s.corps, modifie_le: MAINTENANT_ISO }],
    });
    const e = etatDe(id);
    noterEtat(id, { base: e.base === 'valide' ? 'a_relire' : e.base, bloc_information: s.bloc_information !== false });
    return HttpResponse.json(avecEtat({ id }));
  }),

  http.post(api('/envoi/messages/:id/versions/:numero/restaurer'), async ({ params }) => {
    await delai();
    const id = String(params['id']);
    const m = demoDb.messagesTypes.trouver(id);
    const ancienne = m?.versions.find((v) => v.numero === Number(params['numero']));
    if (!m || !ancienne) return erreur(404, 'non_trouve', 'Cette version n’existe pas.');
    const numero = m.version_courante + 1;
    demoDb.messagesTypes.modifier(id, {
      version_courante: numero,
      versions: [...m.versions, { ...ancienne, numero, modifie_le: MAINTENANT_ISO }],
    });
    const e = etatDe(id);
    noterEtat(id, { base: e.base === 'valide' ? 'a_relire' : e.base });
    return HttpResponse.json(avecEtat({ id }));
  }),

  http.post(api('/envoi/messages/:id/versions/:numero/valider'), async ({ params }) => {
    await delai();
    const id = String(params['id']);
    const m = demoDb.messagesTypes.trouver(id);
    const v = m?.versions.find((x) => x.numero === Number(params['numero']));
    if (!m || !v) return erreur(404, 'non_trouve', 'Cette version n’existe pas.');
    const bloquants = controlerContenu({ objet: v.objet, objet_b: v.objet_b ?? null, corps: v.corps, bloc_information: etatDe(id).bloc_information }).filter((c) => c.etat === 'bloquant');
    if (bloquants.length > 0) return erreur(422, 'controles_bloquants', `Corrigez d’abord : ${bloquants[0]!.libelle}.`);
    noterEtat(id, { base: 'valide', version_validee: v.numero });
    return HttpResponse.json(avecEtat({ id }));
  }),

  http.post(api('/envoi/messages/:id/archivage'), async ({ params, request }) => {
    await delai();
    const id = String(params['id']);
    if (!demoDb.messagesTypes.trouver(id)) return erreur(404, 'non_trouve', 'Ce message n’existe pas.');
    const { archive } = await lire<{ archive: boolean }>(request);
    noterEtat(id, { archive });
    return HttpResponse.json(avecEtat({ id }));
  }),
];
