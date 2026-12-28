import axios, { isAxiosError } from 'axios';
import type { AxiosError, AxiosResponse } from 'axios';
import { toast } from 'sonner';
import { memoriserArrivee } from './arrivee-console';
import { demanderConfirmation, ENTETE_CONFIRMATION } from './confirmation-forte';

const baseURL = import.meta.env['VITE_API_BASE_URL'] ?? 'https://api.localhost';

export const api = axios.create({
  baseURL: `${baseURL}/api/v1`,
  withCredentials: true,
  headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
  timeout: 30_000,
});

// CSRF token (Sanctum SPA) — récupère le cookie XSRF-TOKEN une seule fois
let csrfFetched = false;
export async function ensureCsrf(): Promise<void> {
  if (csrfFetched) return;
  await axios.get(`${baseURL}/sanctum/csrf-cookie`, { withCredentials: true, timeout: 30_000 });
  csrfFetched = true;
}

/**
 * Redemande le cookie CSRF même s'il a déjà été obtenu. Sert après un 419 :
 * le jeton mémorisé par `ensureCsrf` est périmé (session expirée ou
 * renouvelée), et le redemander une fois suffit le plus souvent.
 */
export async function rafraichirCsrf(): Promise<void> {
  csrfFetched = false;
  await ensureCsrf();
}

/** Un export est écrit EN ENTIER côté serveur avant de partir (jamais un fichier partiel) : le même délai que sa route (`delai-sql:300`). */
export const DELAI_EXPORT = 300_000;

const EST_EXPORT = /\/export(\?|$)/;
export const MESSAGE_EXPORT_PREPARE = 'Le fichier se prépare… cela peut prendre quelques minutes.';
export const MESSAGE_EXPORT_COUPE = 'L’export a été coupé avant la fin : aucun fichier n’a été enregistré. Relancez-le.';
/** Dernière ligne d'un export envoyé au fil de l'eau (`FichierCsv::FIN`) : sans elle, le fichier est incomplet. */
const MARQUE_FIN = '#FIN-EXPORT\n';
/** La marque occupe SA ligne : une dernière cellule qui vaudrait le même texte suit une virgule, jamais un retour à la ligne. */
const LIGNE_DE_FIN = `\n${MARQUE_FIN}`;

export class ExportCoupe extends Error {
  constructor() {
    super(MESSAGE_EXPORT_COUPE);
  }
}

/** « Le fichier se prépare », affiché tant que la réponse n'est pas là. Une seule annonce par route. */
function annoncerExport(url: string | undefined, enCours: boolean): void {
  if (url === undefined || !EST_EXPORT.test(url)) return;
  const id = `export:${url.split('?')[0] ?? url}`;
  const annonce = toast as Partial<typeof toast>; // un test qui simule `sonner` peut n'en donner qu'une partie
  if (enCours) annonce.loading?.(MESSAGE_EXPORT_PREPARE, { id });
  else annonce.dismiss?.(id);
}

/** Un export au fil de l'eau : la marque de fin est exigée, puis retirée du fichier. */
async function verifierLaFin(reponse: AxiosResponse): Promise<AxiosResponse> {
  if (reponse.headers['x-export-direct'] !== '1') return reponse;
  const corps: unknown = reponse.data;
  if (corps instanceof Blob) {
    const fin = corps.size - LIGNE_DE_FIN.length; // la marque est en ASCII : un octet par caractère
    if (fin < 0 || (await texteDe(corps.slice(fin))) !== LIGNE_DE_FIN) throw new ExportCoupe();
    reponse.data = corps.slice(0, fin + 1, corps.type); // le retour à la ligne de la dernière donnée reste
  } else {
    if (typeof corps !== 'string' || !corps.endsWith(LIGNE_DE_FIN)) throw new ExportCoupe();
    reponse.data = corps.slice(0, -MARQUE_FIN.length);
  }
  return reponse;
}

api.interceptors.request.use(async (config) => {
  if (EST_EXPORT.test(config.url ?? '')) config.timeout = DELAI_EXPORT;
  if (['post', 'put', 'patch', 'delete'].includes((config.method ?? '').toLowerCase())) {
    await ensureCsrf();
  }
  annoncerExport(config.url, true); // après le jeton : s'il échoue, aucune réponse ne viendrait retirer l'annonce
  return config;
});

// 🔴 Cet intercepteur travaillait sur un `error` implicitement `any` :
// `error?.response?.status` et `error?.response?.data?.error` traversaient trois
// accès non typés. La porte `pnpm lint` du dépôt, DÉCLARÉE BLOQUANTE dans
// `ci.yml`, les refusait — quatre erreurs `no-unsafe-*` et quatre
// `prefer-promise-reject-errors` sur ce seul fichier.
//
// Ce n'est pas une coquetterie de typage : sans forme déclarée, rien
// n'empêchait de lire `data.errors` (au pluriel) ou `data.code` et de croire
// que la redirection marchait. Le contrat du serveur est écrit ici, une fois.
type ReponseErreurApi = { error?: string; message?: string; methode?: string };

