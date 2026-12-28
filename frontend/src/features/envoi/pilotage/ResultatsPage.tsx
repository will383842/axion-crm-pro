/**
 * Résultats (DM2-PIL) — par boîte ou par domaine (le serveur ne calcule pas encore le détail par liste ni par message type). L'indicateur
 * principal est la réponse. Aucun suivi des clics et aucune ouverture
 * estimée : ni calculée, ni renvoyée par le faux serveur, ni affichée.
 */
import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Download } from 'lucide-react';
import { Button, Card, KpiCard, PageHeader } from '@/components/ui';
import { api } from '@/lib/api';
import type { components } from '@/features/envoi/api/pilotage';
import { useFiltreAdresse } from '../composants/useFiltreAdresse';
import { OngletsCampagnes } from '../campagnes/OngletsCampagnes';
import { Chargement, Panne, Vide } from './composants/Etats';
import { formaterNombre, formaterPourcent, part, telechargerCsv } from './composants/formats';

type Ligne = components['schemas']['LigneResultat'];
type Reponse = {
  data: Ligne[]; totaux: Ligne | null; precedent: Ligne | null; periode: { du: string; au: string };
  entonnoir: { envoyes: number; reponses: number; rendez_vous: number | null; gagnes: number | null } | null;
};
type Par = 'boite' | 'domaine';
const ONGLETS: ReadonlyArray<{ id: Par; libelle: string; colonne: string }> = [
  { id: 'boite', libelle: 'Par boîte', colonne: 'Boîte' },
  { id: 'domaine', libelle: 'Par domaine', colonne: 'Domaine' },
];
const PERIODES = [7, 30, 90] as const;
const refus = (l: Ligne) => part(l.rebonds_durs + l.rebonds_mous, l.envoyes);

function Evolution({ actuel, avant, libelle }: { actuel: number; avant: number; libelle: string }) {
  const ecart = Math.round((actuel - avant) * 10) / 10;
  const texte = ecart === 0 ? 'Stable' : `${ecart > 0 ? '+' : '−'}${String(Math.abs(ecart)).replace('.', ',')} ${libelle}`;
  return <span>{texte} par rapport à la période d’avant</span>;
}

