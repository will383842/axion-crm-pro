/**
 * Ce que la personne a saisi dans l'assistant, et sa traduction vers le
 * contrat (`ContenuEtape`) pour l'enregistrement du brouillon à chaque étape.
 */
import { RESEAUX_MAX, type Brouillon, type Cible, type ContenuEtape, type EtapeSequence } from './api';
import { FENETRES, ajouterJours, estOuvre, parisVersIso } from './outils';

export interface LigneSequence {
  message_id: string;
  /** Jours ouvrés après le message précédent (0 pour le premier). */
  delai_jours: number;
}

/** Ce que l'envoi sait appliquer (lu du serveur) : faux = refusé à la préparation, donc ni proposé ni envoyé. */
export interface Capacites {
  ab: boolean;
  boites: boolean;
  plafond: boolean;
}

/** Valeur tant que le serveur n'a pas répondu, ou s'il ne répond pas : tout est refusé (échec fermé). */
export const CAPACITES_REFUSEES: Capacites = { ab: false, boites: false, plafond: false };

/** Lit `capacites` de la réponse du contexte ; tout ce qui n'est pas exactement `true` reste refusé. */
export function capacitesDe(contexte: unknown): Capacites {
  const c = (contexte as { capacites?: Partial<Record<keyof Capacites, unknown>> } | null | undefined)?.capacites;
  return { ab: c?.ab === true, boites: c?.boites === true, plafond: c?.plafond === true };
}

export type PublicVise = 'tout' | 'apporteurs' | 'contacts' | 'segment';

export const CIBLE_TOUS = { type: 'tous', reference: 'tous', libelle: 'Tous les contacts du CRM' } as const;

/** Vrai quand la campagne vise le réseau : elle ne porte alors aucune cible de prospection. */
export function estReseau(s: Pick<Saisie, 'public' | 'criteres'>): boolean {
  return s.public === 'tout' || s.public === 'apporteurs' || (s.public === 'segment' && Object.keys(s.criteres).length > 0);
}

/** Les critères valent pour « segment » et « apporteurs » (V2-36f) ; « tout le monde » prend tous les apporteurs. */
export function segmentDe(s: Pick<Saisie, 'public' | 'criteres' | 'periode'>): { criteres: Record<string, unknown>; periode: { du: string; au: string } } {
  return s.public === 'segment' || s.public === 'apporteurs' ? { criteres: s.criteres, periode: s.periode } : { criteres: {}, periode: { du: '', au: '' } };
}

export interface Saisie {
  /** Capacités de l'envoi ; ne vient jamais d'un brouillon. */
  capacites: Capacites;
  nom: string;
  nomModifie: boolean;
  cible: { type: Cible['type']; reference: string; libelle: string } | null;
  /** V2-36e — à qui l'on écrit. Avec des critères, « segment » vise les apporteurs (flux « reseau »). */
  public: PublicVise;
  criteres: Record<string, unknown>;
  periode: { du: string; au: string };
  /** Objet de l'e-mail et texte de la lettre du réseau. */
  objet: string;
  texte: string;
  exclusionsLibres: string;
  /** Écarter ceux qui ont déjà reçu le premier message (coché par défaut). */
  exclureDejaRecus: boolean;
  /** Vrai dès que la personne a touché à la case : sans cela, la clé n'est pas renvoyée (le serveur garde son réglage). */
  exclureModifie: boolean;
  /** « Exclure aussi ceux qui ont reçu » : campagnes choisies. */
  exclureCampagnes: string[];
  /** Vrai dès que la personne a touché à la liste : sans cela, la clé n'est pas renvoyée. */
  exclureCampagnesModifie: boolean;
  /** Réseaux d'origine retenus (filtre de la cible) ; vide = pas de filtre. */
  reseaux: string[];
  /** Vrai dès que la personne a touché au filtre : sans cela, on ne renvoie pas la clé (le serveur garde la colonne). */
  reseauxModifies: boolean;
  /** Mots et guides d'origine retenus (même filtre, même « une seule entrée d'origine ») ; vides = pas de restriction. */
  mots: string[];
  guides: string[];
  sequence: LigneSequence[];
  ab: boolean;
  objetB: string;
  repli: Record<string, string>;
  depart: 'immediat' | 'programme';
  jour: string;
  heure: string;
  fenetre: (typeof FENETRES)[number]['id'];
  boites: string[];
  /** Vrai dès que la personne a coché ou décoché une boîte (sinon : les boîtes prêtes). */
  boitesChoisies: boolean;
  /** Domaine choisi à l'écran ; champ local : jamais envoyé au serveur, ne vient jamais d'un brouillon. */
  domaineVoulu: string;
  plafond: number;
}

export const DOMAINE_SANS_BOITE = 'Cochez au moins une boîte de ce domaine, ou revenez à « Aucun choix ».';

