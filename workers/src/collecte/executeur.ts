import { createHmac, randomUUID } from 'node:crypto';
import { jetonRobots } from '../config/agent';

/**
 * V2-17c — exécuteur de collecte (canal signé collecte/v1).
 * Tire UN travail, lit des pages en respectant robots.txt, l'anti-SSRF et un rythme limité, renvoie issue + compteurs.
 * AUCUN passage réel : la boucle (`boucle`) reste éteinte tant que COLLECTE_EXECUTEUR_ACTIF n'est pas « true ».
 * Les compteurs sont des nombres ; aucune donnée collectée ne remonte par ce canal (ingestion V2-03/04).
 */

export interface Travail {
  id: string;
  systeme: string;
  site_id: string | null;
  domaine: string;
}

export interface Resultat {
  issue: 'reussi' | 'echec';
  compteurs: Record<string, number>;
}

/**
 * Contrat de `lire` (à respecter par toute implémentation, Playwright compris) :
 *  - AUCUNE redirection n'est suivie : un 3xx est rendu tel quel (statut + corps), compté comme erreur ; l'exécuteur ne lit jamais `Location` ;
 *  - l'IP validée par `ssrf` (`ip`) est ÉPINGLÉE : la connexion se fait sur cette IP, sans nouvelle résolution DNS (anti-rebinding) ;
 *  - une erreur réseau lève une exception.
 */
export interface Dependances {
  ssrf: (url: string) => Promise<{ ok: boolean; reason?: string; ip?: string }>;
  lire: (url: string, options?: { ip?: string | undefined }) => Promise<{ statut: number; corps: string }>;
  attendre: (ms: number) => Promise<void>;
}

export const DELAI_MIN_MS = 3000;
export const PLAFOND_PAGES = 50;
export const PLAFOND_CRAWL_DELAY_MS = 60_000;
const HOTE_PUBLIC = /^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}$/i;

export function signerRequete(secret: string, chemin: string, corps: string, ts: number, nonce: string): Record<string, string> {
  if (secret === '') throw new Error('secret de signature vide');
  const signature = createHmac('sha256', secret).update(`${ts}.POST ${chemin}.${nonce}.${corps}`).digest('hex');
  return {
    'Content-Type': 'application/json',
    'X-Collecte-Timestamp': String(ts),
    'X-Collecte-Nonce': nonce,
    'X-Collecte-Signature': signature,
  };
}

interface Regle { autorise: boolean; chemin: string; motif: RegExp }

function motifRobots(chemin: string): RegExp {
  const fin = chemin.endsWith('$');
  const corps = (fin ? chemin.slice(0, -1) : chemin).split('*').map((m) => m.replace(/[.+?^${}()|[\]\\]/g, '\\$&')).join('.*');
  return new RegExp(`^${corps}${fin ? '$' : ''}`);
}

interface Groupe { regles: Regle[]; delai: number }

/**
 * Le groupe qui nomme notre robot, sinon le groupe « * ». Des lignes User-agent successives forment UN groupe, qui vaut pour
 * chacun des noms cités.
 */
