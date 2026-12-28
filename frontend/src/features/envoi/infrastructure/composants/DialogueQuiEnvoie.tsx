/** DM2-INF — « Qui envoie en votre nom ? » : pour chaque domaine, les boîtes et les adresses IP autorisées. */
import { Modal, Button } from '@/components/ui';
import { useIpDomaines } from '@/features/envoi/conformite/composants/api';
import { useBoites, useDomaines } from './api';
import { BOUTON_TACTILE } from './Formulaire';

export function DialogueQuiEnvoie({ ouvert, fermer }: { ouvert: boolean; fermer: () => void }) {
  const domaines = useDomaines();
  const boites = useBoites();
  // La même liste que Réglages d’envoi, seul endroit où une adresse IP s’inscrit.
  const ips = useIpDomaines().data?.domaines;
  return (
    <Modal
      open={ouvert}
      onClose={fermer}
      size="lg"
      title="Qui envoie en votre nom ?"
      description="Pour chaque domaine : les boîtes qui écrivent et les adresses IP autorisées à envoyer. Toute autre source est inconnue ; elle n’est bloquée que si le DMARC du domaine est « rejet »."
      footer={<Button variant="primary" className={BOUTON_TACTILE} onClick={fermer}>Fermer</Button>}
    >
      <ul className="space-y-3">
        {(domaines.data?.data ?? []).map((d) => (
          <li key={d.id} className="rounded-xl p-3 ring-1 ring-slate-200">
            <h3 className="text-sm font-semibold text-slate-900">{d.nom}</h3>
            <p className="mt-1 text-xs text-slate-600">
              Boîtes : {(boites.data?.data ?? []).filter((b) => b.domaine_id === d.id).map((b) => b.adresse).join(', ') || 'aucune'}
            </p>
            <p className="text-xs text-slate-600">
              Adresse IP : {ips === undefined ? 'non lue' : ips.find((i) => i.nom === d.nom)?.ip ?? 'aucune'}
            </p>
          </li>
        ))}
      </ul>
    </Modal>
  );
}
