/** D6 : l'écran « Moteurs d'IA » dit quels réglages sont communs à tous les espaces, et pourquoi ils sont en lecture seule. */
import { describe, expect, it } from 'vitest';
import { screen } from '@testing-library/react';
import { LlmRouterPage } from '@/features/llm/LlmRouterPage';
import { getJson } from '../msw/handlers';
import { renderScreen } from '../helpers/renderScreen';

const reglage = (slug: string, commun: boolean) => ({
  id: slug.length, slug, commun, primary_provider: 'mistral', model: 'zz', fallback_chain: [], prompt_version: 1, cost_cap_eur: 5, enabled: true,
});
const monter = (data: object[], meta?: object) => renderScreen(<LlmRouterPage />, { handlers: [getJson('/llm/use-cases', { data, ...(meta ? { meta } : {}) })] });

describe('Réglages d’IA communs', () => {
  it('lecture seule : dit pourquoi, et marque les lignes communes', async () => {
    await monter([reglage('zz_commun', true), reglage('zz_mien', false)], { communs_modifiables: false });
    expect(await screen.findByRole('note')).toHaveTextContent(/communs à tous les espaces.*lecture seule.*seul le propriétaire de l’espace principal peut les modifier/i);
    expect(screen.getByRole('row', { name: /zz_commun/ })).toHaveTextContent('Commun à tous les espaces');
    expect(screen.getByRole('row', { name: /zz_mien/ })).not.toHaveTextContent('Commun');
  });

  it('propriétaire de l’espace principal : dit la portée d’un changement, pas un refus', async () => {
    await monter([reglage('zz_commun', true)], { communs_modifiables: true });
    const note = await screen.findByRole('note');
    expect(note).toHaveTextContent(/un changement vaut pour tous les espaces/i);
    expect(note).not.toHaveTextContent(/lecture seule/i);
  });

  it('aucun réglage commun, ou un serveur qui n’en dit rien : aucune note', async () => {
    await monter([{ ...reglage('zz_mien', false), commun: undefined }]);
    expect(await screen.findByText('zz_mien')).toBeVisible();
    expect(screen.queryByRole('note')).toBeNull();
  });
});
