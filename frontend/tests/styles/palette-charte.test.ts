/**
 * La palette de la charte, lue dans `src/styles/index.css` comme un texte (jsdom n'applique pas Tailwind) :
 * valeurs attendues, contrastes WCAG recalculés, aucune teinte d'origine de Tailwind employée dans `src/`.
 */
import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';

const SRC = join(process.cwd(), 'src');
const css = readFileSync(join(SRC, 'styles/index.css'), 'utf8');
const theme = /@theme\s*\{([\s\S]*?)\n\}/.exec(css)?.[1] ?? '';
const CRANS = [50, 100, 200, 300, 400, 500, 600, 700, 800, 900, 950];

const ARDOISE = 'faf8f3 f0e9da e6dcc4 988c7b 7a6a5c 5a4f44 524b41 524b41 1a1815 1a1815 14100e';
const BRIQUE = 'f5e3d8 f5e3d8 eab79c eb8560 eb8560 b23f16 b23f16 8c3010 8c3010 2a2520 14100e';
const VERT = 'eef7f1 d9ecdf b8dcc5 6fbf8c 4a9d6b 2f7a4d 236b43 1c5b38 17492d 123a24 0e2217';
const OR = 'fdf5e2 fbeccb f6dca0 f2c867 e5a419 b06a12 9a5a00 7d4a0a 663c08 513006 2f1c03';
const FRAMBOISE = 'fff0f3 ffe3ea f9c2cf ee93a9 ff4f7b c22a59 b0174a 93113d 750d31 4a0f26 2e0917';
const BRUN = 'f4ebe3 ead9cc d9bfac c09c84 a57b61 8a5f45 7a5039 6b4631 573726 472c1e 2f1d13';
const SABLE = 'f0e9da e6dcc4 d8cbab b5aa9c 7a6a5c 7a6a5c 5a4f44 524b41 1a1815 1a1815 14100e';

const FAMILLES: Record<string, string> = {
  slate: ARDOISE, gray: ARDOISE, brand: BRIQUE, indigo: BRIQUE,
  emerald: VERT, green: VERT, teal: VERT, amber: OR, orange: OR,
  rose: FRAMBOISE, red: FRAMBOISE, pink: FRAMBOISE, sky: SABLE, blue: SABLE, violet: BRUN, fuchsia: BRUN,
};

const jeton = (nom: string) => new RegExp(`--${nom}:\\s*([^;]+);`).exec(theme)?.[1]?.trim();
const teinte = (famille: string, cran: number) => jeton(`color-${famille}-${cran}`) ?? '#000000';

function luminance(hex: string): number {
  const [r, v, b] = [1, 3, 5].map((i) => {
    const c = parseInt(hex.slice(i, i + 2), 16) / 255;
    return c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
  });
  return 0.2126 * r! + 0.7152 * v! + 0.0722 * b!;
}
function contraste(a: string, b: string): number {
  const [clair, fonce] = [luminance(a), luminance(b)].sort((x, y) => y - x);
  return (clair! + 0.05) / (fonce! + 0.05);
}

