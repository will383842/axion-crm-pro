/** Mise en route (C1b) — sept étapes avant les envois, pour un domaine. LECTURE SEULE : « Vérifier » relit, il n'écrit rien. */
import { useId, useState } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { Link } from '@tanstack/react-router';
import { Button, Card, PageHeader } from '@/components/ui';
import { useMiseEnRoute, type MiseEnRoute } from '../infrastructure/composants/api';
import { OngletsSante } from './OngletsSante';
import { Chargement, Panne, Vide } from './composants/Etats';

type Etape = MiseEnRoute['etapes'][number];

const ETATS: Record<'pret' | 'a_faire' | 'a_verifier', { texte: string; symbole: string; classe: string }> = {
  pret: { texte: 'Prêt', symbole: '✓', classe: 'bg-emerald-50 text-emerald-800' },
  a_faire: { texte: 'À faire', symbole: '✕', classe: 'bg-rose-50 text-rose-800' },
  a_verifier: { texte: 'À vérifier', symbole: '?', classe: 'bg-amber-50 text-amber-900' },
};

function LigneEtape({ e }: { e: Etape }) {
  const etat = ETATS[e.etat];
  return (
    <li data-etape={e.code} className="flex min-h-11 flex-wrap items-center gap-3 py-3">
      <span className={`inline-flex min-w-28 items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold ${etat.classe}`}>
        <span aria-hidden>{etat.symbole}</span>{etat.texte}
      </span>
      <div className="min-w-0 basis-full sm:flex-1 sm:basis-0">
        <h2 className="titre-section text-slate-900">{e.titre}</h2>
        <p className="text-sm text-slate-700">{e.detail}</p>
      </div>
      {e.etat !== 'pret' && e.lien ? (
        <Link to={e.lien.vers} className="inline-flex min-h-11 items-center rounded-lg border border-slate-300 px-4 text-sm font-medium md:min-h-9">{e.lien.libelle}</Link>
      ) : null}
    </li>
  );
}

export function MiseEnRoutePage() {
  const qc = useQueryClient();
  const [domaineId, setDomaineId] = useState<string | undefined>(undefined);
  const idSelecteur = useId();
  const requete = useMiseEnRoute(domaineId);
  const m = requete.data;
  const resume = m ? `${m.resume.prets} ${m.resume.prets > 1 ? 'prêts' : 'prêt'} · ${m.resume.a_faire} à faire · ${m.resume.a_verifier} à vérifier` : undefined;

  return (
    <div>
      <PageHeader title="Mise en route" surTitre="Envoi" subtitle={resume} />
      <OngletsSante />
      <div className="mt-4">
        {requete.isLoading ? <Chargement libelle="Chargement de la mise en route" /> : requete.isError && !m ? <Panne erreur={requete.error} contexte="la mise en route" onReessayer={() => void requete.refetch()} /> : !m ? <Vide /> : (
          <Card>
            <div className="flex flex-wrap items-center gap-3">
              {m.envois_reels_actifs ? null : <span className="rounded-full bg-slate-100 px-2.5 py-1 text-xs font-semibold text-slate-800">Envois fermés</span>}
              <label htmlFor={idSelecteur} className="ml-auto text-sm font-medium text-slate-900">Domaine</label>
              <select id={idSelecteur} value={m.domaine_id ?? ''} onChange={(ev) => setDomaineId(ev.target.value || undefined)} className="min-h-11 rounded-lg px-3 text-base md:text-sm text-slate-900 ring-1 ring-slate-300 md:min-h-9">
                {m.domaines.length === 0 ? <option value="">Aucun domaine</option> : null}
                {m.domaines.map((d) => <option key={d.id} value={d.id}>{d.nom}</option>)}
              </select>
              <Button variant="secondary" size="sm" className="min-h-11 md:min-h-8" loading={requete.isFetching} onClick={() => void qc.invalidateQueries({ queryKey: ['envoi', 'mise-en-route'] })}>Vérifier</Button>
            </div>
            <ul className="mt-2 divide-y divide-slate-100">{m.etapes.map((e) => <LigneEtape key={e.code} e={e} />)}</ul>
          </Card>
        )}
      </div>
    </div>
  );
}