/** Le serveur ne recevrait pas ce domaine et prendrait le premier domaine prêt. */
export function domaineSansBoite(s: Pick<Saisie, 'capacites' | 'domaineVoulu' | 'boites'>): boolean {
  return s.capacites.boites && s.domaineVoulu !== '' && s.boites.length === 0;
}

/** Étape neuve : aucun message choisi. Seule valeur que l'écran remplit seul ; un message déjà choisi ne se remplace jamais en silence. */
export const MESSAGE_A_CHOISIR = '';

export const SAISIE_INITIALE: Saisie = {
  capacites: CAPACITES_REFUSEES,
  nom: '',
  nomModifie: false,
  cible: null,
  public: 'segment',
  criteres: {},
  periode: { du: '', au: '' },
  objet: '',
  texte: '',
  exclusionsLibres: '',
  exclureDejaRecus: true,
  exclureModifie: false,
  exclureCampagnes: [],
  exclureCampagnesModifie: false,
  reseaux: [],
  reseauxModifies: false,
  mots: [],
  guides: [],
  sequence: [{ message_id: MESSAGE_A_CHOISIR, delai_jours: 0 }],
  ab: false,
  objetB: '',
  repli: {},
  depart: 'programme',
  jour: '',
  heure: '09:00',
  fenetre: '09-17',
  boites: [],
  boitesChoisies: false,
  domaineVoulu: '',
  plafond: 80,
};

/**
 * Une modification de la saisie. Sans cible (public réseau, ou rien de choisi), le serveur efface aussi le filtre d'origine : la cible
 * suivante doit donc le renvoyer, tel qu'affiché.
 */
export function appliquer(s: Saisie, patch: Partial<Saisie>): Saisie {
  const suite = { ...s, ...patch };
  return estReseau(suite) || suite.cible === null ? { ...suite, reseauxModifies: true } : suite;
}

export function cibleDeContrat(s: Saisie): Cible | null {
  if (s.cible === null) return null;
  const libres = s.exclusionsLibres.split(/[,;\n]/).map((x) => x.trim()).filter((x) => x !== '');
  return { type: s.cible.type, reference: s.cible.reference, libelle: s.cible.libelle, ...(libres.length > 0 ? { exclusions_libres: libres } : {}) };
}

/** Trié, sans doublon, 10 au plus : la forme exacte que le serveur normalise. */
export function reseauxNormalises(reseaux: readonly string[]): string[] {
  return [...new Set(reseaux)].sort().slice(0, RESEAUX_MAX);
}

/**
 * `undefined` : clé absente (colonnes inchangées) ; `null` : retire le filtre ;
 * sinon `{ reseaux?, mots?, guides? }` (clés vides omises, listes triées). Rien n'est renvoyé tant que la personne n'a pas touché au filtre.
 */
export function origineDeContrat(s: Saisie): { reseaux?: string[]; mots?: string[]; guides?: string[] } | null | undefined {
  if (!s.reseauxModifies) return undefined;
  const reseaux = reseauxNormalises(s.reseaux);
  const mots = reseauxNormalises(s.mots);
  const guides = reseauxNormalises(s.guides);
  if (reseaux.length + mots.length + guides.length === 0) return null;
  return { ...(reseaux.length > 0 ? { reseaux } : {}), ...(mots.length > 0 ? { mots } : {}), ...(guides.length > 0 ? { guides } : {}) };
}

export function sequenceDeContrat(s: Saisie): EtapeSequence[] {
  return s.sequence.map((l, i) => ({
    etape: i + 1,
    message_id: l.message_id,
    delai_jours: i === 0 ? 0 : l.delai_jours,
    ...(i === 0 && s.capacites.ab && s.ab && s.objetB.trim() !== '' ? { objet_b: s.objetB.trim() } : {}),
  }));
}

/** Ce qui empêche d'enregistrer l'étape telle quelle, à dire à la personne ; `null` : rien. */
export function motifIncomplet(etape: number, s: Saisie): string | null {
  return etape === 3 && s.depart === 'programme' && s.jour !== '' && s.heure === '' ? 'Indiquez l’heure de départ : tant qu’elle manque, cette étape n’est pas enregistrée.' : null;
}

/** Étape neuve sans aucun message validé à proposer : il n'y a rien à enregistrer (le serveur refuserait un message vide). */
export function sansMessage(etape: number, s: Saisie): boolean {
  return etape === 2 && s.sequence.some((l) => l.message_id === MESSAGE_A_CHOISIR);
}

