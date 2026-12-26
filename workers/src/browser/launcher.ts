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

/**
 * Seul script posé dans les pages : il retire les `<script type="speculationrules">`, par lesquels un site fait demander d'avance une page
 * interdite, sans que `ctx.route` ni la garde de saut la voient. Il ne cache pas le robot et ne touche à rien d'autre.
 * En texte, pas en fonction : un outil de compilation pourrait y ajouter un appel que la page ne connaît pas.
 */
export const SANS_PRECHARGEMENT = `(() => {
  // Fonctions gardées dès le départ : la page peut remplacer les siennes.
  const garder = (f) => Function.prototype.call.bind(f);
  const chercher = garder(Element.prototype.querySelectorAll);
  const chercherRacine = garder(DocumentFragment.prototype.querySelectorAll);
  const lire = garder(Element.prototype.getAttribute);
  const retirer = garder(Element.prototype.remove);
  const attacher = garder(Element.prototype.attachShadow);
  const observer = garder(MutationObserver.prototype.observe);
  const connue = garder(WeakSet.prototype.has);
  const retenir = garder(WeakSet.prototype.add);
  const rogner = garder(String.prototype.trim);
  const minuscules = garder(String.prototype.toLowerCase);
  const suivies = new WeakSet();
  const surveiller = { childList: true, subtree: true, attributeFilter: Array.of('type'), attributeOldValue: true };
  const precharge = (type) => minuscules(rogner(type || '')) === 'speculationrules';
  const voir = (e, ancien) => {
    if (e.localName === 'script' && (precharge(lire(e, 'type')) || precharge(ancien))) retirer(e);
    else if (e.shadowRoot) suivre(e.shadowRoot, chercherRacine(e.shadowRoot, '*'));
  };
  const voirTous = (liste) => { for (let i = 0; i < liste.length; i++) voir(liste[i]); };
  // nodeType, pas instanceof : un élément créé par un autre cadre n'est pas un Element d'ici.
  const guetteur = new MutationObserver((changements) => {
    for (let i = 0; i < changements.length; i++) {
      const c = changements[i];
      if (c.target.nodeType === 1) voir(c.target, c.oldValue);
      for (let j = 0; j < c.addedNodes.length; j++) {
        const n = c.addedNodes[j];
        if (n.nodeType === 1) voir(n), voirTous(chercher(n, '*'));
      }
    }
  });
  const suivre = (racine, contenu) => {
    if (connue(suivies, racine)) return;
    retenir(suivies, racine);
    observer(guetteur, racine, surveiller);
    voirTous(contenu);
  };
  suivre(document, document.querySelectorAll('*'));
  Element.prototype.attachShadow = function attachShadow(options) {
    // La copie d'une racine fermée serait invisible d'ici : pas de copie.
    const racine = attacher(this, options?.mode === 'closed' ? { __proto__: options, clonable: false } : options);
    suivre(racine, chercherRacine(racine, '*'));
    return racine;
  };
})();`;

/** Ce que la garde sait d'une page depuis son dernier `goto`. */
interface Garde {
  /** Adresses permises qui ont mené, par redirection, à un refus. */
  detours: number;
  /** Une page a été refusée : si la page demandée par `goto` se chargeait encore, elle n'aura jamais son `load`, `goto` échoue aussitôt. */
  refus: () => void;
}
/** Au-delà, une page qui redemande en boucle une adresse menant à un refus ne demande plus rien, jusqu'au prochain `goto`. */
const DETOURS_MAX = 3;

function garderPage(page: Page): Garde {
  const garde: Garde = { detours: 0, refus: () => undefined };
  let etat: 'attente' | 'chargement' | 'chargee' = 'attente';
  page.on('framenavigated', (f) => {
    if (etat === 'attente' && f === page.mainFrame()) etat = 'chargement';
  });
  page.on('load', () => {
    if (etat === 'chargement') etat = 'chargee';
  });
  const aller = page.goto.bind(page);
  page.goto = async (url, options) => {
    // Une page qui insiste ferait perdre la suivante : on la quitte d'abord.
    if (garde.detours >= DETOURS_MAX) await aller('about:blank').catch(() => null);
    etat = 'attente';
    garde.detours = 0;
    const partie = new Promise<never>((_, echouer) => {
      garde.refus = () => {
        // `networkidle` : une telle page finit quand même par se calmer, et elle est lue.
        if (etat === 'chargement' && options?.waitUntil !== 'networkidle') echouer(new Error('page.goto: la page est partie vers une adresse refusée par robots.txt'));
      };
    });
    return Promise.race([aller(url, options), partie]);
  };
  return garde;
}

