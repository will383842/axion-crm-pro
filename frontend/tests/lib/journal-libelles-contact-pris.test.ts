import { describe, expect, it } from 'vitest';
import { nomAction, nomRessource } from '@/features/crm-console/journal/libelles';

describe('journal : le geste « contact pris »', () => {
  it('nomme ses deux actions', () => {
    expect(nomAction('contacts.pris')).toBe('Contact pris noté');
    expect(nomAction('contacts.pris_annule')).toBe('Contact pris annulé');
  });

  it('nomme chaque fiche concernée', () => {
    expect(['company', 'media', 'journalist', 'event', 'candidate'].map(nomRessource)).toEqual([
      'Entreprise', 'Média', 'Journaliste', 'Événement', 'Candidat',
    ]);
  });
});
