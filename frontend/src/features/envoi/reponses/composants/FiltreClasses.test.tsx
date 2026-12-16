/** ENV-REPONSES — filtre par classe de l'écran des réponses : décomptes, choix, retour à « Toutes ». */
import { describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { FiltreClasses } from './FiltreClasses';

describe('FiltreClasses', () => {
  it('affiche le décompte de chaque classe présente et appelle le choix', async () => {
    const onChoisir = vi.fn();
    render(<FiltreClasses parClassement={{ absence: 2, refus: 1 }} choisie="" onChoisir={onChoisir} />);
    expect(screen.getByRole('button', { name: 'Toutes (3)' })).toHaveAttribute('aria-pressed', 'true');
    expect(screen.queryByRole('button', { name: /STOP/ })).toBeNull();
    await userEvent.click(screen.getByRole('button', { name: 'Absent (2)' }));
    expect(onChoisir).toHaveBeenCalledWith('absence');
  });

  it('garde la classe choisie visible même à zéro, et « Toutes » la libère', async () => {
    const onChoisir = vi.fn();
    render(<FiltreClasses parClassement={{ refus: 1 }} choisie="stop" onChoisir={onChoisir} />);
    expect(screen.getByRole('button', { name: 'STOP (0)' })).toHaveAttribute('aria-pressed', 'true');
    await userEvent.click(screen.getByRole('button', { name: 'Toutes (1)' }));
    expect(onChoisir).toHaveBeenCalledWith('');
  });

  it('ne montre rien sans décompte', () => {
    const { container } = render(<FiltreClasses parClassement={undefined} choisie="" onChoisir={() => undefined} />);
    expect(container).toBeEmptyDOMElement();
  });
});