function texteDe(blob: Blob): Promise<unknown> {
  return new Promise((resolve) => {
    const lecteur = new FileReader();
    lecteur.onloadend = () => resolve(lecteur.result);
    lecteur.readAsText(blob);
  });
}

/** Un export refusé répond en JSON à une requête qui attendait un fichier : le corps est relu, pour que l'écran dise la vraie raison. */
async function lireRefusDExport(reponse: { data: unknown }): Promise<void> {
  const texte = reponse.data instanceof Blob ? await texteDe(reponse.data) : reponse.data;
  if (typeof texte !== 'string' || !texte.startsWith('{')) return;
  try {
    reponse.data = JSON.parse(texte) as unknown;
  } catch {
    // Pas du JSON : le corps reste tel quel, l'écran dit son message par défaut.
  }
}

/** La raison d'un export refusé, dite par le serveur ; sinon la phrase de l'écran. */
export function messageExport(erreur: unknown, defaut: string): string {
  if (erreur instanceof ExportCoupe) return erreur.message;
  // Aucune réponse (connexion ou délai), ou un intermédiaire qui abandonne : c'est une coupure, pas un refus.
  if (isAxiosError(erreur) && erreur.code !== 'ERR_CANCELED' && (erreur.response === undefined || [504, 524].includes(erreur.response.status))) return MESSAGE_EXPORT_COUPE;
  const corps: unknown = isAxiosError(erreur) ? erreur.response?.data : undefined;
  return typeof corps === 'object' && corps !== null && 'message' in corps && typeof corps.message === 'string' ? corps.message : defaut;
}

api.interceptors.response.use(
  async (resp) => {
    annoncerExport(resp.config.url, false);
    return verifierLaFin(resp);
  },
  async (error: unknown) => {
    const erreur = isAxiosError(error) ? (error as AxiosError<ReponseErreurApi>) : null;
    annoncerExport(erreur?.config?.url, false);
    if (erreur?.response !== undefined) await lireRefusDExport(erreur.response);
    const status = erreur?.response?.status;
    // Traduit ICI, une fois : plusieurs écrans affichent `message` tel quel.
    const corps = erreur?.response?.data;
    if (status === 403 && corps?.message !== undefined && REFUS_EN_ANGLAIS.has(corps.message)) {
      corps.message = MESSAGE_REFUS;
    }
    // Phrases par défaut de Laravel, jamais montrées en anglais. Panne : le message est retiré, l'écran dit le sien.
    if (corps?.message === 'Server Error' || corps?.message?.startsWith('No query results for model') === true) delete corps.message;
    if (status === 429 && corps?.message === 'Too Many Attempts.') corps.message = MESSAGE_TROP_DE_DEMANDES;
    const code = erreur?.response?.data?.error;

    // `prefer-promise-reject-errors` : on rejette avec une valeur dont le type
    // est établi, jamais avec un `unknown`. Le rejet reste l'objet d'origine
    // quand c'est bien une erreur Axios — les appelants qui lisent
    // `err.response` continuent de fonctionner à l'identique.
    const rejet = erreur ?? (error instanceof Error ? error : new Error(String(error)));

    // Les pages d'authentification (`/login`, `/magic-link…`, `/password-reset`)
    // gèrent elles-mêmes leur 401 : un lien magique expiré doit afficher
    // « Lien invalide ou expiré », pas renvoyer sans un mot vers /login.
    const pageAuth = ['/login', '/magic-link', '/password-reset'].some((p) =>
      window.location.pathname.startsWith(p),
    );
    if (status === 401 && !pageAuth) {
      memoriserArrivee();
      window.location.assign('/login');
      return Promise.reject(rejet);
    }

    // Le serveur EXIGE desormais la double authentification (middleware
    // EnsureTwoFactorPassed) : tant qu'elle n'est pas franchie, toute route
    // metier repond 403 `two_factor_required`. Sans ce renvoi, l'utilisateur
    // resterait devant un ecran en erreur sans savoir quoi faire - alors que
    // l'etape suivante tient en six chiffres.
    if (status === 403 && code === 'two_factor_required' && !window.location.pathname.startsWith('/2fa')) {
      memoriserArrivee();
      window.location.assign('/2fa');
      return Promise.reject(rejet);
    }

    // Meme raisonnement pour la premiere connexion : le serveur renvoie vers
    // l'enrolement, l'interface doit y conduire.
    if (status === 403 && code === 'first_login_required' && !window.location.pathname.startsWith('/2fa')) {
      memoriserArrivee();
      window.location.assign('/2fa');
      return Promise.reject(rejet);
    }

    // ENV-L4B : geste sensible d'envoi. Le refus arrive AVANT le geste : rejouer la même requête avec le code est sans risque de doublon.
    if (status === 403 && erreur?.config !== undefined) {
      const saisi = await demanderConfirmation(erreur.response?.data);
      if (saisi !== null) {
        erreur.config.headers.set(ENTETE_CONFIRMATION, saisi);
        return api.request(erreur.config);
      }
    }

    return Promise.reject(rejet);
  },
);

