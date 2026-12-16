/**
 * V1-31 — le faux serveur de la démo répond à `GET /companies/pays` (sinon `/companies/:id`
 * l'intercepte en 404 et le filtre Pays ne propose que « Tous pays »).
 */
import { describe, expect, it } from 'vitest';
import { handlers } from '@/demo/handlers/crm/entreprises.handlers';
import { permissionsDe } from '@/features/origines/droits';

describe('démo : pays présents', () => {
  it('GET /companies/pays est déclaré AVANT /companies/:id', () => {
    const chemins = handlers.map((h) => (h.info as { path?: string }).path ?? '');
    const pays = chemins.findIndex((c) => c.endsWith('/companies/pays'));
    const parId = chemins.findIndex((c) => c.endsWith('/companies/:id'));
    expect(pays).toBeGreaterThan(-1);
    expect(pays).toBeLessThan(parId);
  });

  it('propose au moins FR et RO', async () => {
    const { server } = await import('../msw/server');
    server.use(...handlers);
    const reponse = await fetch(new URL('/api/v1/companies/pays', window.location.origin));
    expect(reponse.status).toBe(200);
    const codes = ((await reponse.json()) as { data: { code: string }[] }).data.map((p) => p.code);
    expect(codes).toEqual(expect.arrayContaining(['FR', 'RO']));
  });
});

describe('droits sur les vues enregistrées', () => {
  it('sans liste explicite, les rôles donnent companies.update / companies.delete comme le semeur', () => {
    expect(permissionsDe({ roles: ['owner'] }).has('companies.delete')).toBe(true);
    expect(permissionsDe({ roles: ['admin'] }).has('companies.delete')).toBe(true);
    expect(permissionsDe({ roles: ['operator'] }).has('companies.update')).toBe(true);
    expect(permissionsDe({ roles: ['operator'] }).has('companies.delete')).toBe(false);
    expect(permissionsDe({ roles: ['viewer'] }).has('companies.update')).toBe(false);
  });
});
