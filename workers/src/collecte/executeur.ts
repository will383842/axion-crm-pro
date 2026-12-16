import { createHmac, randomUUID } from 'node:crypto';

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

export interface Dependances {
  ssrf: (url: string) => Promise<{ ok: boolean; reason?: string }>;
  lire: (url: string) => Promise<{ statut: number; corps: string }>;
  attendre: (ms: number) => Promise<void>;
}

export const DELAI_MIN_MS = 3000;
export const PLAFOND_PAGES = 50;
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

interface Regle { autorise: boolean; chemin: string }

function groupeEtoile(txt: string): { regles: Regle[]; delai: number } {
  const regles: Regle[] = [];
  let delai = 0;
  let actif = false;
  for (const brute of txt.split(/\r?\n/)) {
    const ligne = brute.replace(/#.*/, '').trim();
    const i = ligne.indexOf(':');
    if (i < 0) continue;
    const cle = ligne.slice(0, i).trim().toLowerCase();
    const val = ligne.slice(i + 1).trim();
    if (cle === 'user-agent') {
      actif = val === '*';
    } else if (!actif) {
      continue;
    } else if (cle === 'disallow' && val !== '') regles.push({ autorise: false, chemin: val });
    else if (cle === 'allow' && val !== '') regles.push({ autorise: true, chemin: val });
    else if (cle === 'crawl-delay') {
      const n = Number(val);
      if (Number.isFinite(n) && n > 0) delai = Math.round(n * 1000);
    }
  }
  return { regles, delai };
}

/** La règle la plus longue gagne ; à égalité, « autorisé ». Aucun groupe « * » = tout est permis. */
export function robotsAutorise(txt: string, chemin: string): boolean {
  let meilleure: Regle | null = null;
  for (const r of groupeEtoile(txt).regles) {
    if (!chemin.startsWith(r.chemin)) continue;
    if (meilleure === null || r.chemin.length > meilleure.chemin.length || (r.chemin.length === meilleure.chemin.length && r.autorise)) meilleure = r;
  }
  return meilleure === null ? true : meilleure.autorise;
}

export function crawlDelay(txt: string): number {
  return groupeEtoile(txt).delai;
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
  if (!(await d.ssrf(urlRobots)).ok) return echec('ssrf_refuse');
  const rob = await d.lire(urlRobots);
  if (rob.statut === 401 || rob.statut === 403 || rob.statut === 429) return echec('robots_acces');
  const txt = rob.statut === 200 ? rob.corps : '';
  const delai = Math.max(DELAI_MIN_MS, crawlDelay(txt));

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
    if (!(await d.ssrf(url)).ok) {
      compteurs['refus_ssrf']!++;
      continue;
    }
    if (!premiere) await d.attendre(delai);
    premiere = false;
    const r = await d.lire(url);
    compteurs['pages']!++;
    if (r.statut >= 400) compteurs['erreurs']!++;
  }
  return { issue: 'reussi', compteurs };
}

/** Un tour de boucle : tirer, exécuter, renvoyer. Éteint par défaut. */
export async function boucle(env: NodeJS.ProcessEnv = process.env): Promise<void> {
  if (env['COLLECTE_EXECUTEUR_ACTIF'] !== 'true') return;
  const base = env['COLLECTE_CRM_URL'] ?? '';
  const secret = env['COLLECTE_HMAC_SECRET'] ?? '';
  if (base === '' || secret === '') throw new Error('COLLECTE_CRM_URL et COLLECTE_HMAC_SECRET sont requis');
  const appeler = async (chemin: string, charge: unknown): Promise<{ statut: number; json: unknown }> => {
    const corps = JSON.stringify(charge);
    const res = await fetch(base + chemin, { method: 'POST', headers: signerRequete(secret, chemin, corps, Math.floor(Date.now() / 1000), randomUUID()), body: corps });
    return { statut: res.status, json: await res.json().catch(() => null) };
  };
  const tire = await appeler('/api/internal/collecte/v1/tirer', { executeur: env['COLLECTE_EXECUTEUR_NOM'] ?? 'workers' });
  const travail = (tire.json as { travail?: Travail | null } | null)?.travail;
  if (tire.statut !== 200 || !travail) return;
  // Le passage réel n'est branché qu'avec une lecture Playwright validée par le responsable : ici, aucune page n'est lue.
  await appeler('/api/internal/collecte/v1/resultat', { travail_id: travail.id, issue: 'echec', compteurs: { non_branche: 1 } });
}
