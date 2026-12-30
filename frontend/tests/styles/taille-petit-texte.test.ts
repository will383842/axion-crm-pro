/**
 * Pastilles et tableaux se lisent : 13 px au moins. Le cran `text-xs` de la feuille vaut donc 13 px
 * (les écrans gardent leur classe), et aucune taille écrite à la main ne repasse dessous.
 */
import { describe, it, expect } from 'vitest';
import { readdirSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';

const SRC = path.resolve(__dirname, '../../src');
const fichiers = (d: string): string[] =>
  readdirSync(d).flatMap((n) => {
    const p = path.join(d, n);
    return statSync(p).isDirectory() ? fichiers(p) : /\.(tsx?|css)$/.test(n) ? [p] : [];
  });

describe('taille du petit texte', () => {
  it('le cran `text-xs` vaut 13 px', () => {
    const feuille = readFileSync(path.join(SRC, 'styles/index.css'), 'utf8');
    expect(feuille).toMatch(/--text-xs: 0\.8125rem;/);
    expect(feuille).toMatch(/--text-xs--line-height: calc\(1\.125 \/ 0\.8125\);/);
  });

  it('aucune taille de 12 px écrite à la main', () => {
    const douze = /text-\[(12px|0\.75(rem|em))\]|font-?[sS]ize:\s*['"]?(12(px)?\b|0\.75r?em)/;
    expect(fichiers(SRC).filter((f) => douze.test(readFileSync(f, 'utf8'))).map((f) => path.relative(SRC, f))).toEqual([]);
  });
});