export async function getBrowser(): Promise<Browser> {
  if (_browser && _browser.isConnected()) return _browser;
  _browser = await chromium.launch({
    headless: true,
    args: [
      '--no-sandbox',
      '--disable-setuid-sandbox',
      '--disable-features=IsolateOrigins,site-per-process',
      // `NoStatePrefetchHoldback` : `<link rel=prerender>` ne demande plus rien. L'autre est posée par Playwright, que cette ligne remplace.
      '--enable-features=CDPScreenshotNewSurface,NoStatePrefetchHoldback',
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
async function jugerChaqueSaut(ctx: BrowserContext, page: Page, permis: (url: string) => Promise<boolean>, garde: Garde): Promise<void> {
  const cdp = await ctx.newCDPSession(page);
  // Tout document qui n'est pas un cadre CONNU est jugé : au doute, robots.txt décide.
  const cadres = new Set<string>();
  cdp.on('Page.frameAttached', (e) => void cadres.add(e.frameId));
  cdp.on('Fetch.requestPaused', (e) => {
    void (async () => {
      const { requestId, responseStatusCode: responseCode } = e;
      if (responseCode !== undefined || e.responseErrorReason !== undefined) {
        // La réponse, cadres compris : l'en-tête `Speculation-Rules` fait précharger comme la balise. Sans lui, rien n'est récrit.
        const responseHeaders = e.responseHeaders?.filter((h) => h.name.toLowerCase() !== 'speculation-rules') ?? [];
        const recrire = responseCode !== undefined && responseHeaders.length !== (e.responseHeaders?.length ?? 0);
        await cdp.send('Fetch.continueResponse', { requestId, ...(recrire ? { responseCode, responseHeaders } : {}) });
      } else if (!cadres.has(e.frameId) && !(await permis(e.request.url))) {
        log.info({ hote: new URL(e.request.url).hostname }, 'Page refusée par robots.txt : non visitée');
        await cdp.send('Fetch.failRequest', { requestId, errorReason: 'Aborted' });
        garde.detours++;
        garde.refus();
      } else await cdp.send('Fetch.continueRequest', { requestId });
    })().catch(() => undefined); // page fermée entre-temps : la demande reste en pause, elle ne part pas
  });
  await cdp.send('Page.enable');
  await cdp.send('Fetch.enable', { patterns: (['Request', 'Response'] as const).map((requestStage) => ({ urlPattern: '*', resourceType: 'Document' as const, requestStage })) });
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
  const gardes = new WeakMap<Page, Garde>();
  await ctx.addInitScript({ content: SANS_PRECHARGEMENT });
  const nouvellePage = ctx.newPage.bind(ctx);
  ctx.newPage = async () => {
    const page = await nouvellePage();
    const garde = garderPage(page);
    await jugerChaqueSaut(ctx, page, permis, garde);
    gardes.set(page, garde);
    return page;
  };
  await ctx.route('**/*', async (route) => {
    const req = route.request();
    if (blockTypes.has(req.resourceType() as never)) return route.abort();
    // Préchargement (`rel=prefetch`) : une page demandée d'avance, sans être jugée. Nous n'en avons pas l'usage.
    if (/prefetch/.test(`${req.headers()['sec-purpose'] ?? ''} ${req.headers()['purpose'] ?? ''}`)) return route.abort();
    // V1-17 : une page que robots.txt refuse n'est jamais demandée (la page principale ; pas ses ressources).
    const page = pageDemandee(req);
    const garde = page ? gardes.get(page) : undefined;
    if (page !== undefined && !(garde && garde.detours < DETOURS_MAX && (await permis(req.url())))) {
      log.info({ hote: new URL(req.url()).hostname }, 'Page refusée par robots.txt : non visitée');
      await route.abort('aborted');
      return garde?.refus();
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
