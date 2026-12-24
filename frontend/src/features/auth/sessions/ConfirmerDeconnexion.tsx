/** L8-08 — fenêtre de confirmation commune aux deux gestes « déconnecter partout » (soi, un tiers). */
import { useMutation } from '@tanstack/react-query';
import { toast } from 'sonner';
import { Button, Modal, useFermetureRetenue } from '@/components/ui';
import { qualifierErreur } from '@/lib/api';

const RIEN = 'aucune session n’a été fermée.';

function raison(erreur: unknown): string {
  const { status } = qualifierErreur(erreur);
  if (status === 403) return `Le serveur a refusé : ce compte est propriétaire, ou appartient aussi à un autre espace ; ${RIEN}`;
  if (status === 404) return `Ce compte n’est plus dans votre espace ; ${RIEN}`;
  if (status === 503) return `Le journal est indisponible : ${RIEN} Réessayez dans un instant.`;
  return 'Le serveur n’a pas confirmé la déconnexion. Réessayez dans un instant.';
}

export function ConfirmerDeconnexion({ titre, description, succes, geste, onClose }: {
  titre: string;
  description: string;
  succes: string;
  geste: () => Promise<unknown>;
  onClose: () => void;
}) {
  const m = useMutation({
    mutationFn: geste,
    onSuccess: () => {
      toast.success(succes);
      onClose();
    },
  });
  const retenue = useFermetureRetenue(m.isPending, onClose, m.isPaused);
  return (
    <Modal
      open
      onClose={retenue.fermer}
      title={titre}
      description={description}
      footer={
        <>
          <Button variant="secondary" onClick={retenue.fermer}>Annuler</Button>
          <Button variant="primary" loading={m.isPending} onClick={() => m.mutate()}>Déconnecter</Button>
        </>
      }
    >
      {m.error !== null ? <p role="alert" className="text-sm text-rose-700">{raison(m.error)}</p> : null}
      {retenue.avis}
    </Modal>
  );
}
