import { describe, it, expect, vi } from 'vitest';
import { createHmac } from 'node:crypto';
import { signerRequete, robotsAutorise, crawlDelay, executerTravail, boucle, type Travail } from '../src/collecte/executeur';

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
  it('gère les jokers * et $', () => {
    const t = 'User-agent: *\nDisallow: /*.pdf$\nDisallow: /a*/prive\nAllow: /\n';
    expect(robotsAutorise(t, '/doc/x.pdf')).toBe(false);
    expect(robotsAutorise(t, '/doc/x.pdf?v=1')).toBe(true);
    expect(robotsAutorise(t, '/abc/prive')).toBe(false);
    expect(robotsAutorise(t, '/b/prive')).toBe(true);
  });
  it('plusieurs lignes User-agent successives forment un seul groupe', () => {
    const t = 'User-agent: bot\nUser-agent: *\nDisallow: /x\nCrawl-delay: 5\n\nUser-agent: autre\nDisallow: /y\n';
    expect(robotsAutorise(t, '/x')).toBe(false);
    expect(robotsAutorise(t, '/y')).toBe(true);
    expect(crawlDelay(t)).toBe(5000);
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

describe('robots.txt : disponibilité et délai', () => {
  const robots = (r: { statut: number; corps: string } | Error) =>
    deps({ lire: vi.fn(async (url: string) => { if (url.endsWith('/robots.txt')) { if (r instanceof Error) throw r; return r; } return { statut: 200, corps: '' }; }) });
  it('échoue en robots_indisponible sur 5xx, erreur réseau ou autre statut', async () => {
    for (const r of [{ statut: 500, corps: '' }, { statut: 503, corps: '' }, { statut: 302, corps: '' }, new Error('réseau')]) {
      const d = robots(r);
      const res = await executerTravail(travail, ['/'], d);
      expect(res).toEqual({ issue: 'echec', compteurs: { robots_indisponible: 1 } });
      expect(d.lire).toHaveBeenCalledTimes(1);
    }
  });
  it('tout est permis seulement pour 404 et 410', async () => {
    for (const statut of [404, 410]) {
      const res = await executerTravail(travail, ['/'], robots({ statut, corps: '' }));
      expect(res.issue).toBe('reussi');
      expect(res.compteurs['pages']).toBe(1);
    }
  });
  it('plafonne le Crawl-delay à 60 s : au-delà, échec robots_delai', async () => {
    const d = robots({ statut: 200, corps: 'User-agent: *\nCrawl-delay: 61' });
    expect(await executerTravail(travail, ['/'], d)).toEqual({ issue: 'echec', compteurs: { robots_delai: 1 } });
    const ok = await executerTravail(travail, ['/a', '/b'], robots({ statut: 200, corps: 'User-agent: *\nCrawl-delay: 60' }));
    expect(ok.issue).toBe('reussi');
  });
});

describe('contrat de lire', () => {
  it('l’IP validée par l’anti-SSRF est épinglée : lire la reçoit', async () => {
    const d = deps({ ssrf: vi.fn(async () => ({ ok: true, ip: '203.0.113.7' })) });
    await executerTravail(travail, ['/a'], d);
    for (const [, opts] of d.lire.mock.calls as unknown as [string, { ip?: string }][]) expect(opts).toEqual({ ip: '203.0.113.7' });
  });
  it('aucune redirection n’est suivie : un 3xx n’entraîne aucune autre lecture et compte comme erreur', async () => {
    const d = deps({ lire: vi.fn(async (url: string) => (url.endsWith('/robots.txt') ? { statut: 404, corps: '' } : { statut: 302, corps: '' })) });
    const r = await executerTravail(travail, ['/a'], d);
    expect(d.lire).toHaveBeenCalledTimes(2);
    expect(r.compteurs['erreurs']).toBe(1);
  });
});

describe('boucle : lecture non branchée', () => {
  const env = { COLLECTE_EXECUTEUR_ACTIF: 'true', COLLECTE_CRM_URL: 'http://crm.exemple.test', COLLECTE_HMAC_SECRET: 'secret-fictif' };
  it('n’appelle JAMAIS tirer (ni resultat) tant que la lecture n’est pas branchée', async () => {
    const f = vi.fn();
    vi.stubGlobal('fetch', f);
    await boucle(env);
    expect(f).not.toHaveBeenCalled();
    vi.unstubAllGlobals();
  });
  it('avec une lecture injectée : tire, exécute puis renvoie le résultat', async () => {
    const f = vi.fn(async (url: string) => new Response(JSON.stringify(url.endsWith('/tirer') ? { travail } : { ok: true }), { status: 200 }));
    vi.stubGlobal('fetch', f);
    await boucle(env, deps({ lire: vi.fn(async () => ({ statut: 404, corps: '' })) }));
    expect(f.mock.calls.map((c) => String(c[0]).split('/').pop())).toEqual(['tirer', 'resultat']);
    vi.unstubAllGlobals();
  });
});

describe('page en erreur', () => {
  it('une exception de lecture sur une page est comptée dans erreurs et les pages suivantes sont lues', async () => {
    const d = deps({
      lire: vi.fn(async (url: string) => {
        if (url.endsWith('/robots.txt')) return { statut: 404, corps: '' };
        if (url.endsWith('/a')) throw new Error('réseau');
        return { statut: 200, corps: '' };
      }),
    });
    const r = await executerTravail(travail, ['/a', '/b'], d);
    expect(r.issue).toBe('reussi');
    expect(r.compteurs['erreurs']).toBe(1);
    expect(r.compteurs['pages']).toBe(1);
  });
});
