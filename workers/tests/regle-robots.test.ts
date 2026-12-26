import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it, vi } from 'vitest';
import { executerTravail } from '../src/collecte/executeur';

/** Les MÊMES cas que `LectureVraiServeurTest` (backend) : les deux lecteurs jugent pareil. Le fichier est lu comme du texte UTF-8, comme en vrai. */
interface Cas { cas: string; robots?: string; robots_base64?: string; chemin: string; permis: boolean }
const CAS = JSON.parse(readFileSync(resolve(import.meta.dirname, '../../backend/tests/fixtures/robots-cas.json'), 'utf-8')) as Cas[];
const texte = (c: Cas): string => c.robots ?? Buffer.from(c.robots_base64 ?? '', 'base64').toString('utf-8');

describe('robots.txt bien compris : la page interdite n’est jamais demandée', () => {
  it('les cas partagés sont bien lus', () => expect(CAS.length).toBeGreaterThanOrEqual(40));

  it.each(CAS.map((c) => [c.cas, c] as const))('%s', async (_nom, c) => {
    const lire = vi.fn(async (url: string) => ({ statut: 200, corps: url.endsWith('/robots.txt') ? texte(c) : 'page' }));
    const r = await executerTravail({ id: 'x', systeme: 's', site_id: null, domaine: 'exemple.test' }, [c.chemin], { ssrf: async () => ({ ok: true }), lire, attendre: async () => undefined });
    expect(r.compteurs).toMatchObject(c.permis ? { pages: 1, refus_robots: 0 } : { pages: 0, refus_robots: 1 });
    expect(lire).toHaveBeenCalledTimes(c.permis ? 2 : 1);
  });

  it('robots.txt partiel (206) : rien n’est lu', async () => {
    const lire = vi.fn(async () => ({ statut: 206, corps: 'User-agent: *' }));
    const r = await executerTravail({ id: 'x', systeme: 's', site_id: null, domaine: 'exemple.test' }, ['/a'], { ssrf: async () => ({ ok: true }), lire, attendre: async () => undefined });
    expect(r).toEqual({ issue: 'echec', compteurs: { robots_indisponible: 1 } });
    expect(lire).toHaveBeenCalledTimes(1);
  });
});
