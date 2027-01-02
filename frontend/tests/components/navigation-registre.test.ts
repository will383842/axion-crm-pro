/**
 * V1-28 — le menu est LU D'UN REGISTRE (section, libellé, adresse, drapeau, ordre).
 * Rien n'est figé : une nouvelle fonction = une ligne de plus dans une section existante.
 * Aucune entrée « Roumanie » : l'ancienne adresse redirige vers le filtre Pays.
 */
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it } from 'vitest';

import { ICONES, entreeActive } from '@/components/layout/navigationSections';
import { DRAPEAUX_FERMES, SECTIONS_REGISTRE, ENTREES_REGISTRE, construireMenu } from '@/components/layout/navigationRegistre';

const OUVERT = { ...DRAPEAUX_FERMES, console_v2: true, vivier: true };
const chemins = (m: ReturnType<typeof construireMenu>) => m.flatMap((s) => s.items.map((i) => i.to));

describe('V1-28 — le registre du menu', () => {
  it('les sections du menu intermédiaire V1, dans cet ordre, Administration technique en dernier et repliée', () => {
    const menu = construireMenu({ ...OUVERT, envoi: true });
    expect(menu.map((s) => s.title)).toEqual([
      'Accueil', 'À traiter', 'Ma base', 'Presse et réseaux', 'Collecte', 'Ciblage',
      'Réglages et conformité', 'Administration technique',
    ]);
    expect(menu.at(-1)).toMatchObject({ id: 'technique', repliee: true });
  });

  it('« Apporteurs » (/apporteurs) est CACHÉE tant que le drapeau est fermé, et visible une fois ouvert', () => {
    expect(DRAPEAUX_FERMES.apporteurs_reseau).toBe(false);
    const ferme = construireMenu(OUVERT).flatMap((s) => s.items.map((i) => i.label));
    expect(ferme).not.toContain('Apporteurs');
    const maBase = construireMenu({ ...OUVERT, apporteurs_reseau: true }).find((s) => s.id === 'ma-base');
    const apporteurs = maBase?.items.find((i) => i.label === 'Apporteurs');
    expect(apporteurs?.to).toBe('/apporteurs');
  });

  it('plus de section Envoi dans le menu du CRM, même Envoi visible : on y entre par le sélecteur de produit', () => {
    expect(construireMenu({ ...OUVERT, envoi: true }).some((s) => s.id === 'envoi')).toBe(false);
    expect(chemins(construireMenu({ ...OUVERT, envoi: true })).some((c) => c.startsWith('/envoi'))).toBe(false);
  });

  it('« Affaires » et « Mes tâches » portent le drapeau console_v2 (leurs écrans vivent dans le groupe crm-console)', () => {
    const accueil = (d: typeof OUVERT) => construireMenu(d).find((s) => s.id === 'accueil')?.items.map((i) => i.label);
    expect(accueil(OUVERT)).toEqual(['Accueil', 'Mes tâches', 'Affaires']);
    expect(accueil(DRAPEAUX_FERMES)).toEqual(['Accueil']);
  });

  it('les libellés renommés en français simple (menu intermédiaire), avec les adresses INCHANGÉES', () => {
    const menu = construireMenu({ ...OUVERT, linkedin: true, owner: true });
    const label = (to: string) => menu.flatMap((s) => s.items).find((i) => i.to === to)?.label;
    expect(label('/')).toBe('Accueil');
    expect(label('/collecte/passages')).toBe('Passages'); // V1-34 : ex-/scraper-runs (qui redirige)
    expect(label('/collectes')).toBe('Collectes d’entreprises');
    expect(label('/presse/envois')).toBe('Envois et retombées');
    expect(label('/audiences')).toBe('Segments');
    expect(label('/admin/observability')).toBe('État des serveurs du CRM');
    expect(label('/prospection-linkedin')).toBe('À contacter sur LinkedIn');
    const presse = menu.find((s) => s.id === 'presse');
    expect(presse?.title).toBe('Presse et réseaux');
    // Filet modifié : pourquoi — les Podcasts ont leur page et leur entrée (présentation validée).
    expect(presse?.items.map((i) => i.to)).toEqual(['/medias', '/podcasts', '/journalists', '/presse/envois', '/federations', '/evenements']);
  });

  it('une seule section repliée à l’arrivée : Administration technique (les autres sont lues ouvertes)', () => {
    const repliees = construireMenu({ ...OUVERT, owner: true, linkedin: true }).filter((s) => s.repliee === true);
    expect(repliees.map((s) => s.id)).toEqual(['technique']);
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
    const { sectionsDeNavigation } = await import('@/components/layout/navigationSections');
    const partielle = { console_v2: false } as unknown as Parameters<typeof sectionsDeNavigation>[0];
    expect(() => sectionsDeNavigation(partielle)).not.toThrow();
    expect(sectionsDeNavigation(partielle).some((s) => s.items.some((i) => i.to === '/console/vivier'))).toBe(false);
  });
});

