/**
 * Liste des médias : l'adresse d'un site s'écrit en entier, jamais coupée.
 */
import { describe, it, expect } from 'vitest';
import { render } from '@testing-library/react';
import { SiteMedia } from '@/features/media/MediaListPage';

const ADRESSE = 'www.une-adresse-de-journal-tres-longue.example/redaction';

describe('SiteMedia', () => {
  it.each([
    ['vérifié', { website: null, site_verifie: `https://${ADRESSE}` }],
    ['non vérifié', { website: `https://${ADRESSE}`, site_verifie: null }],
  ])('site %s : adresse entière', (_cas, media) => {
    const { container } = render(<SiteMedia media={media} />);
    expect(container.textContent).toContain(ADRESSE);
  });
});
