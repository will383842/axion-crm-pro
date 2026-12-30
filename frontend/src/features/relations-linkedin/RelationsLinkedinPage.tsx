/**
 * « Mes relations LinkedIn » (Contacts), réservé au propriétaire. Le CRM ne lit jamais LinkedIn : tout vient du
 * fichier que le propriétaire a demandé puis déposé ; « Voir le profil » s'ouvre à sa demande.
 */
import { useState } from 'react';
import { useMutation, useQuery } from '@tanstack/react-query';
import { toast } from 'sonner';
import { Button, PageHeader } from '@/components/ui';
import { ConsoleGate } from '@/features/crm-console/ConsoleGate';
import { AccesRefuse, Chargement } from '@/features/origines/Etats';
import { useAntiRebond } from '@/hooks/useAntiRebond';
import { messageExport } from '@/lib/api';
import { useMesPermissions } from '@/lib/permissions';
import { lireRelationsDuCrm, telechargerRelations } from './api';
import { DeposerEtControler } from './DeposerEtControler';
import { ListeRelations, type Vue } from './ListeRelations';

export function RelationsLinkedinPage() {
  return (
    <ConsoleGate>
      <Garde />
    </ConsoleGate>
  );
}

function Garde() {
  const { enAttente, refuse } = useMesPermissions();
  if (enAttente) return <Chargement texte="Chargement…" />;
  if (refuse('gererEspace')) {
    return (
      <div>
        <PageHeader surTitre="CRM Pro" title="Mes relations LinkedIn" />
        <AccesRefuse>Seul le propriétaire de l’espace peut ouvrir cette page.</AccesRefuse>
      </div>
    );
  }
  return <Contenu />;
}

function Contenu() {
  const [vue, setVue] = useState<Vue>({ etat: 'a_rattacher', q: '', tri: 'recent', page: 1 });
  // null : pas encore décidé. Une fois le dépôt fermé par le propriétaire, il ne se rouvre pas seul.
  const [depot, setDepot] = useState<boolean | null>(null);
  const q = useAntiRebond(vue.q.trim());
  const liste = useQuery({
    queryKey: ['crm', 'relations-linkedin', vue.etat, q, vue.tri, vue.page],
    queryFn: ({ signal }) => lireRelationsDuCrm(vue.etat, q, vue.tri, vue.page, signal),
    placeholderData: (avant) => avant,
  });
  const telecharger = useMutation({
    mutationFn: telechargerRelations,
    onError: (e) => toast.error(messageExport(e, 'Le téléchargement n’a pas pu se faire.')),
  });
  const c = liste.data?.compteurs;
  // Aucune relation : on commence par le dépôt, gardé ouvert jusqu'à « Voir mes relations ».
  const vierge = c !== undefined && c.a_rattacher + c.a_trancher + c.rattachee === 0;
  if (vierge && depot === null) setDepot(true);

  return (
    <div>
      <PageHeader
        surTitre="CRM Pro"
        title="Mes relations LinkedIn"
        subtitle="Vos relations professionnelles, sans doublon avec les fiches du CRM."
        actions={depot || liste.data === undefined ? undefined : (
          <div className="flex flex-wrap gap-2">
            {vierge ? null : <Button variant="secondary" loading={telecharger.isPending} onClick={() => telecharger.mutate()}>Télécharger mes relations</Button>}
            <Button onClick={() => setDepot(true)}>Déposer un fichier</Button>
          </div>
        )}
      />
      {depot ? (
        <DeposerEtControler ouvert={liste.data?.import_ouvert === true} notice={liste.data?.notice} onFini={() => setDepot(false)} {...(vierge ? {} : { onQuitter: () => setDepot(false) })} />
      ) : (
        <ListeRelations vue={vue} changer={(v) => setVue((avant) => ({ ...avant, ...v }))} donnees={liste.data} erreur={liste.error} recharger={() => void liste.refetch()} />
      )}
    </div>
  );
}