export function ResultatsPage() {
  const [par, setPar] = useFiltreAdresse<Par>('par', ['boite', 'domaine'], 'boite');
  const [periode, setPeriode] = useFiltreAdresse('jours', ['7', '30', '90'], '30');
  const jours = Number(periode);
  const [export_, setExport] = useState<string | null>(null);
  const requete = useQuery({
    queryKey: ['envoi', 'resultats', par, jours],
    queryFn: async () => (await api.get<Reponse>('/envoi/resultats', { params: { par, jours } })).data,
  });
  const onglet = ONGLETS.find((o) => o.id === par)!;
  const d = requete.data;
  const vide = d !== undefined && d.data.length === 0;

  function exporter() {
    if (!d) return;
    const entete = [onglet.colonne, 'Envoyés', 'Rebonds (%)', 'Plaintes', 'Désinscriptions', 'Réponses', 'Intéressées'];
    const lignes = d.data.map((l) => [l.libelle, l.envoyes, refus(l).toFixed(1), l.plaintes, l.desinscriptions, l.reponses, l.reponses_interessees]);
    telechargerCsv(`resultats-${par}.csv`, [entete, ...lignes]);
    setExport(`Export prêt : ${d.data.length} ligne${d.data.length > 1 ? 's' : ''}.`);
  }

  return (
    <div>
      <PageHeader
        title="Résultats"
        surTitre="Envoi"
        subtitle={`Comparer boîtes et domaines · ${jours} derniers jours`}
        actions={<Button variant="primary" className="min-h-11 md:min-h-9" iconLeft={<Download className="h-4 w-4" aria-hidden />} onClick={exporter} disabled={!d || vide}>Exporter tout</Button>}
      />
      <OngletsCampagnes />
      <div className="mt-4 flex flex-wrap items-center gap-2" role="group" aria-label="Période">
        {PERIODES.map((p) => (
          <button key={p} type="button" aria-pressed={jours === p} onClick={() => setPeriode(String(p) as typeof periode)}
            className={`min-h-11 rounded-lg border px-3 text-sm font-medium md:min-h-9 ${jours === p ? 'border-produit bg-produit-pale text-produit' : 'border-slate-200 bg-white text-slate-700'}`}>
            {p} jours
          </button>
        ))}
      </div>

      <div className="mt-4">
        {requete.isLoading ? <Chargement libelle="Chargement des résultats" /> : requete.isError && d === undefined ? <Panne erreur={requete.error} contexte="les résultats" onReessayer={() => void requete.refetch()} /> : !d || !d.totaux ? <Vide /> : (
          <>
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
              <KpiCard label={`Envoyés (${jours} j)`} value={formaterNombre(d.totaux.envoyes)} sublabel={d.precedent && d.precedent.envoyes > 0 ? `${formaterNombre(d.precedent.envoyes)} sur la période d’avant` : ''} />
              <KpiCard label="Taux de réponse" value={d.totaux.taux_reponse == null ? '—' : formaterPourcent(d.totaux.taux_reponse)} sublabel={`aux messages de la période · ${formaterNombre(d.totaux.reponses)} ${d.totaux.reponses > 1 ? 'réponses reçues' : 'réponse reçue'} en tout`} tone="emerald" />
              {/* Comme le frein : seuls les rebonds durs se comparent à la limite. */}
              <KpiCard label="Rebonds durs" value={formaterPourcent(part(d.totaux.rebonds_durs, d.totaux.envoyes))} sublabel={`limite 2 % · temporaires, à part : ${formaterPourcent(part(d.totaux.rebonds_mous, d.totaux.envoyes))}`} tone={part(d.totaux.rebonds_durs, d.totaux.envoyes) > 2 ? 'rose' : 'slate'} />
              <KpiCard label="Plaintes" value={formaterPourcent(part(d.totaux.plaintes, d.totaux.remis))} sublabel="limite 0,1 %" tone="slate" />
            </div>
            <p className="mt-3 text-xs text-slate-600">
              Les réponses sont l’indicateur principal.
              {d.precedent?.taux_reponse != null && d.totaux.taux_reponse != null ? <> <Evolution actuel={d.totaux.taux_reponse} avant={d.precedent.taux_reponse} libelle="point de taux de réponse" />.</> : <> Pas de comparaison avec la période d’avant : aucun envoi sur l’une des deux.</>}
            </p>

            {d.entonnoir ? (
              <Card className="mt-4">
                <h2 className="mb-3 text-lg font-bold text-slate-900">Entonnoir</h2>
                <ol aria-label="Entonnoir" className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                  {([['Envoyés', d.entonnoir.envoyes], ['Réponses', d.entonnoir.reponses], ['Rendez-vous', d.entonnoir.rendez_vous], ['Gagnés', d.entonnoir.gagnes]] as const).map(([nom, v], i) => (
                    <li key={nom} className="rounded-lg bg-slate-50 p-3">
                      <div className="text-xs text-slate-600">{i + 1}. {nom}</div>
                      <div className="text-2xl font-bold text-slate-900">{v === null ? '—' : formaterNombre(v)}</div>
                      {i === 1 && d.totaux?.taux_reponse != null ? <div className="text-xs text-slate-600">{formaterPourcent(d.totaux.taux_reponse)} des messages envoyés sur la période</div> : null}
                    </li>
                  ))}
                </ol>
              </Card>
            ) : null}

            <div role="tablist" aria-label="Regroupement" className="mt-6 flex flex-wrap gap-1 border-b border-slate-200">
              {ONGLETS.map((o) => (
                <button key={o.id} type="button" role="tab" id={`tab-${o.id}`} aria-selected={par === o.id} aria-controls="panneau-resultats" onClick={() => { setPar(o.id); setExport(null); }}
                  className={`min-h-11 border-b-2 px-3 text-sm font-medium md:min-h-9 ${par === o.id ? 'border-produit text-produit' : 'border-transparent text-slate-600'}`}>
                  {o.libelle}
                </button>
              ))}
            </div>
            <div role="tabpanel" id="panneau-resultats" aria-labelledby={`tab-${par}`} tabIndex={0} className="mt-3">
              <div role="group" aria-label="Résultats, tableau défilant" tabIndex={0} className="overflow-x-auto">
                {vide ? <p role="status" className="py-3 text-sm text-slate-600">Rien à détailler pour cette vue sur la période.</p> : <table className="w-full min-w-[640px] text-left text-sm">
                  <caption className="sr-only">{onglet.libelle}</caption>
                  <thead className="text-xs text-slate-600">
                    <tr>
                      <th scope="col" className="py-2 pr-3">{onglet.colonne}</th>
                      <th scope="col" className="py-2 pr-3 text-right">Envoyés</th>
                      <th scope="col" className="py-2 pr-3 text-right">Rebonds</th>
                      <th scope="col" className="py-2 pr-3 text-right">Plaintes</th>
                      <th scope="col" className="py-2 pr-3 text-right">Réponses</th>
                      <th scope="col" className="py-2 pr-3 text-right">Intéressées</th>
                    </tr>
                  </thead>
                  <tbody>
                    {d.data.map((l) => (
                      <tr key={l.cle} className="border-t border-slate-100">
                        <td className="py-2 pr-3 font-medium text-slate-900">{l.libelle}</td>
                        <td className="py-2 pr-3 text-right">{formaterNombre(l.envoyes)}</td>
                        <td className="py-2 pr-3 text-right">{formaterPourcent(refus(l))}</td>
                        <td className="py-2 pr-3 text-right">{l.plaintes}</td>
                        <td className="py-2 pr-3 text-right">{l.reponses}</td>
                        <td className="py-2 pr-3 text-right">{l.reponses_interessees}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>}
              </div>
              <div className="mt-3 flex flex-wrap items-center gap-3">
                <Button variant="secondary" className="min-h-11 md:min-h-9" iconLeft={<Download className="h-4 w-4" aria-hidden />} onClick={exporter} disabled={vide}>Exporter (CSV)</Button>
                <p role="status" className="text-sm text-slate-700">{export_}</p>
              </div>
            </div>
          </>
        )}
      </div>
    </div>
  );
}
