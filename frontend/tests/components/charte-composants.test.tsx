/**
 * Couleurs de la charte, composants communs, carte et graphiques.
 */
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { describe, expect, it } from 'vitest';
import { render } from '@testing-library/react';
import { Avatar } from '@/components/ui/Avatar';
import { SizeCategoryBadge } from '@/components/ui/SizeCategoryBadge';
import { StatusPill, type StatusTone } from '@/components/ui/StatusPill';
import { Tabs } from '@/components/ui/Tabs';
import { PastilleFeu } from '@/features/envoi/infrastructure/composants/Pastilles';
import { TableauDns } from '@/features/envoi/infrastructure/composants/BlocsDomaine';
import { STATUT_FORME, STATUT_TON } from '@/features/envoi/campagnes/composants/libelles';
import { CLASSEMENTS } from '@/features/envoi/reponses/composants/libelles';
import { COULEUR_VIDE, PALETTE } from '@/features/coverage/echelleCarte';

const SRC = path.resolve(__dirname, '../../src');
const source = (f: string) => readFileSync(path.join(SRC, f), 'utf8');

/** Contraste WCAG entre deux couleurs `#rrggbb`. */
function contraste(a: string, b: string): number {
  const lum = (hex: string) => {
    const [r, v, bl] = [1, 3, 5].map((i) => {
      const c = parseInt(hex.slice(i, i + 2), 16) / 255;
      return c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
    });
    return 0.2126 * r! + 0.7152 * v! + 0.0722 * bl!;
  };
  const [haut, bas] = [lum(a), lum(b)].sort((x, y) => y - x);
  return (haut! + 0.05) / (bas! + 0.05);
}

describe('chaque état a sa forme', () => {
  const FORMES: Array<[StatusTone, string]> = [
    ['success', 'lucide-check'],
    ['warning', 'lucide-triangle-alert'],
    ['danger', 'lucide-x'],
    ['info', 'lucide-info'],
    ['pending', 'lucide-clock'],
    ['running', 'lucide-refresh-cw'],
  ];

  it.each(FORMES)('%s porte son icône, cachée aux lecteurs d’écran, et garde son mot', (tone, classe) => {
    const { container } = render(<StatusPill tone={tone}>Mot</StatusPill>);
    const icone = container.querySelector('svg');
    expect(icone).toHaveClass(classe);
    expect(icone).toHaveAttribute('aria-hidden', 'true');
    expect(container.textContent).toBe('Mot');
  });

  it('le ton neutre garde son point rond', () => {
    const { container } = render(<StatusPill>Mot</StatusPill>);
    expect(container.querySelector('svg')).toBeNull();
    expect(container.querySelector('span span[aria-hidden]')).toHaveClass('rounded-full');
  });

  it('une catégorie (`forme="point"`) garde le point rond, même sur un ton d’état', () => {
    const { container } = render(<StatusPill tone="danger" forme="point">Mot</StatusPill>);
    expect(container.querySelector('svg')).toBeNull();
    expect(container.querySelector('span span[aria-hidden]')).toHaveClass('rounded-full', 'bg-rose-500');
  });

  it('les rôles et le type de relais sont des catégories', () => {
    for (const f of ['features/users/UsersPage.tsx', 'features/settings/ReglagesTechniques.tsx', 'features/llm/ProxyProvidersPage.tsx']) {
      expect(source(f)).toMatch(/<StatusPill[^\n]*(roleToneFor|TON_ROLE|TYPE_TONE)[^\n]*forme="point"/);
    }
  });

  it('`pulse` anime la forme', () => {
    const { container } = render(<StatusPill tone="running" pulse>Mot</StatusPill>);
    expect(container.querySelector('svg')).toHaveClass('axion-pulse-dot');
  });
});

describe('la forme dit la même chose que le mot', () => {
  it('une campagne « En cours » reste verte mais ne porte pas la coche de ce qui est fini', () => {
    const { container } = render(<StatusPill tone={STATUT_TON.en_cours} forme={STATUT_FORME.en_cours}>En cours</StatusPill>);
    expect(container.firstChild).toHaveClass('bg-emerald-50');
    expect(container.querySelector('svg')).toHaveClass('lucide-refresh-cw');
    for (const f of ['CampagneSuiviPage.tsx', 'composants/TableauCampagnes.tsx', '../infrastructure/DomainePage.tsx']) {
      expect(source(`features/envoi/campagnes/${f}`)).toContain('forme={STATUT_FORME[c.statut]}');
    }
  });

  it('« À faire » reste rouge mais ne porte pas la croix d’une erreur (cloche et alertes)', () => {
    for (const f of ['components/layout/NotificationsBell.tsx', 'features/envoi/conformite/AlertesEnvoiPage.tsx']) {
      expect(source(f)).toMatch(/a_faire: \{ libelle: 'À faire', ton: 'danger', forme: 'pending' \}/);
      expect(source(f)).toMatch(/<StatusPill tone=\{(\w+)\.ton\} forme=\{\1\.forme\}>/);
    }
  });

  it('« Question » et « Plus tard » n’ont pas la même forme', () => {
    const forme = (c: 'question' | 'pas_maintenant') =>
      render(<StatusPill tone={CLASSEMENTS[c].ton}>Mot</StatusPill>).container.querySelector('svg')?.getAttribute('class');
    expect(forme('question')).toContain('lucide-info');
    expect(forme('pas_maintenant')).toContain('lucide-clock');
  });
});

