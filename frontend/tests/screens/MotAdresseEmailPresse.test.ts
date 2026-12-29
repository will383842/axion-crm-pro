/** Les écrans de la presse disent « Adresse e-mail », jamais « Email ». */
/// <reference types="vite/client" />
import { describe, expect, it } from 'vitest';

const ecrans = import.meta.glob<string>('@/features/media/{MediaListPage,MediaDetailPage,JournalistsListPage,JournalistDetailPage}.tsx', { query: '?raw', import: 'default', eager: true });

describe('presse : le mot « Adresse e-mail »', () => {
  it('aucun titre ni libellé ne dit « Email »', () => {
    expect(Object.keys(ecrans)).toHaveLength(4);
    for (const [fichier, source] of Object.entries(ecrans)) {
      expect(source.match(/>Email\b[^<{]*<|"Email rédaction"/g), fichier).toBeNull();
    }
  });
});
