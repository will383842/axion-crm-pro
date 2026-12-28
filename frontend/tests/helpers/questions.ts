/**
 * Ces essais répondent « OK, abandonner » à toute question : sans ce compte, une question de trop passerait inaperçue.
 * `attendues` : nom de l'essai → nombre de questions de saisie en cours ; absent : aucune.
 */
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, expect, vi, type Mock } from 'vitest';

import { ABANDONNER } from '@/components/ui/useAvantDePerdre';

export function ouiEtCompter(attendues: Record<string, number>): void {
  beforeEach(() => { vi.spyOn(window, 'confirm').mockReturnValue(true).mockClear(); });
  afterEach(({ task }) => {
    const posees = (window.confirm as Mock).mock.calls.filter(([texte]) => texte === ABANDONNER);
    expect(posees, 'questions de saisie en cours').toHaveLength(attendues[task.name] ?? 0);
  });
}

/** Répond dans la fenêtre de confirmation du CRM (`Confirmation`) : clique ce bouton, et rend le texte de la fenêtre. */
export async function repondreDansLaFenetre(bouton: string): Promise<string> {
  const fenetre = await screen.findByRole('dialog');
  const texte = fenetre.textContent ?? '';
  await userEvent.click(within(fenetre).getByRole('button', { name: bouton }));
  return texte;
}
