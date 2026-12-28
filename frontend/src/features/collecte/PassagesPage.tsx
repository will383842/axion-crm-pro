/**
 * V2-15b — passages d'un site de collecte (onglet « Passages » de E-09) : « Lancer maintenant », pause, reprise, arrêt.
 * Lancer un passage réel est réservé au propriétaire : le bouton reste visible, grisé, avec sa raison (le serveur reste
 * l'autorité : 403). Un refus du serveur (409) affiche son motif tel quel. Aucune prise de contact : on ne pilote que la lecture.
 */
import { useEffect, useRef, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Play } from 'lucide-react';
import { Button, Card, EmptyState, Modal, QueryErrorState, Spinner } from '@/components/ui';
import { useUneFois } from '@/hooks/useUneFois';
import { api, messageApiLisible, reponsePerdue } from '@/lib/api';
import { RESERVE_AU_PROPRIETAIRE, useMesPermissions } from '@/lib/permissions';
import { useEstOwnerEtat } from '@/features/propositions/useEstOwner';
import { consigneEssai, etatDuPassage } from './motifs';
import { LIBELLE_ISSUE, formaterDate, libelleIssue, type Passage } from './sites/types';

export const COLLECTE_ETEINTE = 'La collecte réelle est éteinte sur le serveur : seuls les essais sont possibles.';

type PassageSite = Pick<Passage, 'id' | 'mode' | 'debut_le' | 'issue' | 'motif_arret'>;

type Geste = 'pause' | 'reprise' | 'arret';
const LIBELLES: Record<Geste, string> = { pause: 'Pause', reprise: 'Reprendre', arret: 'Arrêter' };
const ENSUITE = 'La page en cours se termine, puis le site n’est plus lu. Les fiches déjà lues sont gardées.';
const FAITS: Record<Geste, string> = { pause: `Passage mis en pause. ${ENSUITE}`, reprise: 'Passage repris.', arret: `Passage arrêté. ${ENSUITE}` };

/** Le geste était déjà fait (second clic, autre onglet, autre personne) : le serveur le dit, ce n'est pas une erreur. */
const dejaFait = (e: unknown) => (e as { response?: { data?: { deja?: unknown } } } | null)?.response?.data?.deja === true;

/** Relecture tant qu'un passage tourne : 3 s pendant un quart d'heure, puis 30 s (passage repris, ou resté ouvert sans job). */
function cadence(passages: PassageSite[] | undefined): number | false {
  const enCours = (passages ?? []).filter((p) => p.issue === 'en_cours');
  if (enCours.length === 0) return false;
  return enCours.some((p) => Date.now() - Date.parse(p.debut_le ?? '') < 15 * 60_000) ? 3000 : 30_000;
}

/** Les gestes permis selon l'état du passage (le serveur refuse le reste en 409). */
export function gestesPermis(p: Pick<PassageSite, 'mode' | 'issue'>): Geste[] {
  if (p.mode !== 'reel') return [];
  if (p.issue === 'en_cours') return ['pause', 'arret'];
  if (p.issue === 'pause') return ['reprise', 'arret'];
  return [];
}

/** Un refus du serveur (409) dit pourquoi dans `motif`, montré sans le nom technique de l'interrupteur. */
export function messageRefus(e: unknown): string {
  if (reponsePerdue(e)) return 'La réponse du serveur s’est perdue : nous ne savons pas si c’est fait. Vérifiez dans « Passages » avant de recommencer.';
  const motif = (e as { response?: { data?: { motif?: unknown } } }).response?.data?.motif;
  const message = messageApiLisible(e) ?? 'Action impossible pour le moment.';
  return typeof motif === 'string' ? `${message.replace(/\.$/, '')} : ${motif.replace(/ \([A-Z0-9_]+\)/g, '')}.` : message;
}

const cleDe = (siteId: string) => ['collecte-passages', siteId];

