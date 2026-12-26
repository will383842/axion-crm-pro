import { robotsAutorise } from './regle-robots';
import { ensureSsrf } from './ssrf-guard';

/** Un GET sans suivre la redirection : `vers` porte l'en-tête Location. */
export type LireRobots = (url: string) => Promise<{ statut: number; corps: string; vers?: string | undefined }>;

const SAUTS_MAX = 3;

/** Le robots.txt d'une origine ; `null` = illisible, donc rien n'est visité. Absent (4xx) = tout est permis ; partiel (206) = illisible. */
async function contenu(origine: string, lire: LireRobots): Promise<string | null> {
  let url = `${origine}/robots.txt`;
  try {
    for (let saut = 0; saut <= SAUTS_MAX; saut++) {
      await ensureSsrf(url);
      const r = await lire(url);
      if (r.statut === 206) return null;
      if (r.statut >= 200 && r.statut < 300) return r.corps;
      if (r.statut >= 400 && r.statut < 500) return '';
      if (r.statut >= 500 || !r.vers) return null;
      url = new URL(r.vers, url).toString();
    }
  } catch {
    // injoignable ou adresse refusée : on ne devine pas
  }
  return null;
}

/** V1-17 — juge « cette page m'est-elle permise ? » ; robots.txt n'est lu qu'une fois par site. Un refus n'est jamais contourné. */
export function jugeRobots(lire: LireRobots): (url: string) => Promise<boolean> {
  const connus = new Map<string, Promise<string | null>>();
  return async (url) => {
    const u = new URL(url);
    if (!connus.has(u.origin)) connus.set(u.origin, contenu(u.origin, lire));
    const txt = await connus.get(u.origin)!;
    return txt !== null && robotsAutorise(txt, u.pathname + u.search);
  };
}
