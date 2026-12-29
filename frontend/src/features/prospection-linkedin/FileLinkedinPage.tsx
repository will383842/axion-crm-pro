/**
 * LI-D1 — FILE « PRÊT À CLIQUER » (voie S). Le fondateur ouvre lui-même chaque profil et agit sur LinkedIn à la main :
 * l'écran n'automatise rien, n'ouvre aucun profil, ne contacte personne. Gestes à clé d'idempotence stable. Aucune suppression.
 */
import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import { PageHeader, Tabs } from '@/components/ui';
import { Chargement, Erreur, Vide } from '@/features/origines/Etats';
import { useConsoleFeaturesQuery } from '@/features/crm-console/useConsoleFeatures';
import { useMesPermissions } from '@/lib/permissions';
import { AjouterProspect } from './AjouterProspect';
import { BoutonArret } from './BoutonArret';
import { CarteProspect } from './CarteProspect';
import { CLE_EN_COURS, EnCours } from './EnCours';
import { lireFile, poserArret, poserGeste, refusDe, statutHttp, type FileDuJour, type Geste } from './api';

const CLE_FILE = ['prospection-linkedin', 'file'] as const;

export function FileLinkedinPage() {
  const qc = useQueryClient();
  const [retires, setRetires] = useState<ReadonlySet<string>>(new Set());
  const [bandeau, setBandeau] = useState<{ texte: string; arret: boolean } | null>(null);
  const [onglet, setOnglet] = useState<'file' | 'suite'>('file');
  // R1 — refus ou module éteint déjà connus : même message, sans appel qui échouerait.
  const { enAttente, refuse } = useMesPermissions();
  const features = useConsoleFeaturesQuery();
  const refusConnu = refuse('gererEspace') ? 403 : features.data?.lectures?.linkedin === false ? 404 : null;
  const file = useQuery({ queryKey: CLE_FILE, queryFn: lireFile, retry: false, enabled: refusConnu === null && !enAttente && !features.isPending });

  const geste = useMutation({
    mutationFn: (v: { id: string; geste: Geste; cle: string }) => poserGeste(v.id, v.geste, v.cle),
    onSuccess: (_r, v) => {
      setRetires((s) => new Set(s).add(v.id));
      void qc.invalidateQueries({ queryKey: CLE_EN_COURS });
    },
    onError: (e, v) => {
      const refus = refusDe(e);
      if (statutHttp(e) === 409 && (refus === 'oppose' || refus === 'arret' || refus === 'ne_pas_demarcher')) {
        setRetires((s) => new Set(s).add(v.id));
        // « Ne pas démarcher » ne pose aucun arrêt : le bouton « Arrêt d’urgence » doit rester.
        setBandeau({
          arret: refus !== 'ne_pas_demarcher',
          texte: refus === 'oppose'
            ? 'Une personne opposée figurait dans la file : arrêt automatique posé. Rien n’a été fait pour elle.'
            : refus === 'ne_pas_demarcher'
              ? 'Cette entreprise est à ne pas démarcher : aucun geste n’est enregistré.'
              : 'L’arrêt est actif : aucun geste n’est enregistré.',
        });
        void qc.invalidateQueries({ queryKey: CLE_FILE });
        void qc.invalidateQueries({ queryKey: CLE_EN_COURS });
      } else {
        toast.error('Geste non enregistré. Vous pouvez réessayer : la même clé est rejouée, rien ne sera compté deux fois.');
      }
    },
  });
  const arret = useMutation({
    mutationFn: (v: { g: 'arret' | 'reprise'; motif: string }) => poserArret(v.g, v.motif),
    onSuccess: () => {
      setBandeau(null);
      void qc.invalidateQueries({ queryKey: CLE_FILE });
      void qc.invalidateQueries({ queryKey: CLE_EN_COURS });
    },
    onError: () => toast.error('Arrêt ou reprise non enregistré.'),
  });

  if (enAttente) return <Chargement texte="Chargement de la file…" />;
  if (refusConnu !== null || file.isError) {
    const s = refusConnu ?? statutHttp(file.error);
    if (s === 404 || s === 403) {
      return (
        <div className="space-y-4">
        <PageHeader title="À contacter sur LinkedIn" />
        <div role="alert" className="rounded-xl border-2 border-dashed border-amber-200 px-6 py-12 text-center dark:border-amber-900">
          <h2 className="text-lg font-semibold text-slate-900 dark:text-white">{s === 404 ? 'Module éteint' : 'Accès réservé'}</h2>
          <p className="mt-1 text-sm text-slate-600 dark:text-slate-300">
            {s === 404 ? 'Le module de prospection LinkedIn n’est pas activé pour cet espace.' : 'Seul le propriétaire de l’espace peut ouvrir cette file.'}
          </p>
        </div>
        </div>
      );
    }
    return (
      <div className="space-y-4">
        <PageHeader title="À contacter sur LinkedIn" />
        <Erreur onRetry={() => void file.refetch()} />
        {/* File illisible : on doit pouvoir tout arrêter quand même. */}
        <BoutonArret
          actif={arret.isSuccess && arret.variables.g === 'arret'}
          occupe={arret.isPending}
          onArret={(motif) => arret.mutate({ g: 'arret', motif })}
          onReprise={(motif) => arret.mutate({ g: 'reprise', motif })}
        />
      </div>
    );
  }
  if (file.isPending) return <Chargement texte="Chargement de la file…" />;
  const d: FileDuJour = file.data;
  const cartes = d.prospects.filter((p) => !retires.has(p.id));
  const arretActif = d.arret || bandeau?.arret === true;
  // Contrôle illisible : la file est vide faute de lecture, et les restants n’ont pas été lus.
  const illisible = d.raison === 'controle_illisible';

  return (
    <div className="space-y-4">
      <PageHeader title="À contacter sur LinkedIn" subtitle="Prêt à cliquer : vous ouvrez le profil et vous agissez vous-même sur LinkedIn." />
      {illisible ? (
        <div role="alert" className="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-100">
          Le contrôle des oppositions n’a pas pu être lu : aucune personne n’est proposée. Réessayez plus tard.
        </div>
      ) : (
        <div role="status" aria-live="polite" className="text-sm text-slate-700 dark:text-slate-200">
          Restants aujourd’hui : {d.restants.jour} · cette semaine : {d.restants.semaine}
        </div>
      )}
      {d.plafonds ? (
        <p className="text-sm text-slate-600 dark:text-slate-300">
          Plafonds : {d.plafonds.invitations_jour} invitations par jour, {d.plafonds.invitations_semaine} par semaine, {d.plafonds.messages_jour} messages par jour, {d.plafonds.notes_mois} notes par mois{d.plafonds.jours_ouvres_seulement ? ', jours ouvrés seulement' : ''}.
        </p>
      ) : null}
      <Tabs items={[{ id: 'file', label: 'À contacter' }, { id: 'suite', label: 'En cours' }]} value={onglet} onChange={setOnglet} />
      {onglet === 'file' ? <AjouterProspect cle={CLE_FILE} /> : null}
      {bandeau !== null && (
        <div role="alert" className="rounded-lg border border-rose-300 bg-rose-50 p-3 text-sm text-rose-900 dark:border-rose-900 dark:bg-rose-950 dark:text-rose-100">{bandeau.texte}</div>
      )}
      <BoutonArret
        actif={arretActif}
        occupe={arret.isPending}
        onArret={(motif) => arret.mutate({ g: 'arret', motif })}
        onReprise={(motif) => arret.mutate({ g: 'reprise', motif })}
      />
      {onglet === 'suite' ? (
        <EnCours occupe={geste.isPending} onGeste={(id, g, cle) => geste.mutate({ id, geste: g, cle })} />
      ) : cartes.length === 0 ? (
        illisible ? null : (
        <Vide
          titre={d.arret ? 'Arrêt actif' : 'Rien à faire pour le moment'}
          description={d.arret ? 'La file est vide tant que l’arrêt est actif.' : 'Aucun prospect prêt, ou les plafonds du jour sont atteints.'}
        />
        )
      ) : (
        cartes.map((p) => (
          <CarteProspect key={p.id} prospect={p} occupe={geste.isPending} onGeste={(g, cle) => geste.mutate({ id: p.id, geste: g, cle })} />
        ))
      )}
    </div>
  );
}
