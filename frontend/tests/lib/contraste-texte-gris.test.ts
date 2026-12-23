/**
 * R3 — `text-slate-400` ne tient pas le contraste AA sur fond clair (2,63:1 pour 4,5:1 exigés). La console est
 * forcée en clair : cette classe n'y est plus permise, texte indicatif des champs compris. `dark:` reste libre.
 * Les écrans d'envoi (`features/envoi`) ont leurs propres chantiers : ils ne sont pas lus ici.
 */
import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';

const SRC = join(process.cwd(), 'src');
/** Infobulle de la carte : texte clair sur fond SOMBRE. */
const SUR_FOND_SOMBRE = ['features/coverage/FranceCoverageMap.tsx'];
const INTERDIT = /(?<![\w-]|dark:|dark:hover:)(?:placeholder:)?text-slate-(?:300|400)\b/;

describe('R3 — textes gris lisibles sur fond clair', () => {
  it('aucun texte gris clair hors des écrans d’envoi', () => {
    const fautifs = readdirSync(SRC, { recursive: true, encoding: 'utf8' })
      .map((f) => f.replaceAll('\\', '/'))
      .filter((f) => /\.tsx?$/.test(f) && !f.includes('.test.') && !f.startsWith('features/envoi/') && !SUR_FOND_SOMBRE.includes(f))
      .flatMap((f) => readFileSync(join(SRC, f), 'utf8').split('\n').flatMap((l, i) => (INTERDIT.test(l) ? [`${f}:${i + 1}`] : [])));
    expect(fautifs).toEqual([]);
  });
});
