import { beforeEach, describe, expect, it, vi } from 'vitest';
import { readdirSync, readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { createHash } from 'node:crypto';
import { runInNewContext } from 'node:vm';

/** V1-17 — les navigateurs des workers disent leur vrai nom et obéissent à robots.txt. */
const RACINE = resolve(import.meta.dirname, '..');
const ROBOT = 'AxionCRM/1.0 (+https://axion-ia.com; contact@axion-ia.com)';

const faux = vi.hoisted(() => ({
  lancement: {} as { args?: string[] },
  contexte: {} as { userAgent?: string; serviceWorkers?: string },
  scripts: [] as unknown[],
  // La page : ce que Chromium annonce (`framenavigated`, `load`), et les `goto` en attente.
  page: {} as Record<string, (e?: unknown) => void>,
  visites: [] as { url: string; finir: (r: unknown) => void }[],
  route: null as null | ((r: unknown) => Promise<void>),
  robots: {} as Record<string, { statut: number; corps?: string; vers?: string }>,
  demandes: [] as string[],
  motif: undefined as string | undefined,
  // Ce que Chromium voit : la pause avant chaque document (`Fetch.requestPaused`), redirections comprises.
  cdp: {} as Record<string, (e: unknown) => void>,
  ordres: [] as { methode: string; options?: unknown }[],
}));

vi.mock('playwright', () => ({
  chromium: {
    launch: async (o: { args?: string[] }) => {
      faux.lancement = o;
      return {
        isConnected: () => true,
        newContext: async (c: { userAgent?: string; serviceWorkers?: string }) => {
          faux.contexte = c;
          return {
            addInitScript: async (s: unknown) => void faux.scripts.push(s),
            newPage: async () => ({
              addInitScript: async (s: unknown) => void faux.scripts.push(s),
              on: (nom: string, f: (e?: unknown) => void) => void (faux.page[nom] = f),
              mainFrame: () => 'principal',
              goto: (url: string) => new Promise((finir) => void faux.visites.push({ url, finir })),
            }),
            newCDPSession: async () => ({
              on: (nom: string, f: (e: unknown) => void) => void (faux.cdp[nom] = f),
              send: async (methode: string, options?: unknown) => void faux.ordres.push({ methode, options }),
            }),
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
const { createContext, SANS_PRECHARGEMENT } = await import('../src/browser/launcher');
const { robotsAutorise, crawlDelay } = await import('../src/collecte/executeur');
const { userAgent } = await import('../src/config/agent');

/** Tout ce par quoi un script pourrait changer l'identité ou les empreintes du navigateur, y compris par un nom recomposé. */
const IDENTITE = /navigator|user.?agent|webdriver|plugin|mimeType|language|platform|hardware|deviceMemory|permission|chrome|webgl|canvas|toDataURL|getImageData|audio|screen|Intl|Date|font|defineProperty|Proxy|Reflect|Function\(|eval|window|globalThis|self|\[['"`]/i;

async function naviguer(url: string, principal = true, type = 'document', page?: object, entetes: Record<string, string> = {}): Promise<'lue' | 'refusee'> {
  const cible = page ?? (await contexte.newPage());
  let issue: 'lue' | 'refusee' = 'refusee';
  await faux.route!({
    request: () => ({
      url: () => url,
      resourceType: () => type,
      headers: () => entetes,
      isNavigationRequest: () => type === 'document',
      frame: () => ({ parentFrame: () => (principal ? null : {}), page: () => cible }),
    }),
    abort: async (motif?: string) => {
      issue = 'refusee';
      faux.motif = motif;
    },
    continue: async () => void (issue = 'lue'),
  });
  return issue;
}

let contexte: Awaited<ReturnType<typeof createContext>>;

/** Le strict nécessaire d'une page pour jouer le script posé : la CI n'a pas de Chromium. Le vrai est joué par `redirection-navigateur`. */
function fauxDom() {
  type Options = { childList?: boolean; subtree?: boolean; attributeFilter?: string[]; attributeOldValue?: boolean };
  const guetteurs: { racine: Element; f: (c: object[]) => void; o: Options }[] = [];
  const dedans = (e: Element): Element[] => e.enfants.flatMap((x) => [x, ...dedans(x)]);
  class Element {
    get nodeType(): number { return this.localName === '#document' ? 9 : this.localName === '#ombre' ? 11 : 1; }
    options: { mode?: string; clonable?: boolean } = {};
    enfants: Element[] = [];
    parent: Element | null = null;
    shadowRoot: Element | null = null;
    constructor(public localName: string, public type = '') {}
    getAttribute(nom: string): string | null { return nom === 'type' ? this.type : null; }
    querySelectorAll(): Element[] { return dedans(this); }
    remove(): void { this.parent = null; }
    attachShadow(o: object): Element { return Object.assign(new Element('#ombre'), { options: o }); }
  }
  const racineDe = (e: Element): Element => (e.parent ? racineDe(e.parent) : e);
  const changerType = (e: Element, type: string): void => {
    const oldValue = e.type;
    e.type = type;
    guetteurs.filter((g) => g.racine === racineDe(e) && g.o.attributeFilter?.includes('type')).forEach((g) => g.f([{ target: e, addedNodes: [], oldValue: g.o.attributeOldValue ? oldValue : null }]));
  };
  const ajouter = (ou: Element, quoi: string | Element, type = '', annoncer = true): Element => {
    const e = typeof quoi === 'string' ? new Element(quoi, type) : quoi;
    e.parent = ou;
    ou.enfants.push(e);
    if (annoncer) guetteurs.filter((g) => g.racine === racineDe(ou)).forEach((g) => g.f([{ target: ou, addedNodes: [e] }]));
    return e;
  };
  class Guetteur {
    constructor(private f: (c: object[]) => void) {}
    observe(racine: Element, o: Options): void { if (o.childList && o.subtree) guetteurs.push({ racine, f: this.f, o }); }
  }
  return { ajouter, changerType, document: new Element('#document'), Element, Guetteur };
}

function sources(dossier: string): string[] {
  return readdirSync(dossier, { recursive: true, encoding: 'utf-8' }).filter((f) => f.endsWith('.ts')).map((f) => resolve(dossier, f));
}

beforeEach(() => {
  faux.robots = {};
  faux.demandes = [];
  faux.ordres = [];
  faux.visites = [];
});

describe('un seul nom honnête', () => {
  it('GARDE : aucun faux navigateur ni masquage dans workers/src', () => {
    const fichiers = sources(resolve(RACINE, 'src'));
    expect(fichiers.length).toBeGreaterThan(20);
    expect(fichiers.filter((f) => /Mozilla\/|navigator, 'webdriver'|AutomationControlled/i.test(readFileSync(f, 'utf-8')))).toEqual([]);
  });

  it('le navigateur annonce le robot, sans script de masquage', async () => {
    faux.scripts = [];
    await (await createContext()).newPage();
    expect(faux.contexte.userAgent).toBe(ROBOT);
    // Un seul script, exactement celui-ci : il retire les préchargements. Le changer oblige à changer l'empreinte, donc à le relire.
    expect(faux.scripts).toEqual([{ content: SANS_PRECHARGEMENT }]);
    expect(createHash('sha256').update(SANS_PRECHARGEMENT).digest('hex')).toBe('f892f0cb05b627ad8128a047dd85acaa0aa811b93e1a758c2f2dbb22756445e8');
    expect(SANS_PRECHARGEMENT).not.toMatch(IDENTITE);
    expect(faux.ordres.map((o) => o.methode).filter((m) => !/^(Page|Fetch)\.enable$/.test(m))).toEqual([]);
    expect(faux.lancement.args?.join(' ')).not.toContain('AutomationControlled');
  });

  it('GARDE : aucun autre script posé dans les pages, aucune identité changée par Chromium', () => {
    const lignes = sources(resolve(RACINE, 'src')).flatMap((f) => readFileSync(f, 'utf-8').split('\n'));
    expect(lignes.filter((l) => /addInitScript|OnNewDocument|exposeFunction|exposeBinding/.test(l)).map((l) => l.trim())).toEqual(['await ctx.addInitScript({ content: SANS_PRECHARGEMENT });']);
    expect(lignes.filter((l) => /UserAgentOverride|setExtraHTTPHeaders|playwright-extra|stealth/i.test(l))).toEqual([]);
  });

  it.each(['Object.defineProperty(navigator, "x", {})', 'w.userAgent = 1', 'delete p.webdriver', 'a.plugins', 'a.languages', 'WebGLRenderingContext', 'c.toDataURL()', 'window.chrome', 'screen.width', 'Intl.DateTimeFormat', 'AudioContext', 'window["navi" + "gator"]'])('un script qui touche à l’identité serait refusé : %s', (script) => {
    expect(script).toMatch(IDENTITE);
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
    contexte = await createContext();
    faux.robots['https://site.test/robots.txt'] = robots;
    expect(await naviguer('https://site.test/equipe')).toBe(attendu);
    expect(await naviguer('https://site.test/equipe')).toBe(attendu);
    expect(faux.demandes).toEqual(['https://site.test/robots.txt']); // une seule lecture par site
  });

  it('adresse finie par un « ? » seul : jugée avec lui', async () => {
    contexte = await createContext();
    faux.robots['https://site.test/robots.txt'] = { statut: 200, corps: 'User-agent: *\nDisallow: /*?' };
    expect(await naviguer('https://site.test/liste')).toBe('lue');
    expect(await naviguer('https://site.test/liste?')).toBe('refusee');
    expect(await naviguer('https://site.test/liste?#haut')).toBe('refusee');
  });

  it('injoignable : la page n’est pas demandée ; les ressources de la page ne sont pas jugées', async () => {
    contexte = await createContext();
    expect(await naviguer('https://site.test/')).toBe('refusee');
    expect(await naviguer('https://autre.test/a.js', true, 'script')).toBe('lue');
    expect(await naviguer('https://autre.test/cadre', false)).toBe('lue');
    expect(faux.demandes).toEqual(['https://site.test/robots.txt']);
  });

  it('redirection de robots.txt suivie, jamais vers une adresse interne', async () => {
    contexte = await createContext();
    faux.robots['https://site.test/robots.txt'] = { statut: 301, vers: 'https://www.site.test/robots.txt' };
    faux.robots['https://www.site.test/robots.txt'] = { statut: 200, corps: 'User-agent: *\nDisallow: /' };
    expect(await naviguer('https://site.test/')).toBe('refusee');
    faux.robots['https://piege.test/robots.txt'] = { statut: 302, vers: 'http://169.254.169.254/' };
    faux.robots['http://169.254.169.254/'] = { statut: 404 };
    expect(await naviguer('https://piege.test/')).toBe('refusee');
    expect(faux.demandes).not.toContain('http://169.254.169.254/');
  });

  it('redirection : chaque document mis en pause par Chromium est jugé, sauf un cadre connu', async () => {
    contexte = await createContext();
    faux.robots['https://site.test/robots.txt'] = { statut: 200, corps: 'User-agent: *\nDisallow: /interdit' };
    faux.ordres = [];
    await contexte.newPage();
    expect(faux.ordres.at(-1)).toEqual({ methode: 'Fetch.enable', options: { patterns: [{ urlPattern: '*', resourceType: 'Document', requestStage: 'Request' }, { urlPattern: '*', resourceType: 'Document', requestStage: 'Response' }] } });
    const arrivee = async (requestId: string, url: string, frameId = 'page'): Promise<unknown> => {
      faux.cdp['Fetch.requestPaused']!({ requestId, frameId, request: { url } });
      await vi.waitFor(() => expect(JSON.stringify(faux.ordres.at(-1))).toContain(requestId));
      return faux.ordres.at(-1);
    };
    expect(await arrivee('r1', 'https://site.test/fiche')).toEqual({ methode: 'Fetch.continueRequest', options: { requestId: 'r1' } });
    expect(await arrivee('r2', 'https://site.test/interdit/a')).toEqual({ methode: 'Fetch.failRequest', options: { requestId: 'r2', errorReason: 'Aborted' } });
    expect(await arrivee('r3', 'https://injoignable.test/')).toMatchObject({ methode: 'Fetch.failRequest' });
    faux.cdp['Page.frameAttached']!({ frameId: 'cadre' });
    expect(await arrivee('r4', 'https://site.test/interdit/a', 'cadre')).toMatchObject({ methode: 'Fetch.continueRequest' });
  });

  it('aucun relais ni préchargement : le site ne peut pas demander une page à notre place', async () => {
    contexte = await createContext();
    expect(faux.contexte.serviceWorkers).toBe('block');
    for (const nom of ['sec-purpose', 'purpose']) expect(await naviguer('https://site.test/a', true, 'other', undefined, { [nom]: 'prefetch' })).toBe('refusee');
    expect(await naviguer('https://site.test/a', true, 'other')).toBe('lue');
  });

  it('`rel=prerender` éteint au lancement, sans perdre l’option posée par Playwright', async () => {
    await createContext();
    expect(faux.lancement.args?.filter((a) => a.startsWith('--enable-features='))).toEqual(['--enable-features=CDPScreenshotNewSurface,NoStatePrefetchHoldback']);
  });

  it('PLAYWRIGHT A CHANGÉ SON OPTION ? la nôtre remplace la sienne : la recopier dans `launcher.ts`', async () => {
    await createContext();
    const dossier = resolve(dirname(createRequire(createRequire(import.meta.url).resolve('playwright')).resolve('playwright-core/package.json')), 'lib');
    const fichiers = readdirSync(dossier, { recursive: true, encoding: 'utf-8' }).filter((f) => f.endsWith('.js') && !/electron|vite/.test(f));
    const siennes = fichiers.flatMap((f) => [...readFileSync(resolve(dossier, f), 'utf-8').matchAll(/--enable-features=?([\w,]*)/g)].map((m) => m[1]));
    const notre = faux.lancement.args?.find((a) => a.startsWith('--enable-features='))?.slice('--enable-features='.length).split(',') ?? [];
    expect(siennes).toEqual([notre.filter((o) => o !== 'NoStatePrefetchHoldback').join(',')]);
  });

  it('réponse : seul l’en-tête `Speculation-Rules` est retiré ; sans lui, ou en cas d’échec, rien n’est récrit', async () => {
    contexte = await createContext();
    await contexte.newPage();
    const reponse = async (e: object): Promise<unknown> => {
      faux.ordres = [];
      faux.cdp['Fetch.requestPaused']!({ requestId: 'r', frameId: 'page', request: { url: 'https://site.test/' }, ...e });
      await vi.waitFor(() => expect(faux.ordres).toHaveLength(1));
      return faux.ordres[0];
    };
    const autres = [{ name: 'Set-Cookie', value: 'a=1' }, { name: 'set-cookie', value: 'b=2' }];
    expect(await reponse({ responseStatusCode: 203, responseHeaders: [autres[0], { name: 'speculation-RULES', value: '"/r.json"' }, autres[1]] })).toEqual({ methode: 'Fetch.continueResponse', options: { requestId: 'r', responseCode: 203, responseHeaders: autres } });
    expect(await reponse({ responseStatusCode: 200, responseHeaders: autres })).toEqual({ methode: 'Fetch.continueResponse', options: { requestId: 'r' } });
    expect(await reponse({ responseErrorReason: 'Failed' })).toEqual({ methode: 'Fetch.continueResponse', options: { requestId: 'r' } });
    expect(faux.demandes).toEqual([]); // une réponse n'est pas jugée une seconde fois
  });

  it('script posé : retire les balises de préchargement, où qu’elles soient, et rien d’autre', () => {
    const { ajouter, document, Element, Guetteur } = fauxDom();
    const avant = ajouter(document, 'script', 'speculationrules');
    runInNewContext(SANS_PRECHARGEMENT, { document, Element, DocumentFragment: Element, WeakSet, MutationObserver: Guetteur });
    expect(avant.parent).toBeNull();
    const retires = ['speculationrules', ' SpeculationRules\n'].map((t) => ajouter(document, 'script', t));
    const gardes = ['', 'module', 'application/ld+json'].map((t) => ajouter(document, 'script', t));
    const bloc = new Element('div');
    const dedans = ajouter(bloc, 'script', 'speculationrules', false);
    ajouter(document, bloc);
    const hote = ajouter(document, 'div');
    const ombre = hote.attachShadow({ mode: 'closed' });
    const cache = ajouter(ombre, 'script', 'speculationrules');
    const declare = new Element('div');
    declare.shadowRoot = new Element('#ombre'); // racine écrite en HTML : `attachShadow` n'est pas appelé
    const ecrit = ajouter(declare.shadowRoot, 'script', 'speculationrules', false);
    ajouter(document, declare);
    const change = ajouter(document, 'script', 'module');
    change.type = 'speculationrules';
    ajouter(change, 'texte');
    expect([...retires, dedans, cache, ecrit, change].map((e) => e.parent)).toEqual(Array(6).fill(null));
    expect(gardes.map((e) => e.parent)).toEqual([document, document, document]);
  });

  it('script posé : élément venu d’un autre cadre, type changé, fonctions remplacées par la page, copie d’une racine fermée', () => {
    const { ajouter, changerType, document, Element, Guetteur } = fauxDom();
    // Un autre cadre a sa propre classe `Element` : `instanceof` y est faux.
    class ElementDuCadre extends Element { static override [Symbol.hasInstance](): boolean { return false; } }
    runInNewContext(SANS_PRECHARGEMENT, { document, Element: ElementDuCadre, DocumentFragment: Element, WeakSet, MutationObserver: Guetteur });
    const venu = ajouter(document, 'script', 'speculationrules');
    const quitte = ajouter(document, 'script', 'speculationrules', false); // le guetteur ne parle qu'après le changement
    changerType(quitte, 'x');
    const devient = ajouter(document, 'script', 'module');
    changerType(devient, 'speculationrules');
    const garde = ajouter(document, 'script', 'module');
    changerType(garde, 'text/plain');
    const champ = ajouter(document, 'input', 'speculationrules');
    changerType(champ, 'text');
    expect([venu, quitte, devient, garde, champ].map((e) => e.parent === null)).toEqual([true, true, true, false, false]);
    const hote = ajouter(document, 'div');
    const racine = (options: object) => ElementDuCadre.prototype.attachShadow.call(hote, options).options;
    const fermee = racine({ mode: 'closed', clonable: true });
    expect([fermee.mode, fermee.clonable]).toEqual(['closed', false]);
    expect(racine({ mode: 'open', clonable: true })).toEqual({ mode: 'open', clonable: true });
    const rien = (): never => { throw new Error('fonction remplacée par la page'); };
    const bloc = new Element('div');
    const dedans = ajouter(bloc, 'script', 'speculationrules', false);
    const ombre = new Element('#ombre');
    const cache = ajouter(ombre, 'script', 'speculationrules', false);
    ajouter(bloc, 'div', '', false).shadowRoot = ombre;
    for (const nom of ['remove', 'getAttribute', 'querySelectorAll'] as const) Element.prototype[nom] = rien;
    Guetteur.prototype.observe = rien;
    ajouter(document, bloc);
    const tard = ajouter(ombre, 'script', 'speculationrules');
    expect([dedans, cache, tard].map((e) => e.parent === null)).toEqual([true, true, true]);
  });

  it('page partie vers un refus : `goto` échoue aussitôt pendant le chargement, jamais avant ni après', async () => {
    contexte = await createContext();
    faux.robots['https://site.test/robots.txt'] = { statut: 200, corps: 'User-agent: *\nDisallow: /interdit' };
    const page = await contexte.newPage();
    const refuser = () => naviguer('https://site.test/interdit', true, 'document', page);
    const issue = async (p: Promise<unknown>) => Promise.race([p.then(() => 'lue', (e: Error) => e.message), new Promise((r) => setTimeout(() => r('attend'), 20))]);
    let visite = page.goto('https://site.test/a');
    await refuser(); // la page d'avant insiste : la visite n'est pas touchée
    faux.page.framenavigated!('cadre');
    await refuser();
    expect(await issue(visite)).toBe('attend');
    faux.page.framenavigated!('principal');
    await refuser();
    expect(await issue(visite)).toContain('refusée par robots.txt');
    visite = page.goto('https://site.test/b');
    faux.page.framenavigated!('principal');
    faux.page.load!();
    await refuser();
    expect(await issue(visite)).toBe('attend');
    faux.visites.at(-1)!.finir({});
    expect(await issue(visite)).toBe('lue');
    visite = page.goto('https://site.test/calme', { waitUntil: 'networkidle' }); // celle-là finit quand même : elle est lue
    faux.page.framenavigated!('principal');
    await refuser();
    expect(await issue(visite)).toBe('attend');
    faux.visites.at(-1)!.finir({});
    expect(await issue(visite)).toBe('lue');
    visite = page.goto('https://site.test/c');
    faux.page.framenavigated!('principal');
    faux.cdp['Fetch.requestPaused']!({ requestId: 'r', frameId: 'page', request: { url: 'https://site.test/interdit' } }); // après redirection
    expect(await issue(visite)).toContain('refusée par robots.txt');
  });

  it('trois détours vers un refus : la page ne demande plus rien, et elle est quittée avant la suivante', async () => {
    contexte = await createContext();
    faux.robots['https://site.test/robots.txt'] = { statut: 200, corps: 'User-agent: *\nDisallow: /interdit' };
    const page = await contexte.newPage();
    const demander = () => naviguer('https://site.test/ok', true, 'document', page);
    for (let n = 1; n <= 3; n++) {
      expect(await demander()).toBe('lue');
      faux.cdp['Fetch.requestPaused']!({ requestId: `r${n}`, frameId: 'page', request: { url: 'https://site.test/interdit' } });
      await vi.waitFor(() => expect(JSON.stringify(faux.ordres)).toContain(`r${n}`));
    }
    expect(await demander()).toBe('refusee');
    void page.goto('https://site.test/ok');
    expect(faux.visites.map((v) => v.url)).toEqual(['about:blank']);
    faux.visites[0]!.finir(null);
    await vi.waitFor(() => expect(faux.visites.map((v) => v.url)).toEqual(['about:blank', 'https://site.test/ok']));
    expect(await demander()).toBe('lue');
  });

  it('une fenêtre ouverte par le site n’a pas de garde : rien n’est demandé', async () => {
    contexte = await createContext();
    faux.robots['https://site.test/robots.txt'] = { statut: 404 };
    expect(await naviguer('https://site.test/')).toBe('lue');
    expect(await naviguer('https://site.test/', true, 'document', {})).toBe('refusee');
    expect(faux.motif).toBe('aborted'); // sans page d'erreur, qui ferait perdre la page suivante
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
