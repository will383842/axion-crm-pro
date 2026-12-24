/**
 * R3 — `text-slate-400` ne tient pas le contraste AA sur fond clair (2,63:1 pour 4,5:1 exigés). La console est
 * forcée en clair : cette classe n'y est plus permise, texte indicatif des champs compris. `dark:` reste libre.
 * Écrans d'envoi (`features/envoi`) : seules les icônes décoratives (`aria-hidden`) y gardent ce gris, et les
 * champs des écrans de conformité (oppositions), qui ont leur propre chantier.
 */
import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';

const SRC = join(process.cwd(), 'src');
/** Infobulle de la carte : texte clair sur fond SOMBRE. */
const SUR_FOND_SOMBRE = ['features/coverage/FranceCoverageMap.tsx'];
const CHAMPS_CONFORMITE = 'conformite/composants/commun.tsx';
const INTERDIT = /(?<![\w-]|dark:|dark:hover:)(?:placeholder:)?text-slate-(?:300|400)\b/;

describe('R3 — textes gris lisibles sur fond clair', () => {
  it('aucun texte gris clair hors des écrans d’envoi', () => {
    const fautifs = readdirSync(SRC, { recursive: true, encoding: 'utf8' })
      .map((f) => f.replaceAll('\\', '/'))
      .filter((f) => /\.tsx?$/.test(f) && !f.includes('.test.') && !f.startsWith('features/envoi/') && !SUR_FOND_SOMBRE.includes(f))
      .flatMap((f) => readFileSync(join(SRC, f), 'utf8').split('\n').flatMap((l, i) => (INTERDIT.test(l) ? [`${f}:${i + 1}`] : [])));
    expect(fautifs).toEqual([]);
  });

  it('écrans d’envoi : aucun texte ni texte indicatif en gris clair', () => {
    const fautifs = readdirSync(join(SRC, 'features/envoi'), { recursive: true, encoding: 'utf8' })
      .map((f) => f.replaceAll('\\', '/'))
      .filter((f) => /\.tsx?$/.test(f) && !f.includes('.test.') && f !== CHAMPS_CONFORMITE)
      .flatMap((f) => readFileSync(join(SRC, 'features/envoi', f), 'utf8').split('\n').flatMap((l, i) => (INTERDIT.test(l) && !l.includes('aria-hidden') ? [`${f}:${i + 1}`] : [])));
    expect(fautifs).toEqual([]);
  });
});
