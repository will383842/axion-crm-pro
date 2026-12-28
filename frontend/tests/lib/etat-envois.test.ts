import { describe, expect, it } from 'vitest';
import { MOT_DU_FEU, feuAffiche, type EtatEnvois } from '@/features/socle/EtatEnvois';

const etat = (plus: Partial<EtatEnvois>): EtatEnvois => ({ etat: 'actif', feu: 'gris', depuis: '2026-01-01T00:00:00Z', par: null, motif: null, ...plus });
const mot = (e: EtatEnvois | undefined): string => MOT_DU_FEU[feuAffiche(e)];

describe('le mot du feu des envois', () => {
  it('dit « éteints » quand l’envoi réel est éteint, « inconnus » seulement sans lecture', () => {
    expect(mot(etat({ envoi_reel: false }))).toBe('éteints');
    expect(mot(etat({ envoi_reel: true }))).toBe('non vérifiés');
    expect(mot(etat({ etat: 'arrete', feu: 'rouge', envoi_reel: false }))).toBe('arrêtés');
    expect(mot(undefined)).toBe('inconnus');
  });
});