// ═══════════════════════════════════════════════════════════════════════════
// QUALIFIER UN ÉCHEC — le point UNIQUE où l'on décide ce qu'une erreur signifie
// ═══════════════════════════════════════════════════════════════════════════
//
// 🔴 DÉFAUT D25-001, mesuré par la passe P6 de l'audit 360 :
//    `grep -rn isError src/features` → 9 occurrences dans 4 fichiers, sur 35
//    écrans. Les 31 autres lisent `query.data?.data ?? []`, trouvent un tableau
//    vide et en concluent « il n'y a rien ». Sous 403 (droits manquants), sous
//    500 (base tombée) et sous 200-liste-vide, ces écrans rendaient un texte
//    STRICTEMENT IDENTIQUE — « Rien à arbitrer », « Aucun utilisateur ».
//
//    Trois situations, trois gestes OPPOSÉS (demander un rôle / alerter
//    l'exploitation / ne rien faire), une seule phrase.
//
//    Et les 4 écrans qui traitaient l'erreur ne lisaient pas davantage le code
//    HTTP : l'ancien écran du vivier étranger affichait « Impossible de charger le vivier
//    étranger » aussi bien sous 403 que sous 500.
//
// Le raisonnement vit ICI, une fois, et non dupliqué 35 fois — 35 copies, ce
// sont 35 occasions de diverger. Les écrans ne testent plus de code HTTP : ils
// passent l'erreur telle quelle à `<QueryErrorState error={…} />`.

/**
 * Ce qu'un échec d'API SIGNIFIE pour la personne devant l'écran.
 *
 *  - `session`     : 401 — reconnecte-toi (l'intercepteur ci-dessus redirige
 *                    déjà, mais la promesse est rejetée le temps du saut).
 *  - `refus`       : 403 — le serveur a répondu, et il a dit NON. Question de
 *                    rôle, jamais de panne. Réessayer est inutile.
 *  - `introuvable` : 404 — cette ressource n'existe pas. Différent de « vide ».
 *  - `requete`     : autre 4xx (422 validation, 429 quota) — la demande est en
 *                    cause, pas le serveur.
 *  - `panne`       : 5xx — le serveur a échoué. RIEN ne dit qu'il n'y a pas de
 *                    données : c'est tout l'objet de ce lot.
 *  - `reseau`      : aucune réponse (DNS, VPN coupé, délai de 30 s dépassé,
 *                    cf. `timeout` ligne 10). Pas de code HTTP du tout.
 *  - `inconnue`    : ce n'est pas une erreur axios. On n'invente rien.
 */
export type NatureErreurApi =
  | 'session'
  | 'refus'
  | 'introuvable'
  | 'requete'
  | 'panne'
  | 'trop_longue'
  | 'reseau'
  | 'inconnue';

export interface ErreurQualifiee {
  nature: NatureErreurApi;
  /** Le code HTTP, ou `null` quand le serveur n'a JAMAIS répondu. */
  status: number | null;
  /** Le code applicatif du corps (`{"error":"two_factor_required"}`), ou `null`. */
  code: string | null;
}

function natureDuStatut(status: number): NatureErreurApi {
  if (status === 401) return 'session';
  if (status === 403) return 'refus';
  if (status === 404) return 'introuvable';
  if (status >= 500) return 'panne';
  if (status >= 400) return 'requete';
  // 1xx/2xx/3xx en rejet : axios ne produit pas ça, mais rien ne doit être
  // requalifié en « refus » par défaut — on enverrait l'utilisateur réclamer
  // un droit qu'il possède déjà.
  return 'inconnue';
}

/**
 * Lit un rejet de promesse et dit ce qu'il est. N'ÉCRIT rien, ne redirige pas.
 *
 * ⚠️ `status: null` et non `0` quand il n'y a pas eu de réponse : un écran qui
 * afficherait « code HTTP 0 » ferait croire que le serveur a parlé.
 */
/** Le serveur a répondu 200 en disant qu'il n'a pas pu lire (`degraded`) : une panne, pas une liste vide. */
export class LectureDegradee extends Error {
  constructor() {
    super('Le serveur n’a pas pu lire les données.');
    this.name = 'LectureDegradee';
  }
}

