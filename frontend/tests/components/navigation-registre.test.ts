/**
 * V1-28 — le menu est LU D'UN REGISTRE (section, libellé, adresse, drapeau, ordre).
 * Rien n'est figé : une nouvelle fonction = une ligne de plus dans une section existante.
 * Aucune entrée « Roumanie » : l'ancienne adresse redirige vers le filtre Pays.
 */
import { describe, expect, it } from 'vitest';

import { DRAPEAUX_FERMES, SECTIONS_REGISTRE, ENTREES_REGISTRE, construireMenu } from '@/components/layout/navigationRegistre';

const OUVERT = { ...DRAPEAUX_FERMES, console_v2: true, vivier: true };
const chemins = (m: ReturnType<typeof construireMenu>) => m.flatMap((s) => s.items.map((i) => i.to));

describe('V1-28 — le registre du menu', () => {
  it('les sections de la maquette M-A, dans cet ordre, Administration technique en dernier et repliée', () => {
    const menu = construireMenu({ ...OUVERT, envoi: true });
    expect(menu.map((s) => s.title)).toEqual([
      'Accueil', 'À traiter', 'Ma base', 'Collecte', 'Ciblage', 'Presse', 'Réseaux', 'Envoi',
      'Réglages et conformité', 'Administration technique',
    ]);
    expect(menu.at(-1)).toMatchObject({ id: 'technique', repliee: true });
  });

  it('« Apporteurs (réseau) » est CACHÉE tant que le drapeau est fermé, et visible une fois ouvert', () => {
    expect(DRAPEAUX_FERMES.apporteurs_reseau).toBe(false);
    const ferme = construireMenu(OUVERT).flatMap((s) => s.items.map((i) => i.label));
    expect(ferme).not.toContain('Apporteurs (réseau)');
    const maBase = construireMenu({ ...OUVERT, apporteurs_reseau: true }).find((s) => s.id === 'ma-base');
    expect(maBase?.items.map((i) => i.label)).toContain('Apporteurs (réseau)');
  });

  it('la section Envoi (turquoise) n’existe que si l’espace Envoi est visible', () => {
    expect(construireMenu(OUVERT).some((s) => s.id === 'envoi')).toBe(false);
    const envoi = construireMenu({ ...OUVERT, envoi: true }).find((s) => s.id === 'envoi');
    expect(envoi?.produit).toBe('envoi');
    expect(envoi?.items.map((i) => i.to)).toEqual(['/envoi/campagnes', '/envoi/reponses', '/envoi/domaines']);
  });

  it('aucune entrée « Roumanie » nulle part, même drapeaux ouverts', () => {
    const tout = Object.fromEntries(Object.keys(DRAPEAUX_FERMES).map((k) => [k, true])) as unknown as typeof DRAPEAUX_FERMES;
    const textes = construireMenu(tout).flatMap((s) => s.items.map((i) => `${i.label} ${i.to}`)).join(' ');
    expect(textes.toLowerCase()).not.toContain('roumanie');
  });

  it('une nouvelle fonction = une ligne de registre, sans toucher au reste', () => {
    const neuve = { section: 'ciblage', to: '/segments', label: 'Segments', ordre: 0, icone: 'segments' };
    const menu = construireMenu(OUVERT, SECTIONS_REGISTRE, [...ENTREES_REGISTRE, neuve]);
    expect(menu.find((s) => s.id === 'ciblage')?.items[0]?.to).toBe('/segments');
  });

  it('une entrée qui vise une section inconnue n’apparaît pas (pas de section fantôme)', () => {
    const orpheline = { section: 'inconnue', to: '/x', label: 'X', ordre: 1, icone: 'x' };
    const menu = construireMenu(OUVERT, SECTIONS_REGISTRE, [orpheline]);
    expect(chemins(menu)).toEqual([]);
  });

  it('une section sans aucune entrée visible disparaît du menu', () => {
    expect(construireMenu(DRAPEAUX_FERMES).some((s) => s.id === 'envoi')).toBe(false);
  });

  it('chaque adresse du menu est unique', () => {
    const liste = chemins(construireMenu({ ...OUVERT, envoi: true, linkedin: true, owner: true }));
    expect(new Set(liste).size).toBe(liste.length);
  });
});

describe('V1-28 — configuration partielle du serveur', () => {
  it('une configuration sans « universes » (console fermée, API réduite) ne fait pas tomber le menu', async () => {
    const { sectionsDeNavigation } = await import('@/components/layout/Sidebar');
    const partielle = { console_v2: false } as unknown as Parameters<typeof sectionsDeNavigation>[0];
    expect(() => sectionsDeNavigation(partielle)).not.toThrow();
    expect(sectionsDeNavigation(partielle).some((s) => s.items.some((i) => i.to === '/console/vivier'))).toBe(false);
  });
});