/** Lancer un passage réel (« Lancer maintenant » et « Lancer en réel »). Le serveur vérifie tout de nouveau. */
export function useLancerReel(siteId: string) {
  const qc = useQueryClient();
  return useMutation({
    mutationFn: async () => (await api.post<{ data: { id: string } }>(`/collecte/sites/${siteId}/passages`, { mode: 'reel' })).data.data,
    onSettled: () => qc.invalidateQueries({ queryKey: cleDe(siteId) }),
  });
}

/** Pourquoi un passage réel ne peut pas être lancé d'ici, ou null. Rôle illisible : le bouton reste ouvert, le serveur tranche. */
export function useMotifFerme(reelOuvert: boolean): string | null {
  const { estOwner, roleLu } = useEstOwnerEtat();
  if (!reelOuvert) return COLLECTE_ETEINTE;
  return roleLu && !estOwner ? RESERVE_AU_PROPRIETAIRE : null;
}

/** Un passage réel lit vraiment le site : on le redemande avant. */
export function ConfirmerLancement({ ouvert, onFermer, onLancer }: { ouvert: boolean; onFermer: () => void; onLancer: () => void }) {
  return (
    <Modal
      open={ouvert}
      onClose={onFermer}
      title="Lancer un passage réel ?"
      description="Les pages de ce site vont vraiment être lues, selon ses réglages. Personne n’est contacté. Vous pourrez mettre le passage en pause ou l’arrêter dans « Passages »."
      footer={
        <>
          <Button variant="secondary" onClick={onFermer}>Annuler</Button>
          <Button onClick={() => { onFermer(); onLancer(); }}>Lancer le passage réel</Button>
        </>
      }
    />
  );
}

