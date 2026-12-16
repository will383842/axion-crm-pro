/** V1-30 — un écran ouvert seul garde son h1 ; dans un onglet, son titre passe en h2. */
import { describe, expect, it } from 'vitest';
import { render, screen } from '@testing-library/react';
import { PageHeader, TitreDansOngletContext } from '@/components/ui';

describe('PageHeader — niveau du titre', () => {
  it('seul : h1', () => {
    render(<PageHeader title="Doublons à vérifier" />);
    expect(screen.getByRole('heading', { level: 1, name: 'Doublons à vérifier' })).toBeInTheDocument();
  });
  it('dans un onglet : h2', () => {
    render(<TitreDansOngletContext.Provider value><PageHeader title="Doublons à vérifier" /></TitreDansOngletContext.Provider>);
    expect(screen.getByRole('heading', { level: 2, name: 'Doublons à vérifier' })).toBeInTheDocument();
    expect(screen.queryByRole('heading', { level: 1 })).toBeNull();
  });
});
