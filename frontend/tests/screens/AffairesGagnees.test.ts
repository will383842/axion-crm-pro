/** « Gagnées ce trimestre » compte sur le jour du gain (`gagnee_le`), pas sur la signature prévue. */
import { describe, expect, it } from 'vitest';

import { resumer } from '@/features/crm/affaires/calculs';
import type { Affaire } from '@/features/crm/affaires/etapes';
import * as disponible from '@/features/crm/taches/disponible';

const affaire = (plus: Partial<Affaire>): Affaire => ({
  id: '1', entreprise: 'Exemple', entreprise_id: 1, montant: 100, etape: 'gagne', chance: 100, signature_prevue: null, raison_perte: null, ...plus,
});
const gagnees = (a: Affaire) => resumer([a], '2027-02-10').gagneesTrimestre;

describe('Gagnées ce trimestre', () => {
  it('compte une affaire gagnée aujourd’hui sans date prévue', () => {
    expect(gagnees(affaire({ gagnee_le: '2027-02-10' }))).toBe(1);
  });

  it('ne compte pas une affaire gagnée le trimestre passé, même à signature prévue ce trimestre', () => {
    expect(gagnees(affaire({ gagnee_le: '2026-12-31', signature_prevue: '2027-01-15' }))).toBe(0);
  });

  it('ne compte ni une affaire sans date de gain, ni une affaire qui n’est pas gagnée', () => {
    expect(gagnees(affaire({ signature_prevue: '2027-01-15' }))).toBe(0);
    expect(gagnees(affaire({ etape: 'devis', gagnee_le: '2027-01-15' }))).toBe(0);
  });
});

it('F6 : « en préparation » n’est plus proposé pour les affaires', () => {
  expect(Object.keys(disponible).sort()).toEqual(['affairesDisponibles', 'tachesDisponibles']);
});
