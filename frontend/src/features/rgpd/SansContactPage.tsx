/**
 * SANS CONTACT DEPUIS PLUS DE 3 ANS — la liste préparée chaque mois : on décide fiche par fiche.
 * RÈGLE DE FER : rien ne s'efface seul, et aucun geste ne vise plusieurs fiches. « Effacer » n'efface pas : après
 * confirmation, il ouvre la demande d'effacement existante, traitée ensuite dans « Demandes RGPD ».
 */
import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import { Button, Card, Modal, PageHeader, SegmentedControl, TableScroll } from '@/components/ui';
import { api, messageApiLisible } from '@/lib/api';
import { estRefuse, lire } from '@/features/origines/api';
import { AccesRefuse, Chargement, Erreur, Vide } from '@/features/origines/Etats';

interface Ligne {
  contact_id: number;
  nom: string;
  entreprise: string | null;
  dernier_contact_le: string;
  nature: string;
  a_une_adresse: boolean;
}

interface Reponse {
  actif: boolean;
  peut_effacer: boolean;
  report_mois: number;
  data: Ligne[];
  meta: { total: number; page: number; dernier: number; sans_date: number; prepare_le: string | null };
}

type Vue = 'decider' | 'marquees';
type Geste = 'garder' | 'marquer' | 'effacer';

const NATURES: Record<string, string> = {
  creation: 'création de la fiche',
  echange: 'échange',
  rendez_vous: 'rendez-vous',
  reponse: 'réponse',
  demande: 'demande',
  contrat: 'contrat',
};

// Une adresse écrite par geste : le contrôle des appels de l'écran les retrouve une à une côté serveur.
function chemin(id: number, geste: Geste): string {
  if (geste === 'garder') return `/rgpd/sans-contact/${id}/garder`;
  if (geste === 'marquer') return `/rgpd/sans-contact/${id}/marquer`;
  return `/rgpd/sans-contact/${id}/effacer`;
}

const jour = (iso: string): string => new Date(iso).toLocaleDateString('fr-FR', { timeZone: 'Europe/Paris', day: '2-digit', month: '2-digit', year: 'numeric' });

