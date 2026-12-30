/** Fichier des destinataires : mêmes droits que les autres exports ; les oppositions sont retirées par le serveur. */
import { useState } from 'react';
import { toast } from 'sonner';
import { Button } from '@/components/ui';
import { messageExport } from '@/lib/api';
import { useMesPermissions } from '@/lib/permissions';
import { exporterDestinataires } from '../api';

const NOM_FICHIER = 'destinataires-campagne.csv';

export function ExportDestinataires({ campagneId }: { campagneId: string }) {
  const [enCours, setEnCours] = useState(false);
  const droits = useMesPermissions();
  if (droits.refuse('exporter') || droits.refuse('voirCoordonnees')) return null;
  const exporter = async () => {
    setEnCours(true);
    try {
      const r = await exporterDestinataires(campagneId);
      if (typeof URL.createObjectURL === 'function') {
        const lien = document.createElement('a');
        lien.href = URL.createObjectURL(r.data);
        lien.download = NOM_FICHIER;
        document.body.appendChild(lien);
        lien.click();
        lien.remove();
        URL.revokeObjectURL(lien.href);
      }
      const exclues = Number(r.headers['x-lignes-exclues'] ?? 0);
      toast.success(exclues > 0 ? `Fichier téléchargé. ${exclues} ${exclues > 1 ? 'personnes opposées écartées' : 'personne opposée écartée'}.` : 'Fichier téléchargé.');
    } catch (e) {
      toast.error(messageExport(e, 'L’export n’a pas pu se faire.'));
    } finally {
      setEnCours(false);
    }
  };
  return (
    <Button variant="secondary" className="max-md:h-11" loading={enCours} onClick={() => void exporter()}>
      Exporter la liste
    </Button>
  );
}