function groupeRetenu(txt: string): Groupe {
  const jeton = jetonRobots();
  const etoile: Groupe = { regles: [], delai: 0 };
  const nomme: Groupe = { regles: [], delai: 0 };
  let trouve = false;
  let actifs = new Set<Groupe>();
  let enTete = false; // la ligne précédente était un User-agent
  for (const brute of txt.split(/\r?\n/)) {
    const ligne = brute.replace(/#.*/, '').trim();
    const i = ligne.indexOf(':');
    if (i < 0) continue;
    const cle = ligne.slice(0, i).trim().toLowerCase();
    const val = ligne.slice(i + 1).trim();
    if (cle === 'user-agent') {
      if (!enTete) actifs = new Set();
      enTete = true;
      if (val === '*') actifs.add(etoile);
      else if (val !== '' && jeton.includes(val.toLowerCase())) {
        actifs.add(nomme);
        trouve = true;
      }
      continue;
    }
    enTete = false;
    for (const g of actifs) {
      if (cle === 'disallow' && val !== '') g.regles.push({ autorise: false, chemin: val, motif: motifRobots(val) });
      else if (cle === 'allow' && val !== '') g.regles.push({ autorise: true, chemin: val, motif: motifRobots(val) });
      else if (cle === 'crawl-delay') {
        const n = Number(val);
        if (Number.isFinite(n) && n > 0) g.delai = Math.round(n * 1000);
      }
    }
  }
  return trouve ? nomme : etoile;
}

/** La règle la plus longue gagne ; à égalité, « autorisé ». Jokers * et $ gérés. Aucun groupe pour nous = tout est permis. */
export function robotsAutorise(txt: string, chemin: string): boolean {
  let meilleure: Regle | null = null;
  for (const r of groupeRetenu(txt).regles) {
    if (!r.motif.test(chemin)) continue;
    if (meilleure === null || r.chemin.length > meilleure.chemin.length || (r.chemin.length === meilleure.chemin.length && r.autorise)) meilleure = r;
  }
  return meilleure === null ? true : meilleure.autorise;
}

export function crawlDelay(txt: string): number {
  return groupeRetenu(txt).delai;
}

/** Lit les chemins d'UN domaine public. Chaque URL passe par l'anti-SSRF AVANT toute lecture. */
export async function executerTravail(
  travail: Travail,
  chemins: string[],
  d: Dependances,
  options: { plafondPages?: number } = {},
): Promise<Resultat> {
  const echec = (motif: string): Resultat => ({ issue: 'echec', compteurs: { [motif]: 1 } });
  if (!HOTE_PUBLIC.test(travail.domaine)) return echec('domaine_refuse');
  const origine = `https://${travail.domaine.toLowerCase()}`;
  const plafond = Math.min(options.plafondPages ?? PLAFOND_PAGES, PLAFOND_PAGES);

  const urlRobots = `${origine}/robots.txt`;
  const robotsSsrf = await d.ssrf(urlRobots);
  if (!robotsSsrf.ok) return echec('ssrf_refuse');
  let rob: { statut: number; corps: string };
  try {
    rob = await d.lire(urlRobots, { ip: robotsSsrf.ip });
  } catch {
    return echec('robots_indisponible');
  }
  if (rob.statut === 401 || rob.statut === 403 || rob.statut === 429) return echec('robots_acces');
  // Tout est permis seulement si robots.txt n'existe pas (404, 410) ; 5xx, redirection ou autre : on ne devine pas.
  if (rob.statut !== 200 && rob.statut !== 404 && rob.statut !== 410) return echec('robots_indisponible');
  const txt = rob.statut === 200 ? rob.corps : '';
  const delaiRobots = crawlDelay(txt);
  if (delaiRobots > PLAFOND_CRAWL_DELAY_MS) return echec('robots_delai');
  const delai = Math.max(DELAI_MIN_MS, delaiRobots);

  const compteurs: Record<string, number> = { pages: 0, refus_robots: 0, refus_ssrf: 0, erreurs: 0 };
  let premiere = true;
  for (const chemin of chemins) {
    if (compteurs['pages']! >= plafond) break;
    if (!chemin.startsWith('/') || chemin.startsWith('//')) continue;
    if (!robotsAutorise(txt, chemin)) {
      compteurs['refus_robots']!++;
      continue;
    }
    const url = origine + chemin;
    const verif = await d.ssrf(url);
    if (!verif.ok) {
      compteurs['refus_ssrf']!++;
      continue;
    }
    if (!premiere) await d.attendre(delai);
    premiere = false;
    // Une page en erreur (réseau, lecture) n'arrête pas le travail : elle est comptée.
    try {
      const r = await d.lire(url, { ip: verif.ip });
      compteurs['pages']!++;
      if (r.statut >= 300) compteurs['erreurs']!++;
    } catch {
      compteurs['erreurs']!++;
    }
  }
  return { issue: 'reussi', compteurs };
}

/** Un tour de boucle : tirer, exécuter, renvoyer. Éteint par défaut. */
/** Lecture réelle (Playwright) : volontairement NON branchée (`null`) ; un test peut en injecter une. */
export async function boucle(env: NodeJS.ProcessEnv = process.env, lectureBranchee: Dependances | null = null): Promise<void> {
  if (env['COLLECTE_EXECUTEUR_ACTIF'] !== 'true') return;
  const base = env['COLLECTE_CRM_URL'] ?? '';
  const secret = env['COLLECTE_HMAC_SECRET'] ?? '';
  if (base === '' || secret === '') throw new Error('COLLECTE_CRM_URL et COLLECTE_HMAC_SECRET sont requis');
  const appeler = async (chemin: string, charge: unknown): Promise<{ statut: number; json: unknown }> => {
    const corps = JSON.stringify(charge);
    const res = await fetch(base + chemin, { method: 'POST', headers: signerRequete(secret, chemin, corps, Math.floor(Date.now() / 1000), randomUUID()), body: corps });
    return { statut: res.status, json: await res.json().catch(() => null) };
  };
  // Le passage réel n'est branché qu'avec une lecture Playwright validée par le responsable : TANT QUE `lire` n'est pas branchée,
  // on ne tire AUCUN travail (tirer le ferait passer « tire » sans jamais le traiter).
  if (lectureBranchee === null) return;
  const tire = await appeler('/api/internal/collecte/v1/tirer', { executeur: env['COLLECTE_EXECUTEUR_NOM'] ?? 'workers' });
  const travail = (tire.json as { travail?: Travail | null } | null)?.travail;
  if (tire.statut !== 200 || !travail) return;
  const res = await executerTravail(travail, ['/'], lectureBranchee);
  await appeler('/api/internal/collecte/v1/resultat', { travail_id: travail.id, issue: res.issue, compteurs: res.compteurs });
}
