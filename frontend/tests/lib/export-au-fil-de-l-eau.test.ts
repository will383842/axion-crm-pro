/**
 * C11 (audit vitesse) : pendant un export l'écran dit que le fichier se prépare ; un export long est vérifié par sa marque de fin,
 * retirée du fichier ; une coupure est dite clairement et aucun fichier n'est rendu.
 */
import { http, HttpResponse } from 'msw';
import { toast } from 'sonner';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { lireTexte } from '@/features/contacts/import/lireFichier';
import { api, messageExport, MESSAGE_EXPORT_COUPE, MESSAGE_EXPORT_PREPARE } from '@/lib/api';
import { apiUrl } from '../msw/handlers';
import { server } from '../msw/server';

afterEach(() => vi.restoreAllMocks());

const exporter = () => api.get<Blob>('/media/export', { responseType: 'blob' });
const rendre = (corps: string, direct: boolean) =>
  server.use(http.get(apiUrl('/media/export'), () => new HttpResponse(corps, { headers: { 'Content-Type': 'text/csv', ...(direct ? { 'X-Export-Direct': '1' } : {}) } })));
const echec = async (): Promise<string> => messageExport(await exporter().then(() => null, (e: unknown) => e), 'défaut');

describe('exports longs', () => {
  it('dit que le fichier se prépare, puis retire le message', async () => {
    const prepare = vi.spyOn(toast, 'loading');
    const retire = vi.spyOn(toast, 'dismiss');
    rendre('Nom\nZZ\n', false);
    await exporter();
    expect(prepare).toHaveBeenCalledWith(MESSAGE_EXPORT_PREPARE, expect.objectContaining({ id: 'export:/media/export' }));
    expect(retire).toHaveBeenCalledWith((prepare.mock.calls[0]?.[1] as { id: string }).id);
  });

  it('retire la marque de fin du fichier reçu', async () => {
    rendre('Nom\nZZ Média\n#FIN-EXPORT\n', true);
    expect(await lireTexte((await exporter()).data)).toBe('Nom\nZZ Média\n');
  });

  it('retire aussi la marque d’un export lu en texte', async () => {
    rendre('Nom\nZZ\n#FIN-EXPORT\n', true);
    expect((await api.get<string>('/media/export', { responseType: 'text', transformResponse: (d: string) => d })).data).toBe('Nom\nZZ\n');
  });

  it('sans marque de fin : coupé, dit clairement, aucun fichier', async () => {
    rendre('Nom\nZZ\n', true);
    expect(await echec()).toBe(MESSAGE_EXPORT_COUPE);
  });

  it('une dernière cellule qui vaut la marque ne passe pas pour la fin du fichier', async () => {
    rendre('Nom,Référence\nZZ,#FIN-EXPORT\n', true);
    expect(await echec()).toBe(MESSAGE_EXPORT_COUPE);
  });

  it('connexion coupée ou délai intermédiaire dépassé : dit clairement', async () => {
    server.use(http.get(apiUrl('/media/export'), () => HttpResponse.error()));
    expect(await echec()).toBe(MESSAGE_EXPORT_COUPE);
    server.use(http.get(apiUrl('/media/export'), () => new HttpResponse('<html>', { status: 524 })));
    expect(await echec()).toBe(MESSAGE_EXPORT_COUPE);
  });
});