export function qualifierErreur(error: unknown): ErreurQualifiee {
  if (error instanceof LectureDegradee) return { nature: 'panne', status: 200, code: null };
  if (!isAxiosError(error)) return { nature: 'inconnue', status: null, code: null };

  const erreur = error as AxiosError<ReponseErreurApi>;
  const reponse = erreur.response;

  // Pas de `response` = le serveur n'a jamais répondu. C'est le cas du VPN
  // coupé, du DNS mort et de l'expiration du délai — aucun rapport avec un
  // serveur qui répond 500.
  if (reponse === undefined) return { nature: 'reseau', status: null, code: null };

  const brut = reponse.data?.error;
  // 2026-10-02 — le serveur borne désormais chaque requête SQL d'écran à 15 s
  // et répond 503 `requete_trop_longue` au-delà. Ce n'est PAS une panne : le
  // geste attendu est d'affiner les filtres, pas de « signaler » un incident.
  const tropLongue = reponse.status === 503 && brut === 'requete_trop_longue';
  return {
    nature: tropLongue ? 'trop_longue' : natureDuStatut(reponse.status),
    status: reponse.status,
    // Une chaîne vide n'est pas un code : on la ramène à `null` pour qu'un
    // appelant puisse écrire `if (code === null)` sans piège.
    code: typeof brut === 'string' && brut.length > 0 ? brut : null,
  };
}

/**
 * Un geste est parti et sa réponse s'est perdue (coupure, délai dépassé, relais en 502, 504 ou 520 à 524) : le serveur l'a PEUT-ÊTRE fait.
 * L'écran ne dit alors ni « fait » ni « rien n'est fait » : il relit l'état et invite à vérifier.
 */
export function reponsePerdue(error: unknown): boolean {
  const { nature, status } = qualifierErreur(error);
  return nature === 'reseau' || (status !== null && (status === 502 || status === 504 || (status >= 520 && status <= 524)));
}

/** À dire d'un geste dont la réponse s'est perdue, avec ce qu'il faut regarder ensuite. */
export const GESTE_PERDU = 'La réponse du serveur s’est perdue : nous ne savons pas si c’est fait.';

/** À dire quand la création depuis une liste a perdu sa réponse. */
export const CREATION_PERDUE = 'La réponse du serveur s’est perdue : nous ne savons pas si c’est enregistré. Vérifiez la liste avant de recommencer.';

/**
 * Lot 2 UX (audit du 02/10/2026) — le message d'erreur du serveur, LISIBLE.
 *
 * Huit écrans recopiaient `data.message ?? data.error` et affichaient donc tel
 * quel un CODE technique quand le serveur n'avait pas écrit de phrase :
 * « workspace required », « slug already exists », « refresh failed »,
 * « cannot delete auto/llm tag ». Désormais :
 *  - une phrase écrite par le serveur (`message`) est rendue telle quelle ;
 *  - un code connu (`error`) est traduit par `MESSAGES_DES_CODES` ;
 *  - un code inconnu n'est JAMAIS affiché : on rend `null`, et l'écran
 *    retombe sur son propre message de repli, en français.
 */
export const MESSAGES_DES_CODES: Readonly<Record<string, string>> = {
  'workspace required': 'Aucun espace actif sur ce compte.',
  no_workspace: 'Aucun espace actif sur ce compte.',
  workspace_not_selected: 'Aucun espace de travail n’est sélectionné sur ce compte.',
  'slug already exists': 'Une étiquette porte déjà ce nom.',
  'refresh failed': 'La mise à jour a échoué. Réessayez dans un instant.',
  'cannot update auto/llm tag': 'Les étiquettes automatiques ou proposées par l’IA ne se modifient pas.',
  'cannot delete auto/llm tag (will be re-created by AutoTagger)':
    'Les étiquettes automatiques ou proposées par l’IA ne se suppriment pas : elles reviendraient seules.',
  requete_trop_longue: 'La recherche prend trop de temps. Affinez les filtres.',
};

/** Les deux refus 403 que le serveur écrit en anglais (Spatie et les politiques Laravel). */
const REFUS_EN_ANGLAIS = new Set(['User does not have the right permissions.', 'This action is unauthorized.']);
const MESSAGE_TROP_DE_DEMANDES = 'Trop de demandes à la suite. Patientez une minute, puis réessayez.';
export const MESSAGE_REFUS = 'Vous n’avez pas les droits pour cette action.';

export function messageApiLisible(err: unknown): string | null {
  if (typeof err !== 'object' || err === null) return null;
  const e = err as { response?: { data?: { message?: unknown; error?: unknown } } };
  const message = e.response?.data?.message;
  if (typeof message === 'string' && message.trim() !== '') return message;
  const code = e.response?.data?.error;
  if (typeof code === 'string') return MESSAGES_DES_CODES[code] ?? null;
  return null;
}
