/** MC-07 — le journal des contacts validés (E-34b) : qui a décidé quoi, avec le nom des fiches, masqué si la personne a été effacée. Un lot s'annule pendant 90 jours. */
import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Link } from '@tanstack/react-router';
import { Button, Card, EmptyState, RelecturePerdue } from '@/components/ui';
import { ConsoleGate } from '@/features/crm-console/ConsoleGate';
import { Pagination } from '@/features/companies/components/Pagination';
import { useEtatListe, usePageBornee } from '@/hooks/useEtatListe';
import { CLE, PAR_PAGE, lireJournal, moduleEteint } from './api';
import { AnnulerLotModale } from './AnnulerLotModale';
import { Cadre, Chargement, LectureManquee, Pastille } from './Cadre';
import { GESTES, STATUTS, libelleColonne, nomDeFiche, pluriel, quand, type DecisionJournal, type GesteJournal } from './types';

export function JournalAValiderPage() {
  return <ConsoleGate><Journal /></ConsoleGate>;
}

/** Les décisions d'un même lot qui se suivent. */
function parLot(decisions: DecisionJournal[]): Array<[DecisionJournal, ...DecisionJournal[]]> {
  const groupes: Array<[DecisionJournal, ...DecisionJournal[]]> = [];
  for (const d of decisions) {
    const dernier = groupes.at(-1);
    if (dernier !== undefined && d.lot_id !== null && dernier[0].lot_id === d.lot_id) dernier.push(d);
    else groupes.push([d]);
  }
  return groupes;
}

function Journal() {
  const { page, allerPage } = useEtatListe({});
  const [annuler, setAnnuler] = useState<string | null>(null);
  const journal = useQuery({ queryKey: [...CLE, 'journal', page], queryFn: () => lireJournal(page), retry: false, gcTime: 0 });
  const r = journal.data;
  const derniere = r ? Math.max(1, Math.ceil(r.meta.total / PAR_PAGE)) : undefined;
  usePageBornee(page, derniere, allerPage);

  return (
    <Cadre actif="journal" eteint={moduleEteint(journal.error)} sousTitre="Vos décisions, les plus récentes d’abord. Un lot s’annule pendant 90 jours.">
      {journal.isPending ? <Chargement quoi="du journal" />
        : r === undefined || r === null ? <LectureManquee error={journal.error} contexte="le journal des contacts validés" onRetry={() => { void journal.refetch(); }} />
          : (
            <>
              {journal.isRefetchError ? <RelecturePerdue onRetry={() => { void journal.refetch(); }} /> : null}
              {r.data.length === 0 ? (page > (derniere ?? 1) ? <Chargement quoi="de la dernière page" /> : <EmptyState title="Aucune décision pour le moment" description="Vos validations et vos refus s’inscriront ici." />) : null}
              <div className="flex flex-col gap-3">
                {parLot(r.data).map((g) => <Groupe key={g[0].id} decisions={g} onAnnuler={setAnnuler} />)}
              </div>
              <Pagination page={page} lastPage={derniere ?? 1} total={r.meta.total} onChange={allerPage} />
            </>
          )}
      {annuler !== null ? <AnnulerLotModale lot={annuler} onFermer={() => { setAnnuler(null); }} /> : null}
    </Cadre>
  );
}

function Groupe({ decisions, onAnnuler }: { decisions: [DecisionJournal, ...DecisionJournal[]]; onAnnuler: (lot: string) => void }) {
  const [d] = decisions;
  const date = quand(d.decidee_le);
  const annulable = d.lot_id !== null && decisions.some((x) => x.annulable);
  return (
    <section aria-label={`Décision du ${date}`}>
      <Card>
        <div className="flex flex-wrap items-center justify-between gap-2">
          <div className="min-w-0">
            <h2 className="font-semibold text-slate-900 dark:text-white">{d.lot_id !== null && d.statut !== 'refusee' ? 'Lot du' : 'Décision du'} {date}</h2>
            <p className="text-xs text-slate-600 dark:text-slate-300">{decisions.length > 1 ? `${decisions.length} transmissions · ` : ''}{d.decidee_par ?? 'Compte inconnu'}</p>
          </div>
          {annulable ? (
            <Button variant="secondary" className="max-md:h-11" onClick={() => { onAnnuler(d.lot_id ?? ''); }}>Annuler ce lot<span className="sr-only"> du {date}</span></Button>
          ) : d.statut === 'validee' ? <span className="text-xs text-slate-600 dark:text-slate-300">Plus de 90 jours : ne s’annule plus</span> : null}
        </div>
        <ul className="mt-2 divide-y divide-slate-100 dark:divide-slate-800">
          {decisions.map((x) => <Decision key={x.id} d={x} />)}
        </ul>
      </Card>
    </section>
  );
}

function Decision({ d }: { d: DecisionJournal }) {
  const fiches = [
    d.contact_id !== null ? nomDeFiche('personne', d.contact_id, d.contact_nom) : null,
    d.entreprise_id !== null ? nomDeFiche('entreprise', d.entreprise_id, d.entreprise_nom) : null,
  ].filter((n): n is string => n !== null);
  const [premier = d.intitule ?? 'Contenu retiré', ...suite] = fiches;
  return (
    <li className="py-2 text-sm">
      <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
        <Pastille de={STATUTS[d.statut]} />
        <span className="font-medium break-words text-slate-900 dark:text-white">{premier}</span>
        {suite.length > 0 ? <span className="break-words text-slate-600 dark:text-slate-300">{suite.join(' · ')}</span> : null}
        <Link to="/contacts-a-valider/$transmissionId" params={{ transmissionId: String(d.id) }} className="inline-flex min-h-6 items-center text-xs underline">Transmission n° {d.id}</Link>
      </div>
      {d.gestes.length > 0 ? (
        <details className="mt-1">
          <summary className="min-h-6 cursor-pointer py-1 font-medium">{pluriel(d.gestes.length, 'geste', 'gestes')}</summary>
          <ul className="ml-4 list-disc">{d.gestes.map((g, i) => <Geste key={i} g={g} />)}</ul>
        </details>
      ) : null}
    </li>
  );
}

function Geste({ g }: { g: GesteJournal }) {
  const fiche = nomDeFiche(g.entite, g.entite_id, g.nom);
  return (
    <li className="py-0.5 break-words">
      {GESTES[g.geste] ?? 'Geste'} · {fiche}{g.champ !== null ? ` · ${libelleColonne(g.entite, g.champ)}` : ''}
      {!g.geste.startsWith('champ_') ? null : g.valeur_apres === null ? ' : valeur masquée' : <> : {g.valeur_avant ?? 'vide'} → <strong>{g.valeur_apres}</strong></>}
    </li>
  );
}