describe('une seule forme par pastille', () => {
  it.each(['vert', 'ambre', 'rouge', 'bleu', 'gris'] as const)('le feu « %s » ne porte que son signe', (etat) => {
    const { container } = render(<PastilleFeu etat={etat} />);
    expect(container.querySelectorAll('svg')).toHaveLength(1);
    expect(container.firstElementChild!.querySelector('.rounded-full')).toBeNull();
  });

  it('une ligne DNS qui apporte son icône n’en reçoit pas une seconde', () => {
    const { container } = render(<TableauDns dns={[{ role: 'spf', type: 'TXT', nom: 'a.example', valeur: 'v', etat: 'ok' }]} />);
    expect(container.querySelectorAll('svg')).toHaveLength(1);
  });
});

describe('avatars, onglets, pastille de grand groupe, menu', () => {
  it('la teinte d’un avatar reste entre la brique et l’olive', () => {
    for (const name of ['', 'Ada', 'Bruno Test', 'Zoé Exemple', 'Société Fictive', 'x', 'y z']) {
      const { container, unmount } = render(<Avatar name={name} />);
      const teintes = [...(container.firstElementChild!.getAttribute('style') ?? '').matchAll(/oklch\([\d.]+ [\d.]+ ([\d.]+)\)/g)];
      expect(teintes).toHaveLength(2);
      for (const t of teintes) {
        expect(Number(t[1])).toBeGreaterThanOrEqual(20);
        expect(Number(t[1])).toBeLessThan(140);
      }
      unmount();
    }
  });

  it('l’onglet souligné actif prend la couleur d’action', () => {
    const { getByRole, container } = render(<Tabs items={[{ id: 'a', label: 'A' }]} value="a" onChange={() => {}} />);
    expect(getByRole('tab')).toHaveClass('text-produit');
    expect(container.querySelector('button > span[aria-hidden]')).toHaveClass('bg-produit');
  });

  it('le grand groupe est un aplat foncé à texte blanc', () => {
    const { container } = render(<SizeCategoryBadge size="grand_groupe" />);
    expect(container.firstChild).toHaveClass('bg-slate-700', 'text-white');
  });

  it('l’entrée active du menu porte une barre corail à gauche', () => {
    const menu = source('components/layout/MenuDeuxNiveaux.tsx');
    expect(menu).toMatch(/before:w-\[3px\][^'"]*before:bg-brand-400/);
    expect(menu.match(/estActive \? cn\(BARRE_ACTIVE/g)).toHaveLength(2);
    // Barre étroite : le libellé va presque jusqu'au bord, la barre se place donc juste à l'extérieur.
    expect(menu).toContain("cn(BARRE_ACTIVE, 'before:-left-1 bg-sidebar-active");
  });
});

describe('carte et graphiques', () => {
  it('deux classes voisines de la carte se distinguent (1,5 au moins), du clair au foncé', () => {
    PALETTE.slice(1).forEach((c, i) => expect(contraste(PALETTE[i]!, c)).toBeGreaterThanOrEqual(1.5));
    expect(PALETTE).toEqual(['#f2cdb8', '#e39b78', '#cb6237', '#a03812', '#5f1f09']);
    expect(COULEUR_VIDE).toBe('#f0e9da');
  });

  it('plus aucune couleur froide écrite en dur dans la carte et les graphiques', () => {
    for (const f of [
      'features/coverage/FranceCoverageMap.tsx',
      'features/coverage/CoveragePage.tsx',
      'features/envoi/infrastructure/composants/GraphiqueJours.tsx',
    ]) {
      expect(source(f)).not.toMatch(/#0f172a|#94a3b8|#cbd5e1|#d97706|bg-gradient-to-br/);
    }
  });

  it('« Terminés » et les cases de la légende de la carte se détachent du blanc (3 au moins)', () => {
    const feuille = source('styles/index.css');
    const teinte = (nom: string) => new RegExp(`--color-${nom}: (#[0-9a-f]{6})`).exec(feuille)![1]!;
    expect(contraste(teinte('violet-400'), '#ffffff')).toBeGreaterThanOrEqual(3);
    expect(contraste(teinte('slate-300'), '#ffffff')).toBeGreaterThanOrEqual(3);
    expect(source('features/coverage/FranceCoverageMap.tsx')).toMatch(/h-3 w-6 shrink-0 rounded-md ring-1 ring-slate-300"/);
  });

  it('« Terminés » ne se confond pas avec « Oppositions », les alertes n’ont plus de repli turquoise', () => {
    expect(source('features/envoi/campagnes/CampagneSuiviPage.tsx')).toMatch(/'Terminés', classe: 'bg-violet-400'/);
    expect(source('features/envoi/reglages/ReglagesAlertesPage.tsx')).not.toContain('#0b7285');
  });
});
