/** Une campagne « Programmée » attend son heure : elle porte l’horloge, pas le « i » d’information. */
import { describe, it, expect } from 'vitest';
import { render } from '@testing-library/react';
import { StatusPill } from '@/components/ui/StatusPill';
import { STATUT_FORME, STATUT_TON } from '@/features/envoi/campagnes/composants/libelles';

describe('état « Programmée »', () => {
  it('dessine l’horloge et garde sa couleur', () => {
    const { container } = render(<StatusPill tone={STATUT_TON.programmee} forme={STATUT_FORME.programmee}>Programmée</StatusPill>);
    expect(container.querySelector('svg.lucide-clock')).not.toBeNull();
    expect(container.querySelector('svg.lucide-info')).toBeNull();
    expect(STATUT_TON.programmee).toBe('info');
  });
});
