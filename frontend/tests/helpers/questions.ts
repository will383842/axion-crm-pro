/**
 * Ces essais répondent « OK, abandonner » à toute question : sans ce compte, une question de trop passerait inaperçue.
 * `attendues` : nom de l'essai → nombre de questions de saisie en cours ; absent : aucune.
 */
import { afterEach, beforeEach, expect, vi, type Mock } from 'vitest';

import { ABANDONNER } from '@/components/ui/useAvantDePerdre';

export function ouiEtCompter(attendues: Record<string, number>): void {
  beforeEach(() => { vi.spyOn(window, 'confirm').mockReturnValue(true).mockClear(); });
  afterEach(({ task }) => {
    const posees = (window.confirm as Mock).mock.calls.filter(([texte]) => texte === ABANDONNER);
    expect(posees, 'questions de saisie en cours').toHaveLength(attendues[task.name] ?? 0);
  });
}
