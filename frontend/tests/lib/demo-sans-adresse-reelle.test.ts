/**
 * Démo — aucune adresse vers un vrai site de réseau social : les profils fictifs restent sur un domaine réservé `.test`.
 */
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';

function fichiers(dossier: string): string[] {
  return readdirSync(dossier).flatMap((nom) => {
    const chemin = join(dossier, nom);
    return statSync(chemin).isDirectory() ? fichiers(chemin) : [chemin];
  });
}

describe('démo — profils fictifs', () => {
  it('aucun fichier de src/demo ne vise linkedin.com', () => {
    const fautifs = fichiers(join(process.cwd(), 'src/demo')).filter((f) => /linkedin\.com/i.test(readFileSync(f, 'utf8')));
    expect(fautifs).toEqual([]);
  });
});