describe('Palette de la charte (@theme)', () => {
  it.each(Object.entries(FAMILLES))('%s porte les valeurs attendues', (famille, valeurs) => {
    expect(CRANS.map((c) => jeton(`color-${famille}-${c}`))).toEqual(valeurs.split(' ').map((v) => `#${v}`));
  });

  it('menu, états et aplats foncés', () => {
    const attendus: Record<string, string> = {
      'color-sidebar': '#2a2520', 'color-sidebar-border': '#3d362f', 'color-sidebar-active': '#3d362f',
      'color-sidebar-fg': '#f7f3ea', 'color-sidebar-fg-muted': '#b5aa9c',
      'color-success': '#1c5b38', 'color-warning': '#b06a12', 'color-danger': '#b0174a', 'color-info': '#5a4f44',
      'background-color-slate-600': '#524b41', 'background-color-slate-700': '#3d362f',
      'background-color-slate-800': '#3d362f', 'background-color-slate-900': '#2a2520',
      'background-color-slate-950': '#14100e',
    };
    for (const [nom, valeur] of Object.entries(attendus)) expect(jeton(nom), nom).toBe(valeur);
  });

  it('contrastes : textes à 4,5 au moins, composants à 3 au moins', () => {
    const fonds = ['#ffffff', teinte('slate', 50), teinte('slate', 100), teinte('brand', 50)];
    const [blanc, ivoire] = [fonds[0]!, fonds[1]!];
    const couples: [string, string, string, number][] = [
      ['bouton principal', blanc, teinte('brand', 600), 4.5],
      ['bouton principal survolé', blanc, teinte('brand', 700), 4.5],
      ['bouton rouge', blanc, teinte('rose', 600), 4.5],
      ...fonds.map((f): [string, string, string, number] => [`lien sur ${f}`, teinte('brand', 600), f, 4.5]),
      ...fonds.map((f): [string, string, string, number] => [`texte discret sur ${f}`, teinte('slate', 500), f, 4.5]),
      ['texte principal', teinte('slate', 900), ivoire, 4.5],
      ['contour de champ sur ivoire', teinte('slate', 300), ivoire, 3],
      ['icône grise sur blanc', teinte('slate', 400), blanc, 3],
      ['gris clair sur aplat foncé', teinte('slate', 300), '#2a2520', 4.5],
      ['focus sur ivoire', teinte('brand', 600), ivoire, 3],
      ['focus sur le menu', teinte('brand', 300), '#2a2520', 3],
      ['menu', '#f7f3ea', '#2a2520', 4.5],
      ['menu discret', '#b5aa9c', '#2a2520', 4.5],
      ['menu actif', '#f7f3ea', '#3d362f', 4.5],
      ...['emerald', 'amber', 'rose', 'sky'].flatMap((f): [string, string, string, number][] => [
        [`${f} : texte 700 sur 50`, teinte(f, 700), teinte(f, 50), 4.5],
        [`${f} : point 500 sur 50`, teinte(f, 500), teinte(f, 50), 3],
      ]),
    ];
    for (const [nom, a, b, seuil] of couples) expect(contraste(a, b), nom).toBeGreaterThanOrEqual(seuil);
  });

  it('marque de produit (cloche, recherche) : texte lisible sur son fond, pour les trois identités', () => {
    const resoudre = (v: string) => (/^var\(--(.+)\)$/.test(v) ? jeton(v.slice(6, -1))! : v);
    for (const produit of ['crm', 'envoi', 'commun']) {
      const bloc = new RegExp(`\\[data-produit="${produit}"\\]\\s*\\{([^}]*)\\}`).exec(css)?.[1] ?? '';
      const lire = (nom: string) => resoudre(new RegExp(`--${nom}:\\s*([^;]+);`).exec(bloc)?.[1]?.trim() ?? '#ffffff');
      expect(contraste(lire('color-produit-sur-bandeau'), lire('color-produit-bandeau')), produit).toBeGreaterThanOrEqual(4.5);
    }
    for (const f of ['components/layout/NotificationsBell.tsx', 'components/ui/GlobalSearch.tsx']) {
      const marque = /data-marque-produit[\s\S]*?className="([^"]*)"/.exec(readFileSync(join(SRC, f), 'utf8'))?.[1] ?? '';
      expect(marque, f).toContain('text-produit-sur-bandeau');
      expect(marque, f).not.toContain('text-white');
    }
  });

  it('contour des champs : 3 au moins sur blanc et ivoire, au repos comme en erreur', () => {
    const regle = (classe: string) =>
      new RegExp(`:is\\(input, select, textarea\\):is\\(\\.ring-${classe}, \\.border-${classe}\\):not\\(:focus\\)\\s*\\{([^}]*)\\}`).exec(css)?.[1] ?? '';
    for (const [classe, famille, cran] of [['slate-200', 'slate', 300], ['rose-300', 'rose', 500]] as const) {
      expect(regle(classe), classe).toContain(`--tw-ring-color: var(--color-${famille}-${cran})`);
      expect(regle(classe), classe).toContain(`border-color: var(--color-${famille}-${cran})`);
      for (const fond of ['#ffffff', teinte('slate', 50)]) expect(contraste(teinte(famille, cran), fond), classe).toBeGreaterThanOrEqual(3);
    }
  });

  it('en-tête foncé : focus brique dans les panneaux blancs, nom de l’utilisateur lisible au survol', () => {
    expect(css).toMatch(/\.bg-sidebar \.bg-white :focus-visible\s*\{\s*outline-color:\s*#b23f16/);
    expect(readFileSync(join(SRC, 'components/layout/UserMenu.tsx'), 'utf8')).toMatch(/hover:bg-white\/10/);
  });

  it('messages éphémères : les quatre états aux couleurs du thème, texte à 4,5 au moins', () => {
    const bloc = /:root \[data-sonner-toaster\]\[data-sonner-theme='light'\]\s*\{([^}]*)\}/.exec(css)?.[1] ?? '';
    expect(bloc).toContain('font-family: var(--font-sans)');
    const lire = (nom: string) => jeton(new RegExp(`--${nom}:\\s*var\\(--([^)]+)\\)`).exec(bloc)?.[1] ?? 'absent') ?? '#ffffff';
    for (const etat of ['success', 'info', 'warning', 'error']) {
      expect(contraste(lire(`${etat}-text`), lire(`${etat}-bg`)), etat).toBeGreaterThanOrEqual(4.5);
    }
  });

  it('src/ n’emploie aucune teinte que le thème ne redéfinit pas', () => {
    const emploi = /(?<![\w])(?:text|bg|border(?:-[trblxy])?|ring(?:-offset)?|from|to|via|fill|stroke|accent|outline|decoration|divide|shadow|caret)-(slate|gray|zinc|neutral|stone|red|orange|amber|yellow|lime|green|emerald|teal|cyan|sky|blue|indigo|violet|purple|fuchsia|pink|rose|brand)-(\d{2,3})\b/g;
    const manquants = new Set<string>();
    for (const f of readdirSync(SRC, { recursive: true, encoding: 'utf8' }).filter((n) => /\.(tsx?|css)$/.test(n))) {
      for (const [, famille, cran] of readFileSync(join(SRC, f), 'utf8').matchAll(emploi)) {
        if (jeton(`color-${famille}-${cran}`) === undefined) manquants.add(`${famille}-${cran}`);
      }
    }
    expect([...manquants]).toEqual([]);
  });

  it('police Manrope embarquée, focus visible et cases à cocher en couleur d’action', () => {
    expect(jeton('font-sans')).toMatch(/^"Manrope Variable"/);
    expect(css).not.toMatch(/\bInter\b/);
    const police = /@font-face\s*\{([^}]*)\}/.exec(css)?.[1] ?? '';
    expect(police).toContain('manrope-latin-wght-normal.woff2');
    expect(police).toMatch(/font-display:\s*swap/);
    expect(css).toMatch(/:root\s*\{\s*accent-color:\s*#b23f16/);
    expect(css).toMatch(/:focus-visible:not\(\[tabindex="-1"\]\)\s*\{\s*outline:\s*2px solid #b23f16;\s*outline-offset:\s*2px/);
    expect(css).toMatch(/\.bg-sidebar :focus-visible\s*\{\s*outline-color:\s*#eb8560/);
  });
});
