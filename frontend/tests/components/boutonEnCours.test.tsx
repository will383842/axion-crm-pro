import { describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen } from '@testing-library/react';
import { Button } from '@/components/ui/Button';

describe('Button en cours d’envoi', () => {
  it('reste désactivé même quand l’écran lui passe disabled={false}', () => {
    const geste = vi.fn();
    render(
      <Button loading disabled={false} onClick={geste}>
        Envoyer
      </Button>,
    );
    const bouton = screen.getByRole('button', { name: /Envoyer/ });
    expect(bouton).toBeDisabled();
    fireEvent.click(bouton);
    expect(geste).not.toHaveBeenCalled();
  });
});
