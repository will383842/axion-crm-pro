/** Un bouton en cours d'envoi reste inactif même si l'écran pose aussi `disabled={false}` (double clic). */
import { describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { Button } from '@/components/ui';

describe('Button en chargement', () => {
  it('ne repart pas au second clic quand disabled vaut false', async () => {
    const clic = vi.fn();
    render(<Button loading disabled={false} onClick={clic}>Enregistrer</Button>);
    await userEvent.click(screen.getByRole('button', { name: 'Enregistrer' }));
    expect(screen.getByRole('button')).toBeDisabled();
    expect(clic).not.toHaveBeenCalled();
  });

  it('reste actif sans chargement ni disabled', () => {
    render(<Button>Enregistrer</Button>);
    expect(screen.getByRole('button')).toBeEnabled();
  });
});
