import { describe, it, expect, vi } from 'vitest';
import { createHmac } from 'node:crypto';
import { signerRequete, robotsAutorise, crawlDelay, executerTravail, type Travail } from '../src/collecte/executeur';

const SECRET = 'secret-fictif';

describe('signature collecte/v1', () => {
  it('signe « ts.METHODE chemin.nonce.corps » en HMAC-SHA256 hex', () => {
    const h = signerRequete(SECRET, '/api/internal/collecte/v1/tirer', '{"a":1}', 1700000000, '11111111-1111-4111-8111-111111111111');
    const attendu = createHmac('sha256', SECRET)
      .update('1700000000.POST /api/internal/collecte/v1/tirer.11111111-1111-4111-8111-111111111111.{"a":1}')
      .digest('hex');
    expect(h['X-Collecte-Signature']).toBe(attendu);
    expect(h['X-Collecte-Timestamp']).toBe('1700000000');
  });
  it('refuse un secret vide', () => {
    expect(() => signerRequete('', '/x', '{}', 1, 'n')).toThrow();
  });
});

describe('robots.txt', () => {
  const txt = 'User-agent: *\nDisallow: /prive\nAllow: /prive/ok\nCrawl-delay: 7\n';
  it('la règle la plus longue gagne', () => {
    expect(robotsAutorise(txt, '/prive/secret')).toBe(false);
    expect(robotsAutorise(txt, '/prive/ok/page')).toBe(true);
    expect(robotsAutorise(txt, '/public')).toBe(true);
  });
  it('lit le Crawl-delay', () => {
    expect(crawlDelay(txt)).toBe(7000);
    expect(crawlDelay('User-agent: *\nDisallow:')).toBe(0);
  });
  it('un robots.txt vide autorise', () => {
    expect(robotsAutorise('', '/x')).toBe(true);
  });
});

const travail: Travail = { id: 'id-1', systeme: 'sites_entreprises', site_id: null, domaine: 'exemple.test' };

function deps(plus: Record<string, unknown> = {}) {
  return {
    ssrf: vi.fn(async () => ({ ok: true })),
    lire: vi.fn(async (url: string) => (url.endsWith('/robots.txt') ? { statut: 200, corps: 'User-agent: *\nDisallow: /interdit' } : { statut: 200, corps: '<html></html>' })),
    attendre: vi.fn(async () => undefined),
    ...plus,
  };
}

describe('exécution d’un travail', () => {
  it('refuse sans lire quoi que ce soit si l’anti-SSRF refuse', async () => {
    const d = deps({ ssrf: vi.fn(async () => ({ ok: false, reason: 'deny_cidr:10.0.0.1' })) });
    const r = await executerTravail(travail, ['/'], d);
    expect(r.issue).toBe('echec');
    expect(d.lire).not.toHaveBeenCalled();
  });
  it('ne lit pas une page interdite par robots.txt', async () => {
    const d = deps();
    const r = await executerTravail(travail, ['/interdit', '/'], d);
    expect(r.compteurs['pages']).toBe(1);
    expect(r.compteurs['refus_robots']).toBe(1);
    expect(d.lire).not.toHaveBeenCalledWith('https://exemple.test/interdit');
  });
  it('limite le rythme : attend au moins 3 s entre deux lectures', async () => {
    const d = deps();
    await executerTravail(travail, ['/a', '/b'], d);
    expect(d.attendre).toHaveBeenCalled();
    for (const [ms] of d.attendre.mock.calls as unknown as number[][]) expect(ms).toBeGreaterThanOrEqual(3000);
  });
  it('s’arrête au plafond de pages', async () => {
    const d = deps();
    const r = await executerTravail(travail, ['/a', '/b', '/c'], d, { plafondPages: 2 });
    expect(r.compteurs['pages']).toBe(2);
  });
  it('refuse un domaine qui n’est pas un nom d’hôte public (adresse IP, port, chemin)', async () => {
    for (const domaine of ['10.0.0.1', 'localhost', 'a.test:8080', 'a.test/x']) {
      const d = deps();
      const r = await executerTravail({ ...travail, domaine }, ['/'], d);
      expect(r.issue).toBe('echec');
      expect(d.lire).not.toHaveBeenCalled();
    }
  });
});
