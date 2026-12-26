import { chromium, type Browser, type BrowserContext, type Page, type Request } from 'playwright';
import pino from 'pino';
import { userAgent } from '../config/agent';
import { jugeRobots } from '../utils/robots';

const log = pino({ name: 'browser-launcher' });

// `| undefined` explicite : avec `exactOptionalPropertyTypes`, les appelants
// passent des valeurs issues de la config (`string | undefined`) — sans cette
// annotation, chaque appel de `createContext` ne compile pas.
export interface LaunchOpts {
  proxyUrl?: string | undefined;
  locale?: string | undefined;
  timezone?: string | undefined;
  blockResources?: ('image' | 'media' | 'font' | 'stylesheet')[] | undefined;
}

let _browser: Browser | null = null;

export async function getBrowser(): Promise<Browser> {
  if (_browser && _browser.isConnected()) return _browser;
  _browser = await chromium.launch({
    headless: true,
    args: [
      '--no-sandbox',
      '--disable-setuid-sandbox',
      '--disable-features=IsolateOrigins,site-per-process',
    ],
  });
  return _browser;
}

/**
 * `ctx.route` ne voit que la PREMIÈRE adresse d'une redirection : l'arrivée partait sans être jugée (constaté dans un vrai Chromium). Ici,
 * Chromium met en pause chaque document juste avant de le demander, redirections comprises, et ne repart que si robots.txt le permet.
 * Refus = « Aborted » : tout autre motif affiche une page d'erreur, qui interrompt et fait perdre la page suivante.
 * Seule la page elle-même est jugée : ni les cadres, ni (comme `ctx.route`) les images, scripts et styles.
 */
async function jugerChaqueSaut(ctx: BrowserContext, page: Page, permis: (url: string) => Promise<boolean>): Promise<void> {
  const cdp = await ctx.newCDPSession(page);
  // Tout document qui n'est pas un cadre CONNU est jugé : au doute, robots.txt décide.
  const cadres = new Set<string>();
  cdp.on('Page.frameAttached', (e) => void cadres.add(e.frameId));
  cdp.on('Fetch.requestPaused', (e) => {
    void (async () => {
      if (!cadres.has(e.frameId) && !(await permis(e.request.url))) {
        log.info({ hote: new URL(e.request.url).hostname }, 'Page refusée par robots.txt : non visitée');
        await cdp.send('Fetch.failRequest', { requestId: e.requestId, errorReason: 'Aborted' });
      } else await cdp.send('Fetch.continueRequest', { requestId: e.requestId });
    })().catch(() => undefined); // page fermée entre-temps : la demande reste en pause, elle ne part pas
  });
  await cdp.send('Page.enable');
  await cdp.send('Fetch.enable', { patterns: [{ urlPattern: '*', resourceType: 'Document', requestStage: 'Request' }] });
}

/** La page dont cette demande est la navigation principale ; `null` : une fenêtre que le site vient d'ouvrir ; `undefined` : autre demande. */
function pageDemandee(req: Request): Page | null | undefined {
  if (!req.isNavigationRequest()) return undefined;
  try {
    return req.frame().parentFrame() === null ? req.frame().page() : undefined;
  } catch {
    return null; // Playwright ne connaît pas encore cette fenêtre
  }
}

export async function createContext(opts: LaunchOpts = {}): Promise<BrowserContext> {
  const browser = await getBrowser();
  const ctx = await browser.newContext({
    // Propriété OMISE quand il n'y a pas de proxy (au lieu de `proxy: undefined`) :
    // même comportement Playwright, mais compatible `exactOptionalPropertyTypes`.
    ...(opts.proxyUrl ? { proxy: { server: opts.proxyUrl } } : {}),
    // V1-17 : le vrai nom du robot, non remplaçable par un travail ; aucun masquage de l'automatisation.
    userAgent: userAgent(),
    locale: opts.locale ?? 'fr-FR',
    timezoneId: opts.timezone ?? 'Europe/Paris',
    viewport: { width: 1366, height: 768 },
    ignoreHTTPSErrors: true,
    // Un service worker relaie les demandes du site hors de `ctx.route` et de la garde de saut : une page interdite partait.
    serviceWorkers: 'block',
  });

  const blockTypes = new Set(opts.blockResources ?? ['image', 'media', 'font']);
  const permis = jugeRobots(async (url) => {
    const r = await ctx.request.get(url, { maxRedirects: 0, timeout: 10_000 });
    return { statut: r.status(), corps: await r.text(), vers: r.headers()['location'] };
  });
  // Une page n'est rendue qu'une fois sa garde posée ; une fenêtre ouverte par un site n'en a pas : elle ne demande rien.
  const gardees = new WeakSet<Page>();
  const nouvellePage = ctx.newPage.bind(ctx);
  ctx.newPage = async () => {
    const page = await nouvellePage();
    await jugerChaqueSaut(ctx, page, permis);
    gardees.add(page);
    return page;
  };
  await ctx.route('**/*', async (route) => {
    const req = route.request();
    if (blockTypes.has(req.resourceType() as never)) return route.abort();
    // Préchargement (`rel=prefetch`) : une page demandée d'avance, sans être jugée. Nous n'en avons pas l'usage.
    if (/prefetch/.test(`${req.headers()['sec-purpose'] ?? ''} ${req.headers()['purpose'] ?? ''}`)) return route.abort();
    // V1-17 : une page que robots.txt refuse n'est jamais demandée (la page principale ; pas ses ressources).
    const page = pageDemandee(req);
    if (page !== undefined && !(page !== null && gardees.has(page) && (await permis(req.url())))) {
      log.info({ hote: new URL(req.url()).hostname }, 'Page refusée par robots.txt : non visitée');
      return route.abort('aborted');
    }
    return route.continue();
  });

  return ctx;
}

export async function closeBrowser(): Promise<void> {
  if (_browser && _browser.isConnected()) {
    await _browser.close();
    _browser = null;
    log.info('Browser closed');
  }
}

// PAS de gestionnaire de signal ici. Il y en avait un, et il fermait le
// navigateur IMMÉDIATEMENT à la réception du signal — c'est-à-dire SOUS le job
// en cours, qui mourait sur un « Target page closed » sans que son résultat
// parte jamais au CRM. Pire : poser un écouteur supprime la terminaison par
// défaut de Node, donc le processus survivait et continuait à tirer des jobs
// jusqu'au SIGKILL.
//
// La fermeture est désormais pilotée par `scrapers/base.ts`, qui attend la fin
// du job en cours AVANT d'appeler `closeBrowser()`. Ne pas réintroduire
// d'écouteur ici : les deux se courent l'un l'autre, et celui de ce fichier
// gagne (il est enregistré à l'import, donc en premier).