/** Toutes les adresses déclarées dans `routeTree.tsx` (statiques et à paramètre), redirections comprises. */
function adressesDeLArbre(): Set<string> {
  const source = readFileSync(resolve(__dirname, '../../src/app/routeTree.tsx'), 'utf8');
  return new Set([...source.matchAll(/path:\s*'([^']+)'/g)].map((m) => m[1] as string));
}

/**
 * Entrées dont l'écran n'existe PAS encore : elles sont derrière un drapeau fermé par défaut, donc invisibles.
 * Quand l'écran arrive (V2), la route entre dans routeTree.tsx et cette liste doit s'ARRÊTER d'y figurer.
 */
const ECRANS_A_VENIR: Record<string, keyof typeof DRAPEAUX_FERMES> = {};

describe('V1-28 — chaque adresse du menu mène à un écran qui existe', () => {
  const arbre = adressesDeLArbre();

  it('le témoin de lecture voit bien l’arbre des routes', () => {
    expect(arbre.size).toBeGreaterThan(50);
    expect(arbre.has('/companies')).toBe(true);
  });

  it('chaque `to` du registre existe dans routeTree.tsx (ou est un écran à venir, caché par un drapeau fermé)', () => {
    const manquantes = ENTREES_REGISTRE.filter((e) => !arbre.has(e.to) && ECRANS_A_VENIR[e.to] === undefined).map((e) => e.to);
    expect(manquantes, 'Entrée de menu sans route : un clic mènerait à la page introuvable.').toEqual([]);
  });

  it('un écran à venir est bien caché par son drapeau, et sa route n’existe toujours pas (sinon retirer l’exception)', () => {
    for (const [to, drapeau] of Object.entries(ECRANS_A_VENIR)) {
      expect(arbre.has(to), `${to} existe maintenant : retirer l'exception ECRANS_A_VENIR`).toBe(false);
      expect(DRAPEAUX_FERMES[drapeau]).toBe(false);
      const entree = ENTREES_REGISTRE.find((e) => e.to === to);
      expect(entree?.drapeaux).toContain(drapeau);
    }
  });

  it('les anciennes adresses déjà redirigées le restent (aucune redirection supprimée)', () => {
    for (const ancienne of ['/international/roumanie', '/campaigns', '/campaigns/new', '/campaigns/$campaignId', '/analytics', '/crm']) {
      expect(arbre.has(ancienne), ancienne).toBe(true);
    }
  });
});

describe('V1-28 — une icône distincte par entrée', () => {
  it('chaque entrée a une clé d’icône connue, et deux entrées n’ont jamais la même icône', () => {
    const tout = Object.fromEntries(Object.keys(DRAPEAUX_FERMES).map((k) => [k, true])) as unknown as typeof DRAPEAUX_FERMES;
    // « Contacts » (ancien écran) n'est visible que console fermée : on teste les deux états, plus tous les drapeaux ouverts.
    for (const drapeaux of [tout, DRAPEAUX_FERMES]) {
      const entrees = construireMenu(drapeaux).flatMap((s) => s.items);
      const parIcone = new Map<unknown, string>();
      for (const e of entrees) {
        const icone = ICONES[e.icone];
        expect(icone, `Icône absente pour la clé « ${e.icone} » (${e.to})`).toBeDefined();
        const deja = parIcone.get(icone);
        expect(deja, `« ${e.label} » (${e.to}) a la même icône que ${deja ?? ''}`).toBeUndefined();
        parIcone.set(icone, `${e.label} (${e.to})`);
      }
    }
  });
});

describe('Collecte — droits et entrée active', () => {
  it('« Passages » exige companies.view (comme avant), pas scraping.run', () => {
    const e = ENTREES_REGISTRE.find((i) => i.to === '/collecte/passages');
    expect(e?.permission).toBe('companies.view');
  });

  it('« Vue d’ensemble » (/collecte) : correspondance exacte, éteinte sur /collecte/passages', () => {
    expect(entreeActive('/collecte', '/collecte')).toBe(true);
    expect(entreeActive('/collecte', '/collecte/passages')).toBe(false);
    expect(entreeActive('/collecte', '/collecte/systemes')).toBe(true);
    expect(entreeActive('/collecte', '/collecte/systemes/google_places')).toBe(true);
    expect(entreeActive('/collecte/passages', '/collecte/passages')).toBe(true);
    expect(entreeActive('/collectes', '/collectes/42')).toBe(true);
  });
});
