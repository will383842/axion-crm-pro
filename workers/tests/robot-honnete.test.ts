import { beforeEach, describe, expect, it, vi } from 'vitest';
import { readdirSync, readFileSync } from 'node:fs';
import { resolve } from 'node:path';

/** V1-17 — les navigateurs des workers disent leur vrai nom et obéissent à robots.txt. */
const RACINE = resolve(import.meta.dirname, '..');
const ROBOT = 'AxionCRM/1.0 (+https://axion-ia.com; contact@axion-ia.com)';

const faux = vi.hoisted(() => ({
  lancement: {} as { args?: string[] },
  contexte: {} as { userAgent?: string },
  scripts: 0,
  route: null as null | ((r: unknown) => Promise<void>),
  robots: {} as Record<string, { statut: number; corps?: string; vers?: string }>,
  demandes: [] as string[],
}));

vi.mock('playwright', () => ({
  chromium: {
    launch: async (o: { args?: string[] }) => {
      faux.lancement = o;
      return {
        isConnected: () => true,
        newContext: async (c: { userAgent?: string }) => {
          faux.contexte = c;
          return {
            addInitScript: async () => void faux.scripts++,
            route: async (_: string, f: (r: unknown) => Promise<void>) => void (faux.route = f),
            request: {
              get: async (url: string) => {
                faux.demandes.push(url);
                const r = faux.robots[url];
                if (!r) throw new Error('injoignable');
                return { status: () => r.statut, text: async () => r.corps ?? '', headers: () => (r.vers ? { location: r.vers } : {}) };
              },
            },
          };
        },
      };
    },
  },
}));
vi.mock('../src/utils/ssrf-guard', () => ({
  ensureSsrf: async (u: string) => {
    if (u.includes('169.254.')) throw new Error('ssrf');
  },
}));

const axiosGet = vi.hoisted(() => vi.fn());
vi.mock('axios', () => ({ default: { get: axiosGet } }));

const { HttpSourceScraper } = await import('../src/scrapers/http-source');
const { createContext } = await import('../src/browser/launcher');
const { robotsAutorise, crawlDelay } = await import('../src/collecte/executeur');
const { userAgent } = await import('../src/config/agent');

async function naviguer(url: string, principal = true, type = 'document'): Promise<'lue' | 'refusee'> {
  let issue: 'lue' | 'refusee' = 'refusee';
  await faux.route!({
    request: () => ({
      url: () => url,
      resourceType: () => type,
      isNavigationRequest: () => type === 'document',
      frame: () => ({ parentFrame: () => (principal ? null : {}) }),
    }),
    abort: async () => void (issue = 'refusee'),
    continue: async () => void (issue = 'lue'),
  });
  return issue;
}

function sources(dossier: string): string[] {
  return readdirSync(dossier, { recursive: true, encoding: 'utf-8' }).filter((f) => f.endsWith('.ts')).map((f) => resolve(dossier, f));
}

beforeEach(() => {
  faux.robots = {};
  faux.demandes = [];
});

describe('un seul nom honnête', () => {
  it('GARDE : aucun faux navigateur ni masquage dans workers/src', () => {
    const fichiers = sources(resolve(RACINE, 'src'));
    expect(fichiers.length).toBeGreaterThan(20);
    expect(fichiers.filter((f) => /Mozilla\/|navigator, 'webdriver'|AutomationControlled/i.test(readFileSync(f, 'utf-8')))).toEqual([]);
  });

  it('le navigateur annonce le robot, sans script de masquage', async () => {
    await createContext();
    expect(faux.contexte.userAgent).toBe(ROBOT);
    expect(faux.scripts).toBe(0);
    expect(faux.lancement.args?.join(' ')).not.toContain('AutomationControlled');
  });

  it('mêmes valeurs par défaut et mêmes variables que le backend', () => {
    const php = readFileSync(resolve(RACINE, '../backend/app/Crm/Collecte/AgentCollecte.php'), 'utf-8');
    const c = (n: string): string => new RegExp(`const ${n} = '([^']+)'`).exec(php)?.[1] ?? '';
    expect(userAgent({})).toBe(`${c('NOM')}/${c('VERSION')} (+${c('URL')}; ${c('CONTACT')})`);
    const config = readFileSync(resolve(RACINE, '../backend/config/collecte.php'), 'utf-8');
    for (const v of ['NOM', 'VERSION', 'URL', 'CONTACT']) expect(config).toContain(`COLLECTE_ROBOT_${v}`);
    expect(userAgent({ COLLECTE_ROBOT_URL: 'https://exemple.test/robot' })).toContain('(+https://exemple.test/robot; ');
    expect(userAgent({ COLLECTE_ROBOT_NOM: 'Mozilla', COLLECTE_ROBOT_CONTACT: 'a@b.test\r\nX: 1' })).toBe(ROBOT);
  });
});

