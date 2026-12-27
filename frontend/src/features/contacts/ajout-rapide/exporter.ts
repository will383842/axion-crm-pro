/**
 * Export (CSV) de la sélection : seulement les fiches cochées et visibles,
 * jamais « tout ce qui correspond au filtre ».
 */
import { toast } from 'sonner';
import { api, messageExport } from '@/lib/api';
import { lireCsv, lireTexte } from '../import/lireFichier';
import { messageServeur } from './types';

export async function exporterSelection(companyIds: number[], contactIds: number[]): Promise<void> {
  try {
    const r = await api.post<Blob>('/crm/contacts/export', { company_ids: companyIds, contact_ids: contactIds }, { responseType: 'blob' });
    // Le serveur n'annonce que les lignes exclues : le nombre exporté se compte dans le fichier reçu.
    const nombre = lireCsv(await lireTexte(r.data)).lignes.length;
    const exclues = Number(r.headers['x-lignes-exclues'] ?? 0);
    if (typeof URL.createObjectURL === 'function') {
      const lien = document.createElement('a');
      lien.href = URL.createObjectURL(r.data);
      lien.download = 'contacts-selection.csv';
      document.body.appendChild(lien);
      lien.click();
      lien.remove();
      URL.revokeObjectURL(lien.href);
    }
    const ecartees = exclues > 0 ? `. ${exclues} ${exclues > 1 ? 'personnes opposées écartées' : 'personne opposée écartée'}.` : '';
    toast.success(`${nombre} ${nombre > 1 ? 'fiches exportées' : 'fiche exportée'}${ecartees}`);
  } catch (e) {
    toast.error(messageServeur(e) ?? messageExport(e, 'L’export n’a pas pu se faire.'));
  }
}
