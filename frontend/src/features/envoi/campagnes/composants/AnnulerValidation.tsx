/** « Annuler la validation » sur la fiche : proposé pendant le délai du serveur seulement, par la même route que l'assistant. */
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useRef } from 'react';
import { Undo2 } from 'lucide-react';
import { toast } from 'sonner';
import { Button } from '@/components/ui';
import { useMesPermissions } from '@/lib/permissions';
import { GESTE_PERDU, reponsePerdue } from '@/lib/api';
import { annulerValidation, lireBrouillon } from '../../creation/api';
import { dureeLisible, useResteAnnulation } from '../../creation/annulation';
import { messageErreur } from '../../infrastructure/composants/format';

export function AnnulerValidation({ campagneId, maintenant, recuLe }: { campagneId: string; maintenant: string; recuLe: number }) {
  const client = useQueryClient();
  const brouillon = useQuery({ queryKey: ['envoi', 'annulation', campagneId], queryFn: () => lireBrouillon(campagneId), retry: false });
  const reste = useResteAnnulation(brouillon.data?.annulable_jusqua, maintenant, recuLe);
  const sansDroit = useMesPermissions().refuse('gererEspace');
  const relire = () => { void client.invalidateQueries({ queryKey: ['envoi'] }); };
  // Le bouton ne se grise qu'au rendu suivant : le second clic d'un double clic est arrêté ici.
  const parti = useRef(false);
  const annuler = useMutation({
    mutationFn: () => annulerValidation(campagneId),
    onSuccess: () => {
      toast.success('Validation annulée : la campagne est remise en brouillon. Rien n’est parti.');
      relire();
    },
    onError: () => {
      parti.current = false;
      relire();
    },
  });
  return (
    <>
      {reste !== null && reste > 0 ? (
        <div className="mb-3">
          <Button variant="secondary" className="max-md:h-11" loading={annuler.isPending} disabled={sansDroit} title={sansDroit ? 'Réservé au propriétaire de l’espace.' : undefined} iconLeft={<Undo2 className="h-4 w-4" aria-hidden />} onClick={() => {
            if (parti.current) return;
            parti.current = true;
            annuler.mutate();
          }}>
            {`Annuler la validation (${dureeLisible(reste)})`}
          </Button>
        </div>
      ) : null}
      {annuler.isError ? (
        <p role="alert" className="mb-3 rounded-lg bg-rose-50 px-3 py-2 text-sm text-rose-700">
          {reponsePerdue(annuler.error) ? `${GESTE_PERDU} Regardez l’état de la campagne.` : messageErreur(annuler.error, 'La validation n’a pas pu être annulée.')}
        </p>
      ) : null}
    </>
  );
}
