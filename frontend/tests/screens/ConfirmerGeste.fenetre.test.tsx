/** La fenêtre des collectes est celle du reste du CRM : un second clic, avant que le bouton soit grisé, ne refait rien. */
import { describe, it, expect, vi } from 'vitest';
import { fireEvent, render, screen } from '@testing-library/react';

import { ConfirmerGeste } from '@/features/collectes/ConfirmerGeste';

describe('confirmation d’un geste sur une collecte', () => {
  it('deux clics de suite ne confirment qu’une fois', () => {
    const confirmer = vi.fn();
    render(<ConfirmerGeste geste="lancer" ouverte enCours={false} horsLigne={false} onConfirmer={confirmer} onFermer={vi.fn()} />);

    const bouton = screen.getByRole('button', { name: 'Lancer la collecte' });
    fireEvent.click(bouton);
    fireEvent.click(bouton);

    expect(confirmer).toHaveBeenCalledTimes(1);
  });
});
