/**
 * V4-14 — formulaire de recette : construit une définition « recette.v2 » à partir des champs de l'écran.
 * Rien n'est validé ici : le serveur (ValidateurRecette) reste l'autorité et répond 422 avec le chemin fautif.
 * Les parties que le formulaire ne montre pas (étapes d'action, classement) sont conservées telles quelles.
 */
export const MODES = ['sitemap', 'pagination', 'listes', 'api_json'] as const;
export const EXTRACTEURS = ['css', 'attr', 'regex', 'jsonld', 'microdata', 'api_json'] as const;
export const DECODEURS = ['', 'at_texte', 'entites', 'inverse', 'cfemail'] as const;
export const CHAMPS = ['nom', 'prenom', 'telephone', 'email', 'ville', 'code_postal', 'departement', 'region', 'secteur'] as const;

export type Champ = (typeof CHAMPS)[number];
export interface LigneChamp { extracteur: (typeof EXTRACTEURS)[number]; valeur: string; decodeur: string }
export interface FormRecette {
  moteur: 'http' | 'navigateur';
  mode: (typeof MODES)[number];
  depart: string;
  filtreUrl: string;
  modele: string;
  maxPages: string;
  arretSiVide: boolean;
  champs: Partial<Record<Champ, LigneChamp>>;
  attendus: Champ[];
  seuil: string;
}

type Objet = Record<string, unknown>;
const objet = (v: unknown): Objet => (typeof v === 'object' && v !== null && !Array.isArray(v) ? (v as Objet) : {});

export function formVide(): FormRecette {
  return { moteur: 'http', mode: 'sitemap', depart: '', filtreUrl: '', modele: '', maxPages: '', arretSiVide: true, champs: {}, attendus: ['nom'], seuil: '50' };
}

/** Relit une recette existante dans le formulaire (premier extracteur de chaque champ). */
export function formDepuis(def: unknown): FormRecette {
  const d = objet(def);
  const dec = objet(d.decouverte);
  const pag = objet(dec.pagination);
  const f = formVide();
  f.moteur = d.moteur === 'navigateur' ? 'navigateur' : 'http';
  f.mode = (MODES as readonly unknown[]).includes(dec.mode) ? (dec.mode as FormRecette['mode']) : 'sitemap';
  f.depart = typeof dec.depart === 'string' ? dec.depart : '';
  f.filtreUrl = typeof dec.filtre_url === 'string' ? dec.filtre_url : '';
  f.modele = typeof pag.modele === 'string' ? pag.modele : '';
  f.maxPages = typeof pag.max_pages === 'number' ? String(pag.max_pages) : '';
  f.arretSiVide = pag.arret_si_vide !== false;
  const champs = objet(objet(d.fiche).champs);
  for (const nom of CHAMPS) {
    const premier = Array.isArray(champs[nom]) ? objet((champs[nom] as unknown[])[0]) : {};
    const type = EXTRACTEURS.find((e) => typeof premier[e] === 'string');
    if (type) f.champs[nom] = { extracteur: type, valeur: String(premier[type]), decodeur: typeof premier.decodeur === 'string' ? premier.decodeur : '' };
  }
  const controle = objet(d.controle);
  if (Array.isArray(controle.champs_attendus)) f.attendus = controle.champs_attendus.filter((c): c is Champ => (CHAMPS as readonly unknown[]).includes(c));
  if (typeof controle.seuil_casse_pct === 'number') f.seuil = String(controle.seuil_casse_pct);
  return f;
}

/** `base` : recette courante, dont on garde ce que le formulaire ne montre pas. */
export function construireRecette(f: FormRecette, domaine: string, base: unknown = null): Objet {
  const b = objet(base);
  const bd = objet(b.decouverte);
  const decouverte: Objet = { mode: f.mode };
  if (f.mode !== 'pagination' && f.depart.trim() !== '') decouverte.depart = f.depart.trim();
  if (f.mode === 'pagination' && f.depart.trim() !== '') decouverte.depart = f.depart.trim();
  if (f.filtreUrl.trim() !== '') decouverte.filtre_url = f.filtreUrl.trim();
  if (f.mode === 'pagination' || f.mode === 'api_json') {
    const p: Objet = {};
    if (f.mode === 'pagination') p.modele = f.modele.trim();
    if (f.maxPages.trim() !== '') p.max_pages = Number(f.maxPages);
    p.arret_si_vide = f.arretSiVide;
    decouverte.pagination = p;
  }
  if (Array.isArray(bd.etapes_liste) && bd.etapes_liste.length) decouverte.etapes_liste = bd.etapes_liste;
  const champs: Objet = {};
  for (const nom of CHAMPS) {
    const l = f.champs[nom];
    if (!l || l.valeur.trim() === '') continue;
    const ancien = Array.isArray(objet(objet(b.fiche).champs)[nom]) ? (objet(objet(b.fiche).champs)[nom] as unknown[]).slice(1) : [];
    champs[nom] = [{ [l.extracteur]: l.valeur.trim(), ...(l.decodeur ? { decodeur: l.decodeur } : {}) }, ...ancien];
  }
  const fiche: Objet = { champs };
  const etapes = objet(b.fiche).etapes;
  if (Array.isArray(etapes) && etapes.length) fiche.etapes = etapes;
  const r: Objet = {
    format: 'recette.v2',
    site: domaine,
    moteur: f.moteur,
    decouverte,
    fiche,
    controle: { champs_attendus: f.attendus.filter((c) => c in champs), seuil_casse_pct: Number(f.seuil) },
  };
  if (b.classement !== undefined) r.classement = b.classement;
  return r;
}
