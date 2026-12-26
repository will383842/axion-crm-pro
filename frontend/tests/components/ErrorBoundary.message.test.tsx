/** Recette par l'écran (26/12), G4 : une phrase en français, jamais le message technique. */
import { describe, it, expect, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import { ErrorBoundary } from '@/components/ui/ErrorBoundary';

function Explose(): never {
  throw new Error("Cannot read properties of undefined (reading 'toLocaleString')");
}

describe('G4 — ErrorBoundary', () => {
  it('n’affiche pas le message technique, mais le transmet toujours au suivi', () => {
    const console_ = vi.spyOn(console, 'error').mockImplementation(() => {});
    render(
      <ErrorBoundary level="page">
        <Explose />
      </ErrorBoundary>,
    );
    const alerte = screen.getByRole('alert');
    expect(alerte).toHaveTextContent('Une erreur est survenue.');
    expect(alerte).toHaveTextContent('Cet écran n’a pas pu s’afficher.');
    expect(alerte).not.toHaveTextContent('toLocaleString');
    expect(console_).toHaveBeenCalledWith('ErrorBoundary caught', expect.any(Error), expect.anything());
    console_.mockRestore();
  });
});
