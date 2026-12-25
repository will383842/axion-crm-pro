import { chromium, type Browser, type BrowserContext } from 'playwright';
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
  });

  const blockTypes = new Set(opts.blockResources ?? ['image', 'media', 'font']);
  const permis = jugeRobots(async (url) => {
    const r = await ctx.request.get(url, { maxRedirects: 0, timeout: 10_000 });
    return { statut: r.status(), corps: await r.text(), vers: r.headers()['location'] };
  });
  await ctx.route('**/*', async (route) => {
    const req = route.request();
    if (blockTypes.has(req.resourceType() as never)) return route.abort();
    // V1-17 : une page que robots.txt refuse n'est jamais demandée (la page principale ; pas ses ressources).
    if (req.isNavigationRequest() && req.frame().parentFrame() === null && !(await permis(req.url()))) {
      log.info({ hote: new URL(req.url()).hostname }, 'Page refusée par robots.txt : non visitée');
      return route.abort('blockedbyclient');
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
