/** Gabarit des contacts : cases, barre de filtres et pastilles. Données inventées. */
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { Circle, Mail } from 'lucide-react';
import { useState } from 'react';
import { describe, expect, it } from 'vitest';

import { BarreFiltres } from '@/components/contacts/BarreFiltres';
import { Cases } from '@/components/contacts/Cases';
import { Pastilles } from '@/components/contacts/Pastilles';
import type { Case, Filtre, Filtres } from '@/components/contacts/types';
import { renderScreen } from '../helpers/renderScreen';
import { getJson } from '../msw/handlers';

const CASES: Case[] = [
  { id: 'pretes', libelle: 'Prêtes', icone: Circle, pose: { statut: 'pret' }, nombre: 1200, calculeLe: '2026-01-05T08:00:00Z' },
  { id: 'attente', libelle: 'En attente', icone: Circle, pose: { statut: 'attente' }, nombre: null },
  { id: 'toutes', libelle: 'Toutes', icone: Circle, pose: {}, nombre: 0 },
];
const NEUTRE: Filtres = { statut: '', secteur: '', email: '', nom: '', taille: '', note: '' };
const EN_LIGNE: Filtre[] = [
  { cle: 'secteur', libelle: 'Secteur', genre: 'choix', options: [{ value: '', label: 'Tous' }, { value: 'bois', label: 'Bois', nombre: 3 }] },
  { cle: 'taille', libelle: 'Taille cachée', genre: 'texte', visible: false },
];
const groupe = (titre: string, libelle: string, plus: Partial<Filtre> = {}): { titre: string; filtres: Filtre[] } => ({ titre, filtres: [{ cle: 'note', libelle, genre: 'texte', ...plus }] });
const GROUPES = [groupe('Le premier', 'Note A'), groupe('Le deuxième', 'Courriel sûr', { coordonnee: true }), groupe('Le troisième', 'Note C')];
const PRESENCES = [{ cle: 'email', valeur: '1', libelle: 'E-mail', icone: Mail, coordonnee: true as const }];

let etat: Filtres;
function Essai({ depart }: { depart: Filtres }) {
  const [valeurs, setValeurs] = useState({ ...NEUTRE, ...depart });
  etat = valeurs;
  const filtrer = (v: Filtres) => { setValeurs((a) => ({ ...a, ...v })); };
  return (
    <>
      <Cases cases={CASES} clesCase={['statut']} etat={valeurs} neutre={NEUTRE} filtrer={filtrer} />
      <BarreFiltres recherche={{ cle: 'nom', label: 'Recherche', placeholder: 'Nom' }} enLigne={EN_LIGNE} presences={PRESENCES} groupes={GROUPES} etat={valeurs} filtrer={filtrer} neutre={NEUTRE} />
      <Pastilles filtres={[...EN_LIGNE, ...GROUPES.flatMap((g) => g.filtres)]} presences={PRESENCES} cases={CASES} clesCase={['statut']} etat={valeurs} neutre={NEUTRE} filtrer={filtrer} />
    </>
  );
}
const monter = (depart: Filtres = {}, droits?: string[]) =>
  renderScreen(<Essai depart={depart} />, droits ? { handlers: [getJson('/auth/me', { permissions: droits })] } : {});
const cases = () => within(screen.getByRole('group', { name: 'Choisir un ensemble' }));

describe('Cases', () => {
  it('une seule case active, nombre inconnu en « … », jamais 0', async () => {
    await monter({ statut: 'pret' });
    expect(cases().getByRole('button', { name: /Prêtes/ })).toHaveAttribute('aria-pressed', 'true');
    expect(cases().getByRole('button', { name: /Toutes/ })).toHaveAttribute('aria-pressed', 'false');
    expect(cases().getByRole('button', { name: /En attente/ })).toHaveTextContent('…');
    expect(cases().getByRole('button', { name: /En attente/ })).not.toHaveTextContent('0');
    expect(cases().getByRole('button', { name: /Prêtes/ })).toHaveTextContent(/1\s200/);
    expect(cases().getByRole('button', { name: /Prêtes/ })).toHaveTextContent('nombre calculé le 05/01/2026');
  });

  it('choisir une case pose ses filtres et vide les autres clés ; au clavier aussi', async () => {
    await monter({ statut: 'pret', secteur: 'bois' });
    cases().getByRole('button', { name: /Toutes/ }).focus();
    await userEvent.keyboard('{Enter}');
    expect(etat).toMatchObject({ statut: '', secteur: 'bois' });
  });

  it('aucune case active quand l’adresse combine autrement', async () => {
    await monter({ statut: 'inconnu-au-bataillon' });
    expect(cases().queryByRole('button', { pressed: true })).toBeNull();
  });
});

describe('BarreFiltres et Pastilles', () => {
  it('deux groupes d’abord, puis les autres ; un filtre invisible n’est pas rendu', async () => {
    await monter();
    expect(screen.queryByText('Taille cachée')).toBeNull();
    const plus = screen.getByRole('button', { name: /Plus de filtres/ });
    expect(plus).toHaveAttribute('aria-expanded', 'false');
    await userEvent.click(plus);
    expect(screen.getByRole('group', { name: 'Le deuxième' })).toBeVisible();
    expect(screen.queryByRole('group', { name: 'Le troisième' })).toBeNull();
    await userEvent.click(screen.getByRole('button', { name: 'Montrer les autres filtres' }));
    expect(screen.getByRole('group', { name: 'Le troisième' })).toBeVisible();
  });

  it('« Il doit avoir » s’active et se retire', async () => {
    await monter();
    const bouton = within(screen.getByRole('group', { name: 'Il doit avoir' })).getByRole('button', { name: 'E-mail' });
    await userEvent.click(bouton);
    expect(etat['email']).toBe('1');
    expect(bouton).toHaveAttribute('aria-pressed', 'true');
    await userEvent.click(bouton);
    expect(etat['email']).toBe('');
  });

  it('sans le droit de voir les coordonnées, leurs filtres sont retirés', async () => {
    await monter({}, ['companies.view']);
    await userEvent.click(screen.getByRole('button', { name: /Plus de filtres/ }));
    await screen.findByRole('group', { name: 'Le troisième' });
    expect(screen.queryByRole('group', { name: 'Il doit avoir' })).toBeNull();
    expect(screen.queryByText('Courriel sûr')).toBeNull();
  });

  it('une pastille par filtre choisi, pas pour la case ; tout enlever garde la case', async () => {
    await monter({ statut: 'pret', secteur: 'bois', nom: 'exemple' });
    expect(screen.queryByRole('button', { name: /Enlever le filtre Prêtes/ })).toBeNull();
    expect(screen.getByRole('button', { name: 'Enlever le filtre Secteur : Bois' })).toBeVisible();
    await userEvent.click(screen.getByRole('button', { name: 'Enlever tous les filtres' }));
    expect(etat).toMatchObject({ statut: 'pret', secteur: '', nom: '' });
  });
});
