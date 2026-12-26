import { createServer, type Server } from 'node:http';
import type { AddressInfo } from 'node:net';
import { existsSync } from 'node:fs';
import type * as Playwright from 'playwright';
import { chromium } from 'playwright';
import { afterAll, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

/** Vrai Chromium, vrais serveurs locaux : le robots.txt de l'arrivée est jugé AVANT chaque redirection de la page. Aucun réseau. */
vi.mock('../src/utils/ssrf-guard', () => ({ ensureSsrf: async () => undefined }));
/** Le Chromium de ce Playwright, sinon celui de la machine d'essai. */
const NAVIGATEUR = vi.hoisted(() => ({ chemin: undefined as string | undefined }));
vi.mock('playwright', async (original) => {
  const vrai = await original<typeof Playwright>();
  return { ...vrai, chromium: { launch: (o: object) => vrai.chromium.launch({ ...o, ...(NAVIGATEUR.chemin ? { executablePath: NAVIGATEUR.chemin } : {}) }), executablePath: () => vrai.chromium.executablePath() } };
});
const { createContext, closeBrowser } = await import('../src/browser/launcher');

const REDIRECTIONS: Record<string, string> = { '/a': '/interdit/a', '/b': '/c', '/c': '/interdit/c', '/ok': '/ok2', '/ok2': '/fiche', '/boucle': '/boucle', '/img': '/interdit/img', '/js': '/interdit/js', '/cadre': '/interdit/cadre' };
const PAGES: Record<string, string> = {
  '/riche': '<img src="/img"><script src="/js"></script><iframe src="/cadre"></iframe>',
  '/clic': '<a href="/a">x</a>',
  '/formulaire': '<form method="post" action="/a"><button>x</button></form>',
  '/fenetre': '<a href="/ok" target="_blank">x</a>',
  '/relais': '<script>navigator.serviceWorker?.register("/sw.js").then(() => navigator.serviceWorker.ready).then(() => { document.title = "relais"; }, () => { document.title = "refus"; })</script>',
  '/precharge': '<link rel="prefetch" href="/interdit/lien"><link rel="prefetch" as="document" href="/fiche"><img src="/fin">',
  '/meta': '<meta http-equiv="refresh" content="0;url=/a">',
};

/** Deux sites = deux origines (deux ports) : le premier interdit `/interdit`, le second interdit tout sauf `/ouvert`. */
const demandes: string[] = [];
const sites: { serveur: Server; origine: string }[] = [];
async function demarrer(nom: string, robots: string): Promise<void> {
  const serveur = createServer((q, r) => {
    const url = q.url ?? '';
    demandes.push(nom + url);
    const vers = url.startsWith('/vers-autre') ? sites[1]!.origine + url.slice('/vers-autre'.length) : REDIRECTIONS[url];
    if (url === '/robots.txt') r.writeHead(200, { 'Content-Type': 'text/plain' }).end(robots);
    else if (url === '/sw.js') r.writeHead(200, { 'Content-Type': 'text/javascript' }).end('self.addEventListener("install", () => self.skipWaiting()); self.addEventListener("activate", (e) => e.waitUntil(self.clients.claim())); self.addEventListener("fetch", (e) => e.respondWith(fetch(e.request)));');
    else if (vers) r.writeHead(302, { Location: vers }).end();
    else r.writeHead(200, { 'Content-Type': 'text/html' }).end(`<p>${nom}${url}</p>${PAGES[url] ?? ''}`);
  });
  await new Promise<void>((ok) => serveur.listen(0, '127.0.0.1', ok));
  sites.push({ serveur, origine: `http://127.0.0.1:${(serveur.address() as AddressInfo).port}` });
}
const pages = (): string[] => demandes.filter((d) => !d.endsWith('/robots.txt') && !d.endsWith('/favicon.ico'));

NAVIGATEUR.chemin = [chromium.executablePath(), '/opt/pw-browsers/chromium'].find((c) => existsSync(c));

// La CI n'installe pas de navigateur : ces essais s'y sautent, les essais de `robot-honnete.test.ts` (faux navigateur) y tournent.
describe.skipIf(!NAVIGATEUR.chemin)('redirections dans un vrai navigateur', () => {
  beforeAll(async () => {
    await demarrer('un', 'User-agent: *\nDisallow: /interdit\n');
    await demarrer('deux', 'User-agent: *\nDisallow: /\nAllow: /ouvert\n');
  });
  afterAll(async () => {
    await closeBrowser();
    for (const s of sites) s.serveur.close();
  });
  beforeEach(() => void demandes.splice(0));

  const aller = async (chemin: string, ensuite?: (p: Playwright.Page) => Promise<unknown>) => {
    const ctx = await createContext({ blockResources: [] });
    try {
      const page = await ctx.newPage();
      const lue = await page.goto(sites[0]!.origine + chemin, { waitUntil: 'load', timeout: 5000 }).then((r) => r?.url().replace(sites[0]!.origine, '') ?? null, () => null);
      await ensuite?.(page);
      return lue;
    } finally {
      await ctx.close();
    }
  };

  it('page permise : suivie saut par saut, une seule demande chacune, bonne adresse finale', async () => {
    expect(await aller('/ok')).toBe('/fiche');
    expect(pages()).toEqual(['un/ok', 'un/ok2', 'un/fiche']);
  });

  it.each([
    ['même site', '/a', ['un/a']],
    ['au second saut', '/b', ['un/b', 'un/c']],
    ['autre site', '/vers-autre/x', ['un/vers-autre/x']],
  ])('arrivée interdite, %s : jamais demandée', async (_nom, chemin, attendues) => {
    expect(await aller(chemin)).toBeNull();
    expect(pages()).toEqual(attendues);
  });

  it('autre site, page permise : lue', async () => {
    expect(await aller('/vers-autre/ouvert')).toBe(`${sites[1]!.origine}/ouvert`);
    expect(pages()).toEqual(['un/vers-autre/ouvert', 'deux/ouvert']);
  });

  it('la même page passe d’un site à un autre : la garde reste posée', async () => {
    const ailleurs = sites[0]!.origine.replace('127.0.0.1', 'localhost');
    await aller('/fiche', async (p) => {
      expect((await p.goto(`${ailleurs}/ok`))?.url()).toBe(`${ailleurs}/fiche`);
      await expect(p.goto(`${ailleurs}/a`)).rejects.toThrow('ERR_ABORTED');
      await expect(p.goto(`${sites[0]!.origine}/a`)).rejects.toThrow('ERR_ABORTED');
    });
    expect(pages()).toEqual(['un/fiche', 'un/ok', 'un/ok2', 'un/fiche', 'un/a', 'un/a']);
  });

  it.each(['/interdit/direct', '/a'])('après une page refusée (%s), la page permise suivante est lue', async (refusee) => {
    await aller('/fiche', async (p) => {
      await expect(p.goto(sites[0]!.origine + refusee)).rejects.toThrow();
      expect((await p.goto(`${sites[0]!.origine}/ok`))?.status()).toBe(200);
    });
  });

  it('boucle : abandonnée', async () => expect(await aller('/boucle')).toBeNull());

  it.each([['lien', '/clic', 'a'], ['formulaire', '/formulaire', 'button']])('%s cliqué dans la page : même règle', async (_nom, chemin, cible) => {
    await aller(chemin, async (p) => {
      await p.click(cible, { noWaitAfter: true });
      await vi.waitFor(() => expect(pages()).toContain('un/a'));
      await p.waitForTimeout(300);
    });
    expect(pages()).toEqual([`un${chemin}`, 'un/a']);
  });

  it('renvoi écrit dans la page (meta refresh) : même règle', async () => {
    await aller('/meta', async (p) => {
      await vi.waitFor(() => expect(pages()).toContain('un/a'));
      await p.waitForTimeout(300);
    });
    expect(pages()).toEqual(['un/meta', 'un/a']);
  });

  it('service worker du site : il ne s’installe pas, les pages suivantes restent jugées', async () => {
    await aller('/relais', async (p) => {
      await p.waitForTimeout(500); // le temps de s'installer, s'il le pouvait
      for (const chemin of ['/interdit/direct', '/a']) await p.goto(sites[0]!.origine + chemin).catch(() => null);
      expect((await p.goto(`${sites[0]!.origine}/fiche`))?.status()).toBe(200);
    });
    expect(pages()).toEqual(['un/relais', 'un/a', 'un/fiche']);
  });

  it('préchargement écrit dans la page (rel=prefetch) : rien n’est préchargé', async () => {
    await aller('/precharge', async (p) => p.waitForTimeout(500));
    expect(pages()).toEqual(['un/precharge', 'un/fin']);
  });

  it('nouvelle fenêtre ouverte par la page : rien n’est demandé', async () => {
    await aller('/fenetre', async (p) => {
      await p.click('a');
      await p.waitForTimeout(400);
    });
    expect(pages()).toEqual(['un/fenetre']);
  });

  it('images, scripts et cadres d’une page permise : toujours non jugés (constat, pas une garantie)', async () => {
    await aller('/riche');
    expect(pages()).toEqual(expect.arrayContaining(['un/interdit/img', 'un/interdit/js', 'un/interdit/cadre']));
  });
});
