/** ENV-UI — compteurs du repli sur l'adresse générale : lecture seule, français simple, états vide / éteint / indisponible. */
import { describe, expect, it } from 'vitest';
import { render, screen } from '@testing-library/react';

import { CompteursRepli, type RepliCompteurs } from './CompteursRepli';

const REPLI: RepliCompteurs = { actif: true, inscrits: 4, envoyes: 3, reponses: 1, ecartes_plafond: 2, plafond_jour: 3 };

describe('CompteursRepli', () => {
  it('affiche les chiffres avec des mots simples', () => {
    render(<CompteursRepli repli={REPLI} />);
    expect(screen.getByRole('region', { name: /adresse générale/i })).toBeInTheDocument();
    expect(screen.getByTestId('repli-inscrits')).toHaveTextContent('4');
    expect(screen.getByTestId('repli-envoyes')).toHaveTextContent('3');
    expect(screen.getByTestId('repli-reponses')).toHaveTextContent('1');
    expect(screen.getByTestId('repli-ecartes')).toHaveTextContent('2');
    expect(screen.getByText(/3 par jour au plus/i)).toBeInTheDocument();
  });

  it('accorde le singulier', () => {
    render(<CompteursRepli repli={{ ...REPLI, inscrits: 1, ecartes_plafond: 1 }} />);
    expect(screen.getByTestId('repli-ecartes')).toHaveTextContent(/1\s*écartée/);
  });

  it('état vide : aucun repli, dit clairement que ce n’est pas une panne', () => {
    render(<CompteursRepli repli={{ ...REPLI, inscrits: 0, envoyes: 0, reponses: 0, ecartes_plafond: 0 }} />);
    expect(screen.getByText(/aucun message de repli/i)).toBeInTheDocument();
    expect(screen.queryByTestId('repli-inscrits')).not.toBeInTheDocument();
  });

  it('repli éteint : le dit', () => {
    render(<CompteursRepli repli={{ ...REPLI, actif: false }} />);
    expect(screen.getByText(/repli est éteint/i)).toBeInTheDocument();
  });

  it('états d’erreur : compteurs absents (information) ou illisibles (alerte)', () => {
    const { rerender } = render(<CompteursRepli repli={undefined} />);
    expect(screen.getByRole('status')).toHaveTextContent(/pas disponibles/i);
    rerender(<CompteursRepli repli={{ ...REPLI, inscrits: -1 }} />);
    expect(screen.getByRole('alert')).toBeInTheDocument();
  });

  it('lecture seule : aucun bouton', () => {
    render(<CompteursRepli repli={REPLI} />);
    expect(screen.queryByRole('button')).not.toBeInTheDocument();
    expect(screen.queryByRole('link')).not.toBeInTheDocument();
  });
});
