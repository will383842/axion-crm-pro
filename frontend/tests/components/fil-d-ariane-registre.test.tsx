/**
 * V1-29 — le fil d'Ariane dit le mot du registre du menu (V1-28) : « Un libellé = un mot partout ».
 * Vérifié mécaniquement sur CHAQUE entrée du registre, pas sur quelques exemples.
 */
import { describe, expect, it } from 'vitest';
import { libelleDeChemin } from '@/components/layout/AutoBreadcrumbs';
import { ENTREES_REGISTRE } from '@/components/layout/navigationRegistre';

describe('V1-29 — fil d’Ariane et registre', () => {
  it('le libellé de chaque adresse du registre est celui du menu', () => {
    // « Apporteurs » : écran à venir (V2), drapeau fermé, sans route — voir ECRANS_A_VENIR de navigation-registre.test.ts.
    const ecarts = ENTREES_REGISTRE.filter((e) => e.to !== '/apporteurs').flatMap((e) => (libelleDeChemin(e.to) === e.label ? [] : [`${e.to} : menu « ${e.label} », fil « ${libelleDeChemin(e.to)} »`]));
    expect(ecarts).toEqual([]);
  });
});