/** `reelOuvert` : l'interrupteur tel que le serveur le rend. */
export function PassagesPage({ siteId, reelOuvert }: { siteId: string; reelOuvert: boolean }) {
  const qc = useQueryClient();
  const motif = useMotifFerme(reelOuvert);
  const sansDroit = useMesPermissions().refuse('lancerCollecte');
  const liste = useQuery({
    queryKey: cleDe(siteId),
    queryFn: async () => (await api.get<{ data: PassageSite[] }>(`/collecte/sites/${siteId}/passages`)).data.data,
    retry: false,
    refetchInterval: (q) => cadence(q.state.data),
  });
  // Un passage qui finit change ce que dit la fiche du site (recette à réparer, réparation proposée) : elle est relue.
  const enCours = liste.data?.filter((p) => p.issue === 'en_cours').map((p) => p.id).join() ?? null;
  const vu = useRef<string | null>(null);
  useEffect(() => {
    if (vu.current && vu.current !== enCours) {
      void qc.invalidateQueries({ queryKey: ['collecte-site', siteId] });
      void qc.invalidateQueries({ queryKey: ['collecte-reparation'] });
    }
    vu.current = enCours;
  }, [enCours, qc, siteId]);
  const lancer = useLancerReel(siteId);
  const [aConfirmer, setAConfirmer] = useState(false);
  const uneFois = useUneFois();
  const geste = useMutation({
    mutationFn: async (v: { id: string; geste: Geste }) => {
      try {
        await api.post(`/collecte/passages/${v.id}/${v.geste}`);
      } catch (e) {
        if (!dejaFait(e)) throw e;
      }
    },
    onMutate: () => { lancer.reset(); },
    onSettled: async () => {
      await qc.invalidateQueries({ queryKey: cleDe(siteId) });
      uneFois.liberer();
    },
  });
  const erreur = geste.error ?? lancer.error;
  const passages = liste.data ?? [];
  // La consigne ne vaut que pour le dernier essai (la liste va du plus récent au plus ancien), dont le bouton est dans un autre onglet.
  const dernierEssai = passages.find((p) => p.mode === 'essai')?.id;
  const consigne = (p: (typeof passages)[number]) => (p.id === dernierEssai ? consigneEssai(p, ' dans l’onglet Essai') : null);

  return (
    <div>
      <h2 className="text-base font-semibold">Passages</h2>
      <p className="mb-4 text-sm text-slate-600">Les lectures de ce site. Un passage en pause ou arrêté ne perd rien de ce qui a déjà été lu.</p>
      <Card padding="md" className="mb-6">
        <div className="flex flex-wrap items-center gap-3">
          <Button
            iconLeft={<Play className="h-4 w-4" />}
            loading={lancer.isPending}
            disabled={motif !== null}
            aria-describedby={motif === null ? undefined : 'motif-passages'}
            onClick={() => setAConfirmer(true)}
          >
            Lancer maintenant
          </Button>
          <ConfirmerLancement ouvert={aConfirmer} onFermer={() => setAConfirmer(false)} onLancer={() => { geste.reset(); lancer.mutate(); }} />
          {motif === null ? null : <span id="motif-passages" className="text-sm text-slate-600">{motif}</span>}
        </div>
        {erreur !== null && (
          <p role="alert" className="mt-3 text-sm text-red-700 dark:text-red-400">{messageRefus(erreur)}</p>
        )}
        {geste.isSuccess ? <p role="status" className="mt-3 text-sm text-emerald-800">{FAITS[geste.variables.geste]}</p> : null}
      </Card>

      {liste.isRefetchError ? (
        <div role="alert" className="mb-4 rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-900 ring-1 ring-amber-200">
          La liste n’a pas pu être relue : un passage déjà lancé peut y manquer. <Button size="sm" variant="secondary" onClick={() => void liste.refetch()}>Relire les passages</Button>
        </div>
      ) : null}
      {liste.isPending ? (
        <div role="status" aria-label="Chargement : les passages" className="flex justify-center py-12"><Spinner /></div>
      ) : liste.error !== null && liste.data === undefined ? (
        <QueryErrorState error={liste.error} contexte="les passages de ce site" onRetry={() => void liste.refetch()} />
      ) : passages.length === 0 ? (
        <EmptyState title="Aucun passage" description="Les essais et les collectes de ce site apparaîtront ici." />
      ) : (
        <div role="group" aria-label="Tableau des passages" tabIndex={0} className="overflow-x-auto">
          <table className="min-w-[560px] w-full text-left text-sm">
            <caption className="sr-only">Passages de ce site, du plus récent au plus ancien</caption>
            <thead>
              <tr className="border-b border-slate-200 text-xs uppercase text-slate-600 dark:border-slate-700">
                <th scope="col" className="py-2 pr-3">Début</th><th scope="col" className="py-2 pr-3">Type</th><th scope="col" className="py-2 pr-3">État</th><th scope="col" className="py-2">Actions</th>
              </tr>
            </thead>
            <tbody>
              {passages.map((p) => (
                <tr key={p.id} data-testid={`passage-${p.id}`} className="border-b border-slate-100 dark:border-slate-800">
                  <td className="py-2 pr-3">{formaterDate(p.debut_le)}</td>
                  <td className="py-2 pr-3">{p.mode === 'reel' ? 'Réel' : 'Essai'}</td>
                  <td className="py-2 pr-3">{p.issue !== null && p.issue in LIBELLE_ISSUE ? etatDuPassage(LIBELLE_ISSUE, p.issue, p.motif_arret) : libelleIssue(p.issue)}{consigne(p) ? <span className="block text-xs text-amber-800">{consigne(p)}</span> : null}</td>
                  <td className="py-2">
                    <div className="flex flex-wrap items-center gap-2">
                      {(sansDroit ? [] : gestesPermis(p)).map((g) => (
                        <Button key={g} size="sm" variant="secondary" aria-label={`${LIBELLES[g]} le passage du ${formaterDate(p.debut_le)}`}
                          // Reprendre relance une lecture réelle : mêmes conditions que lancer.
                          disabled={geste.isPending || (g === 'reprise' && motif !== null)} aria-describedby={g === 'reprise' && motif !== null ? 'motif-passages' : undefined}
                          onClick={() => uneFois.lancer(() => geste.mutate({ id: p.id, geste: g }))}>
                          {LIBELLES[g]}
                        </Button>
                      ))}
                    </div>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </div>
  );
}