/** Les clés de l'étape, et seulement elles (le serveur refuse les autres). */
export function contenuEtape(etape: number, s: Saisie): ContenuEtape {
  if (etape === 1) {
    if (estReseau(s)) {
      const { criteres, periode } = segmentDe(s);
      const complete = periode.du !== '' || periode.au !== '';
      return { nom: s.nom, reseau: { public: s.public === 'tout' ? 'tout_le_monde' : 'apporteurs', criteres, periode: complete ? periode : null, texte: s.texte, ...(s.objet !== '' ? { objet: s.objet } : {}) } };
    }
    const cible = cibleDeContrat(s);
    const origine = origineDeContrat(s);
    // `origine` ne part qu'ici (étape 1) : l'estimation et les champs gardent la cible sans filtre.
    // Sans cible choisie, `reseau: null` seul : le serveur ne garde ni public réseau, ni cible, ni filtre.
    const exclure = {
      ...(s.exclureModifie ? { exclure_deja_recus: s.exclureDejaRecus } : {}),
      ...(s.exclureCampagnesModifie ? { exclure_campagnes: s.exclureCampagnes } : {}),
    };
    return { nom: s.nom, ...exclure, ...(cible ? { cible: { ...cible, ...(origine !== undefined ? { origine } : {}) } } : { reseau: null }) };
  }
  if (etape === 2) {
    return { sequence: sequenceDeContrat(s), repli: s.repli };
  }
  if (etape === 3) {
    const fenetre = FENETRES.find((f) => f.id === s.fenetre) ?? FENETRES[0];
    const jours: Array<'lun' | 'mar' | 'mer' | 'jeu' | 'ven'> = ['lun', 'mar', 'mer', 'jeu', 'ven'];
    return {
      depart_immediat: s.depart === 'immediat',
      // `null` : la date enregistrée avant (effacée, ou remplacée par un départ immédiat) ne doit pas rester sur le serveur.
      debut_le: s.depart === 'programme' && s.jour !== '' && s.heure !== '' ? parisVersIso(s.jour, s.heure) : null,
      jours,
      heures: { de: fenetre.de, a: fenetre.a },
      ...(s.capacites.boites ? { boites: s.boites } : {}),
      ...(s.capacites.plafond ? { plafond_jour: Math.max(1, s.plafond) } : {}),
    };
  }
  return {};
}

/** Reprend un brouillon enregistré. */
export function saisieDepuis(b: Brouillon): Saisie {
  const c = b.contenu;
  const s: Saisie = { ...SAISIE_INITIALE, nom: b.nom, nomModifie: true, exclureDejaRecus: c.exclure_deja_recus !== false, exclureCampagnes: c.exclure_campagnes ?? [] };
  if (c.reseau) {
    const { criteres, periode } = c.reseau;
    s.criteres = Array.isArray(criteres) ? {} : criteres;
    s.periode = { du: periode?.du ?? '', au: periode?.au ?? '' };
    s.objet = c.reseau.objet ?? '';
    s.texte = c.reseau.texte;
    s.public = c.reseau.public === 'tout_le_monde' ? 'tout' : Object.keys(s.criteres).length > 0 ? 'segment' : 'apporteurs';
  }
  if (c.cible?.type === 'tous') s.public = 'contacts';
  if (c.cible) {
    s.cible = { type: c.cible.type, reference: c.cible.reference, libelle: c.cible.libelle ?? c.cible.reference };
    s.exclusionsLibres = (c.cible.exclusions_libres ?? []).join(', ');
    s.reseaux = reseauxNormalises(c.cible.origine?.reseaux ?? []);
    s.mots = reseauxNormalises(c.cible.origine?.mots ?? []);
    s.guides = reseauxNormalises(c.cible.origine?.guides ?? []);
  } else {
    s.reseauxModifies = true;
  }
  if (c.sequence && c.sequence.length > 0) {
    s.sequence = c.sequence.map((e) => ({ message_id: e.message_id, delai_jours: e.delai_jours }));
    const b2 = c.sequence[0]?.objet_b;
    s.ab = typeof b2 === 'string' && b2 !== '';
    s.objetB = typeof b2 === 'string' ? b2 : '';
  }
  s.repli = c.repli ?? {};
  if (c.depart_immediat === true) s.depart = 'immediat';
  if (c.debut_le) {
    const d = new Date(c.debut_le);
    const p = new Intl.DateTimeFormat('fr-CA', { timeZone: 'Europe/Paris', year: 'numeric', month: '2-digit', day: '2-digit' }).format(d);
    const h = new Intl.DateTimeFormat('fr-FR', { timeZone: 'Europe/Paris', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).format(d);
    s.jour = p;
    s.heure = h;
  }
  if (c.heures) s.fenetre = FENETRES.find((f) => f.de === c.heures?.de)?.id ?? '09-17';
  if (c.boites) {
    s.boites = c.boites;
    s.boitesChoisies = true;
  }
  if (c.plafond_jour) s.plafond = c.plafond_jour;
  return s;
}

/** Premier jour d'envoi réel : le jour choisi, ou le prochain jour ouvré. */
export function premierJourOuvre(jour: string): string {
  let j = jour;
  while (!estOuvre(j)) j = ajouterJours(j, 1);
  return j;
}