export function SansContactPage() {
  const qc = useQueryClient();
  const [vue, setVue] = useState<Vue>('decider');
  const [page, setPage] = useState(1);
  const [aConfirmer, setAConfirmer] = useState<Ligne | null>(null);
  const [demande, setDemande] = useState<number | null>(null);

  const q = useQuery({
    queryKey: ['rgpd-sans-contact', vue, page],
    queryFn: () => lire<Reponse>('/rgpd/sans-contact', { vue, page }),
    retry: false,
    gcTime: 0,
  });

  const decider = useMutation({
    mutationFn: async ({ ligne, geste }: { ligne: Ligne; geste: Geste }) =>
      (await api.post<{ demande_id?: number }>(chemin(ligne.contact_id, geste))).data,
    onSuccess: (rendu, { geste }) => {
      setAConfirmer(null);
      setDemande(rendu.demande_id ?? null);
      if (geste === 'garder') toast.success('Fiche gardée : elle reviendra dans la liste plus tard.');
      if (geste === 'marquer') toast.success('Fiche marquée « À effacer ». Rien n’est supprimé.');
    },
    onError: (e) => {
      setAConfirmer(null);
      toast.error(messageApiLisible(e));
    },
    onSettled: () => void qc.invalidateQueries({ queryKey: ['rgpd-sans-contact'] }),
  });

  const r = q.data;
  let corps;
  if (q.isLoading) corps = <Chargement texte="Chargement de la liste…" />;
  else if (r === undefined) {
    corps = estRefuse(q.error)
      ? <AccesRefuse>Cette liste est réservée au propriétaire et à l’administrateur de l’espace.</AccesRefuse>
      : <Erreur onRetry={() => void q.refetch()} />;
  } else if (!r.actif) {
    corps = <Vide titre="Cette liste est éteinte" description="Aucune fiche n’est relevée tant que le propriétaire ne l’a pas allumée. Rien n’est effacé." />;
  } else if (r.data.length === 0 && r.meta.total === 0) {
    corps = <Vide titre="Aucune fiche à décider" description="La liste est préparée le premier jour de chaque mois." />;
  } else {
    corps = (
      <Card padding="none" className="overflow-hidden">
        <p className="px-4 pt-3 text-sm text-slate-600 dark:text-slate-300">{r.meta.total} fiche(s), la plus ancienne en haut.</p>
        <TableScroll aria-label="Fiches sans contact depuis plus de 3 ans" template="1fr 1fr 14rem 18rem">
          <table className="w-full text-sm">
            <thead><tr className="text-left text-slate-600 dark:text-slate-300"><th className="px-4 py-2">Nom</th><th>Entreprise</th><th>Dernier contact</th><th>Votre décision</th></tr></thead>
            <tbody>
              {r.data.map((l) => (
                <tr key={l.contact_id} className="border-t border-slate-100 align-top dark:border-slate-800">
                  <td className="px-4 py-2 font-medium">{l.nom}</td>
                  <td className="py-2">{l.entreprise ?? '—'}</td>
                  <td className="py-2">{jour(l.dernier_contact_le)}<div className="text-slate-600 dark:text-slate-300">{NATURES[l.nature] ?? 'autre'}</div></td>
                  <td className="py-2 pr-4">
                    <div className="flex flex-wrap gap-2">
                      <Button size="sm" variant="secondary" disabled={decider.isPending} onClick={() => decider.mutate({ ligne: l, geste: 'garder' })}>Garder</Button>
                      {r.peut_effacer && l.a_une_adresse ? (
                        <Button size="sm" variant="secondary" disabled={decider.isPending} onClick={() => setAConfirmer(l)}>Effacer</Button>
                      ) : vue === 'decider' ? (
                        <Button size="sm" variant="secondary" disabled={decider.isPending} onClick={() => decider.mutate({ ligne: l, geste: 'marquer' })}>Marquer à effacer</Button>
                      ) : null}
                    </div>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </TableScroll>
        <div className="flex items-center justify-between px-4 py-3 text-sm text-slate-600 dark:text-slate-300">
          <span>Page {r.meta.page} sur {Math.max(r.meta.dernier, 1)}</span>
          <span className="flex gap-2">
            <Button size="sm" variant="secondary" disabled={page <= 1} onClick={() => setPage(page - 1)}>Précédent</Button>
            <Button size="sm" variant="secondary" disabled={page >= r.meta.dernier} onClick={() => setPage(page + 1)}>Suivant</Button>
          </span>
        </div>
      </Card>
    );
  }

  return (
    <div>
      <PageHeader surTitre="Commun" title="Sans contact depuis plus de 3 ans" subtitle="Pour chaque personne, vous décidez : la garder ou l’effacer. Rien ne s’efface seul." />
      <div className="mb-4 space-y-1 text-sm text-slate-600 dark:text-slate-300">
        <p>Seul compte ce qui vient de la personne ou se fait avec elle : un message que vous avez envoyé, resté sans réponse, n’est pas un contact.</p>
        <p>Cette liste n’est pas complète : elle ne montre que les fiches de « Contacts ». Les personnes venues du site (lettre, guide), les candidats et les journalistes n’y figurent pas.</p>
      </div>
      <div className="mb-4">
        <SegmentedControl
          options={[{ id: 'decider', label: 'À décider' }, { id: 'marquees', label: 'Marquées à effacer' }]}
          value={vue}
          onChange={(v) => { setVue(v); setPage(1); }}
        />
        {r !== undefined && r.actif && <p className="mt-2 text-sm text-slate-600 dark:text-slate-300">« Garder » remet la fiche dans la liste après {r.report_mois} mois.</p>}
        {r !== undefined && r.meta.sans_date > 0 && (
          <p className="mt-1 text-sm text-slate-600 dark:text-slate-300">{r.meta.sans_date} fiches sans date connue : elles sont comptées à part et ne figurent pas dans la liste.</p>
        )}
      </div>
      {demande !== null && (
        <div role="status" className="mb-4 rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-900 ring-1 ring-amber-200">
          La demande d’effacement est ouverte ; elle reste à traiter. <a className="underline" href={`/rgpd/requests?demande=${demande}`}>Voir la demande</a>
        </div>
      )}
      {corps}
      <Modal
        open={aConfirmer !== null}
        onClose={() => setAConfirmer(null)}
        title="Ouvrir une demande d’effacement ?"
        description={`Pour ${aConfirmer?.nom ?? ''}. La demande s’ajoute à « Demandes RGPD » ; vous la traiterez là. La personne ne recevra plus d’envoi.`}
        footer={
          <>
            <Button variant="secondary" onClick={() => setAConfirmer(null)}>Annuler</Button>
            <Button variant="primary" loading={decider.isPending} onClick={() => aConfirmer && decider.mutate({ ligne: aConfirmer, geste: 'effacer' })}>Ouvrir la demande d’effacement</Button>
          </>
        }
      >
        {null}
      </Modal>
    </div>
  );
}
