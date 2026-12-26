import { jetonRobots } from '../config/agent';

/**
 * robots.txt permet-il ce chemin à notre robot (RFC 9309) ? Jumeau de `backend/app/Crm/Collecte/RegleRobots.php` : les deux sont jugés par
 * les mêmes cas (`backend/tests/fixtures/robots-cas.json`).
 *
 * Règle et chemin sont comparés sous UNE forme : caractères codés décodés (sauf « / », « ? », « # » et « % »), octets en UTF-8, et, pour le
 * chemin, points « .. » simplifiés comme le fait le navigateur. Au moindre doute de forme, l'interdiction gagne.
 *
 * Le fichier arrive ici déjà lu comme du texte UTF-8 : une lettre perdue (« \uFFFD », fichier en UTF-16 ou ISO-8859-1) vaut n'importe quoi
 * dans une interdiction, et annule une permission.
 */
interface Regle { autorise: boolean; motif: string }
interface Groupe { vu: boolean; regles: Regle[]; delai: number }

/** Le nom de produit seul : « AxionCRM/1.0 » → « axioncrm ». */
const nomSeul = (agent: string): string => (/^[A-Za-z_-]*/.exec(agent)?.[0] ?? '').toLowerCase();

/** Une chaîne dont chaque caractère est un octet UTF-8 ; un octet qui n'est pas de l'UTF-8 est lu en ISO-8859-1. */
function forme(texte: string): string {
  return Buffer.from(texte, 'utf8')
    .toString('latin1')
    .replace(/%([0-9a-f]{2})/gi, (_, h: string) => (/^(23|25|2f|3f)$/i.test(h) ? `%${h.toUpperCase()}` : String.fromCharCode(parseInt(h, 16))))
    .replace(/[\x00-\x7F]+|[\xC2-\xDF][\x80-\xBF]|[\xE0-\xEF][\x80-\xBF]{2}|[\xF0-\xF4][\x80-\xBF]{3}|([\x80-\xFF])/g, (m: string, seul?: string) =>
      seul === undefined ? m : Buffer.from(seul, 'utf8').toString('latin1'));
}

/** Le chemin et la requête d'une adresse, même vide : « /liste? » (`URL.search` perd ce « ? »). */
export function cheminDe(u: URL): string {
  return u.pathname + (u.search || (u.href.replace(/#.*/, '').endsWith('?') ? '?' : ''));
}

/** Le chemin tel qu'il part : même simplification que l'adresse donnée au navigateur. */
function cheminEnvoye(chemin: string): string {
  return forme(cheminDe(new URL(`http://x${chemin}`)));
}

/** Une lettre perdue au bord d'un mot (espace insécable d'un fichier ISO-8859-1) est une espace. */
const sansBords = (mot: string): string => mot.replaceAll('\uFFFD', ' ').trim();

/** `*` : n'importe quoi ; `$` final : fin exacte. Sans expression régulière : une règle ne peut pas épuiser le calcul. */
function correspond(motif: string, chemin: string): boolean {
  const exact = motif.endsWith('$');
  const [premier = '', ...morceaux] = (exact ? motif.slice(0, -1) : motif).split(/\*|\uFFFD+/).map(forme);
  if (!chemin.startsWith(premier)) return false;
  let position = premier.length;
  const dernier = exact ? morceaux.pop() : undefined;
  for (const m of morceaux) {
    const ici = chemin.indexOf(m, position);
    if (ici < 0) return false;
    position = ici + m.length;
  }
  if (!exact) return true;
  return dernier === undefined ? position === chemin.length : chemin.length - position >= dernier.length && chemin.endsWith(dernier);
}

/** Le groupe qui nous NOMME (nom entier, version ignorée), sinon le groupe « * ». Des User-agent successifs forment UN groupe. */
function groupeRetenu(txt: string): Groupe {
  const nous = nomSeul(jetonRobots());
  const etoile: Groupe = { vu: false, regles: [], delai: 0 };
  const nomme: Groupe = { vu: false, regles: [], delai: 0 };
  let actifs = new Set<Groupe>();
  let dansAgents = false;
  for (const brute of txt.replace(/^[\uFEFF\uFFFD]+/, '').replaceAll('\0', '').split(/\r\n|\r|\n/)) {
    const ligne = brute.replace(/#.*/, '').trim();
    const i = ligne.indexOf(':');
    if (i < 0) continue;
    const cle = sansBords(ligne.slice(0, i)).toLowerCase();
    const val = ligne.slice(i + 1).trim();
    if (cle === 'user-agent') {
      if (!dansAgents) actifs = new Set();
      dansAgents = true;
      const agent = sansBords(val);
      const groupe = agent === '*' ? etoile : nomSeul(agent) === nous ? nomme : null;
      if (groupe) {
        groupe.vu = true;
        actifs.add(groupe);
      }
      continue;
    }
    dansAgents = false;
    for (const g of actifs) {
      if (cle === 'disallow' && val !== '') g.regles.push({ autorise: false, motif: val });
      else if (cle === 'allow' && val !== '' && !val.includes('\uFFFD')) g.regles.push({ autorise: true, motif: val });
      else if (cle === 'crawl-delay') {
        const n = Number(val);
        if (Number.isFinite(n) && n > 0) g.delai = Math.max(g.delai, Math.round(n * 1000));
      }
    }
  }
  return nomme.vu ? nomme : etoile;
}

/** « /liste? » : selon l'outil, l'adresse part avec ou sans ce « ? » vide. Les deux doivent être permises. */
export function robotsAutorise(txt: string, chemin: string): boolean {
  const envoye = cheminEnvoye(chemin);
  const { regles } = groupeRetenu(txt);
  return permis(regles, envoye) && (envoye.indexOf('?') !== envoye.length - 1 || permis(regles, envoye.slice(0, -1)));
}

/** La règle la plus longue gagne ; à égalité, « autorisé ». Aucune règle pour nous = tout est permis. */
function permis(regles: Regle[], envoye: string): boolean {
  let longueur = -1;
  let autorise = true;
  for (const r of regles) {
    const l = forme(r.motif).length;
    if ((l > longueur || (l === longueur && r.autorise)) && correspond(r.motif, envoye)) {
      longueur = l;
      autorise = r.autorise;
    }
  }
  return autorise;
}

/** En millisecondes. */
export function crawlDelay(txt: string): number {
  return groupeRetenu(txt).delai;
}
