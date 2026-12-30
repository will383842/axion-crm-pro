/** Dans un texte affiché, la marque s’écrit « Axion-IA.com » (la raison sociale « AXION IA SAS » reste telle quelle). */
import { describe, it, expect } from 'vitest';
import { readdirSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';

const SRC = path.resolve(__dirname, '../../src');
const fichiers = (d: string): string[] =>
  readdirSync(d).flatMap((n) => {
    const p = path.join(d, n);
    return statSync(p).isDirectory() ? fichiers(p) : /\.(tsx?|json)$/.test(n) ? [p] : [];
  });
/** Commentaires, raison sociale et valeur technique reçue du serveur (traduite à l’écran). */
const sansHorsEcran = (s: string) =>
  s.replace(/\/\*[\s\S]*?\*\/|(?<![:'"\\])\/\/.*$/gm, '').replaceAll('AXION IA SAS', '').replaceAll("'LLM Router — Classification Axion-IA':", '');

describe('nom de la marque', () => {
  it('aucun « Axion IA » ni « Axion-IA » seul dans un texte', () => {
    const fautifs = fichiers(SRC)
      .filter((f) => /Axion[ -]IA(?!\.com)/.test(sansHorsEcran(readFileSync(f, 'utf8'))))
      .map((f) => path.relative(SRC, f));
    expect(fautifs).toEqual([]);
  });
});
