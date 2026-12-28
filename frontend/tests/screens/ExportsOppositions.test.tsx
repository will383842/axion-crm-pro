/** R2 (recette V3-V4) : à l'écran, un export refusé dit pourquoi, et une valeur opposée ne sort d'aucun fichier fait dans le navigateur. */
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { toast } from 'sonner';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { lireTexte } from '@/features/contacts/import/lireFichier';
import { exporterMembres, type MembreListe } from '@/features/listes/listes';
import { JournalistsListPage } from '@/features/media/JournalistsListPage';
import { api, DELAI_EXPORT } from '@/lib/api';
import { apiUrl, getJson } from '../msw/handlers';
import { renderScreen } from '../helpers/renderScreen';

const REFUS = 'Les oppositions n’ont pas pu être lues : l’export est refusé, aucun fichier n’est produit.';
const fichiers: Blob[] = [];

beforeEach(() => {
  fichiers.length = 0;
  Object.defineProperty(URL, 'createObjectURL', { configurable: true, writable: true, value: (b: Blob) => { fichiers.push(b); return 'blob:demo'; } });
  Object.defineProperty(URL, 'revokeObjectURL', { configurable: true, writable: true, value: () => undefined });
});
afterEach(() => vi.restoreAllMocks());

function membre(id: number, plus: Partial<MembreListe>): MembreListe {
  return { id, type: 'organisation', origine: 'coche', ajoute_le: '2026-12-01', company_id: id, contact_id: null, organisation_id: id, denomination: `ZZ ${id}`,
    siren: null, email_generic: `contact${id}@zz.example.test`, first_name: null, last_name: null, role: null, email: null, export: 'ouverte', ...plus };
}

describe('exports et oppositions', () => {
  it('export refusé par le serveur : la raison est dite, aucun fichier n’est téléchargé, et le délai est celui de la route', async () => {
    const erreur = vi.spyOn(toast, 'error');
    const appel = vi.spyOn(api, 'get');
    await renderScreen(<JournalistsListPage />, {
      path: '/journalists', url: '/journalists', landingRoutes: ['/journalists/$journalistId', '/media/$mediaId'],
      handlers: [
        getJson('/auth/me', { roles: ['owner'] }), getJson('/journalists', { data: [], meta: { total: 0 }, stats: null }),
        http.get(apiUrl('/journalists/export'), () => HttpResponse.json({ error: 'oppositions_illisibles', message: REFUS }, { status: 503 })),
      ],
    });
    await userEvent.click(await screen.findByRole('button', { name: /export/i }));
    await waitFor(() => expect(erreur).toHaveBeenCalledWith(REFUS));
    expect(fichiers).toHaveLength(0);
    await expect(appel.mock.results.at(-1)?.value).rejects.toMatchObject({ config: { timeout: DELAI_EXPORT } });
  });

  it('liste manuelle : la fiche écartée ne sort pas, l’adresse fermée est vide, le compte le dit', async () => {
    const bilan = exporterMembres('liste.csv', [membre(1, {}), membre(2, { export: 'retiree' }), membre(3, { export: 'adresse_fermee' })]);
    expect(bilan).toBe('2 fiche(s) exportée(s), 1 écartée(s) (liste d’exclusion).');
    const csv = await lireTexte(fichiers[0] as Blob);
    expect(csv).toContain('contact1@zz.example.test');
    expect(csv).toContain('ZZ 3');
    expect(csv).not.toContain('contact3@');
    expect(csv).not.toContain('ZZ 2');
  });

  it('liste manuelle : aucune cellule ne s’ouvre comme une formule', async () => {
    exporterMembres('liste.csv', [membre(1, { denomination: '=CMD()', last_name: '+33', first_name: '-1', role: '@SUM(A1)' }), membre(2, { denomination: 'ZZ = 2' })]);
    const csv = await lireTexte(fichiers[0] as Blob);
    expect(csv).toContain(`"'=CMD()"`);
    expect(csv).toContain('"ZZ = 2"');
    expect(csv).not.toMatch(/"[=+@-]/);
  });

  it.each([['illisible' as const], [undefined]])('liste manuelle : oppositions %s, aucun fichier', (etat) => {
    const inconnue = membre(2, {});
    if (etat === undefined) delete inconnue.export;
    else inconnue.export = etat;
    expect(() => exporterMembres('liste.csv', [membre(1, {}), inconnue])).toThrow('La liste d’exclusion n’a pas pu être lue : l’export est refusé, aucun fichier n’est produit.');
    expect(fichiers).toHaveLength(0);
  });
});
