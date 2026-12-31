/** Les étiquettes de collecte s'affichent en mots simples ; leur identifiant ne change pas. */
import { describe, expect, it } from 'vitest';
import { estDeCollecte, nomEtiquette } from '../../src/lib/etiquettes';
import { tagLabel } from '../../src/features/crm-console/types';

const PREFIXE = 'src:scraping-';

describe('nomEtiquette', () => {
  it.each([
    ['direction-finder', 'Direction finder (LLM sur pages publiques)'],
    ['mentions-legales', 'Mentions légales (waterfall PHP)'],
    ['google-maps', 'Google Maps (browser)'],
    ['pages-jaunes', 'Pages Jaunes (browser)'],
    ['google-search', 'Google Search (browser)'],
    ['social-light', 'Réseaux sociaux (light)'],
    ['website', 'Site web de l’entreprise (mentions légales)'],
  ])('%s : sans mot technique', (code, source) => {
    const affiche = nomEtiquette(PREFIXE + code, `Collecte — ${source}`);
    expect(affiche).toMatch(/^Collecte — /);
    expect(affiche).not.toMatch(/LLM|waterfall|PHP|browser|light|finder/i);
  });

  it('garde le nom d’une autre étiquette, ou d’une source inconnue', () => {
    expect(nomEtiquette('departement-07', 'Département 07')).toBe('Département 07');
    expect(nomEtiquette(`${PREFIXE}inconnue`, 'Collecte — Nouvelle source')).toBe('Collecte — Nouvelle source');
    expect(nomEtiquette(`${PREFIXE}constructor`, 'x')).toBe('x');
  });

  it('sert aussi aux pastilles des listes de contacts', () => {
    expect(tagLabel(`${PREFIXE}direction-finder`)).toBe('Collecte — Recherche des dirigeants');
  });

  it('reconnaît une étiquette de collecte', () => {
    expect(estDeCollecte(`${PREFIXE}insee`)).toBe(true);
    expect(estDeCollecte('departement-07')).toBe(false);
  });
});
