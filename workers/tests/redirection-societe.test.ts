import { createServer, type Server } from 'node:http';
import type { AddressInfo } from 'node:net';
import { afterAll, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

/** societe.com, joué par de vrais serveurs locaux : le robots.txt de l'arrivée est jugé AVANT chaque redirection. Aucun réseau. */
vi.mock('../src/utils/ssrf-guard', () => ({
  ensureSsrf: async (u: string) => {
    if (u.includes('169.254.')) throw new Error('ssrf');
  },
}));
const { HttpSourceScraper } = await import('../src/scrapers/http-source');

/** Deux sites = deux origines (deux ports) : le premier interdit `/interdit`, le second interdit tout sauf `/ouvert`. */
const demandes: string[] = [];
const sites: { serveur: Server; origine: string }[] = [];
let depart = '';
let vers: Record<string, string> = {};
async function demarrer(nom: string, robots: string): Promise<void> {
  const serveur = createServer((q, r) => {
    const url = q.url ?? '';
    demandes.push(nom + url);
    if (url === '/robots.txt') r.writeHead(200, { 'Content-Type': 'text/plain' }).end(robots);
    else if (vers[url]) r.writeHead(302, { Location: vers[url] }).end();
    else r.writeHead(200, { 'Content-Type': 'text/html' }).end(`page ${nom}${url}`);
  });
  await new Promise<void>((ok) => serveur.listen(0, '127.0.0.1', ok));
  sites.push({ serveur, origine: `http://127.0.0.1:${(serveur.address() as AddressInfo).port}` });
}

const lire = (source: 'societe-com' | 'mesri' = 'societe-com') =>
  new HttpSourceScraper(source).scrape({ run_id: 'r', source, target_url: null, context: { siren: '000000000' } });

describe('page de societe.com : redirections', () => {
  beforeAll(async () => {
    await demarrer('un', 'User-agent: *\nDisallow: /interdit\n');
    await demarrer('deux', 'User-agent: *\nDisallow: /\nAllow: /ouvert\n');
    vi.spyOn(HttpSourceScraper.prototype as unknown as { buildUrl: () => string }, 'buildUrl').mockImplementation(() => sites[0]!.origine + depart);
  });
  afterAll(() => {
    vi.restoreAllMocks();
    for (const s of sites) s.serveur.close();
  });
  beforeEach(() => {
    demandes.splice(0);
    depart = '/a';
  });

  it('arrivée permise : suivie saut par saut, robots.txt de chaque site lu une fois', async () => {
    vers = { '/a': '/b', '/b': `${sites[1]!.origine}/ouvert` };
    expect(await lire()).toMatchObject({ status: 'success', payload: { raw: 'page deux/ouvert' } });
    expect(demandes).toEqual(['un/robots.txt', 'un/a', 'un/b', 'deux/robots.txt', 'deux/ouvert']);
  });

  it.each([
    ['même site', () => ({ '/a': '/interdit/x' }), ['un/a']],
    ['au second saut', () => ({ '/a': '/b', '/b': '/interdit/x' }), ['un/a', 'un/b']],
    ['autre site', () => ({ '/a': `${sites[1]!.origine}/x` }), ['un/a']],
  ])('arrivée interdite, %s : jamais demandée', async (_nom, regles, pages) => {
    vers = regles();
    expect(await lire()).toMatchObject({ status: 'failed', error: 'robots_interdit' });
    expect(demandes.filter((d) => !d.endsWith('/robots.txt'))).toEqual(pages);
  });

  it('arrivée interne, illisible ou en boucle : échec, rien d’autre n’est demandé', async () => {
    for (const [cible, pages, motif] of [['http://169.254.169.254/x', 1, 'ssrf'], ['http://', 1, 'Invalid URL'], ['/a', 6, 'trop_de_redirections']] as const) {
      demandes.splice(0);
      vers = { '/a': cible };
      expect(await lire()).toMatchObject({ status: 'failed', error: motif });
      expect(demandes.filter((d) => d === 'un/a')).toHaveLength(pages);
    }
  });

  it('une API n’est pas un site : ni robots.txt, ni changement', async () => {
    vers = { '/a': '/interdit/x' };
    expect(await lire('mesri')).toMatchObject({ status: 'success', payload: { raw: 'page un/interdit/x' } });
    expect(demandes).toEqual(['un/a', 'un/interdit/x']);
  });
});