describe('robots.txt', () => {
  it.each([
    ['absent', { statut: 404 }, 'lue'],
    ['permis', { statut: 200, corps: 'User-agent: *\nDisallow: /prive' }, 'lue'],
    ['interdit à tous', { statut: 200, corps: 'User-agent: *\nDisallow: /equipe' }, 'refusee'],
    ['interdit à notre nom', { statut: 200, corps: 'User-agent: AxionCRM\nDisallow: /\n\nUser-agent: *\nAllow: /' }, 'refusee'],
    ['en erreur', { statut: 503 }, 'refusee'],
    ['partiel', { statut: 206, corps: 'User-agent: *' }, 'refusee'],
  ])('%s', async (_nom, robots, attendu) => {
    await createContext();
    faux.robots['https://site.test/robots.txt'] = robots;
    expect(await naviguer('https://site.test/equipe')).toBe(attendu);
    expect(await naviguer('https://site.test/equipe')).toBe(attendu);
    expect(faux.demandes).toEqual(['https://site.test/robots.txt']); // une seule lecture par site
  });

  it('injoignable : la page n’est pas demandée ; les ressources de la page ne sont pas jugées', async () => {
    await createContext();
    expect(await naviguer('https://site.test/')).toBe('refusee');
    expect(await naviguer('https://autre.test/a.js', true, 'script')).toBe('lue');
    expect(await naviguer('https://autre.test/cadre', false)).toBe('lue');
    expect(faux.demandes).toEqual(['https://site.test/robots.txt']);
  });

  it('redirection de robots.txt suivie, jamais vers une adresse interne', async () => {
    await createContext();
    faux.robots['https://site.test/robots.txt'] = { statut: 301, vers: 'https://www.site.test/robots.txt' };
    faux.robots['https://www.site.test/robots.txt'] = { statut: 200, corps: 'User-agent: *\nDisallow: /' };
    expect(await naviguer('https://site.test/')).toBe('refusee');
    faux.robots['https://piege.test/robots.txt'] = { statut: 302, vers: 'http://169.254.169.254/' };
    faux.robots['http://169.254.169.254/'] = { statut: 404 };
    expect(await naviguer('https://piege.test/')).toBe('refusee');
    expect(faux.demandes).not.toContain('http://169.254.169.254/');
  });

  it.each([['Disallow: /cgi-bin', 'failed', 1], ['Disallow: /prive', 'success', 2]])('societe.com : « %s »', async (regle, statut, appels) => {
    axiosGet.mockReset();
    axiosGet.mockImplementation(async (u: string) => ({ status: 200, data: u.endsWith('/robots.txt') ? `User-agent: *\n${regle}` : 'page', headers: {} }));
    const r = await new HttpSourceScraper('societe-com').scrape({ run_id: 'r', source: 'societe-com', target_url: null, context: { siren: '000000000' } });
    expect(r.status).toBe(statut);
    expect(axiosGet).toHaveBeenCalledTimes(appels);
    for (const [, o] of axiosGet.mock.calls) expect(o.headers['User-Agent']).toBe(ROBOT);
  });

  it('l’exécuteur obéit au groupe qui nomme notre robot, sinon au groupe « * »', () => {
    const t = 'User-agent: AxionCRM\nDisallow: /x\nCrawl-delay: 9\n\nUser-agent: *\nDisallow: /y\n';
    expect(robotsAutorise(t, '/x')).toBe(false);
    expect(robotsAutorise(t, '/y')).toBe(true);
    expect(crawlDelay(t)).toBe(9000);
    expect(robotsAutorise('User-agent: Autre\nDisallow: /\n', '/x')).toBe(true);
  });
});
