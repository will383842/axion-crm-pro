/**
 * MC-07 — « Contacts à valider » (E-34) : les contacts transmis par les apporteurs, décidés par le propriétaire. Rien n'entre dans une fiche sans lui.
 * Aucun filtre, tri, compte ni classement par apporteur (garde MC-09 côté serveur).
 */
import { useState } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Link } from '@tanstack/react-router';
import { Button, Card, EmptyState, RelecturePerdue } from '@/components/ui';
import { ConsoleGate } from '@/features/crm-console/ConsoleGate';
import { Pagination } from '@/features/companies/components/Pagination';
import { useEtatListe, usePageBornee } from '@/hooks/useEtatListe';
import { CLE, PAR_PAGE, lireFile, moduleEteint } from './api';
import { Cadre, Chargement, LectureManquee, Pastille } from './Cadre';
import { LotModale } from './LotModale';
import { PRISE_PAR_LOT, sansDoute } from './lot';
import { ACTIONS, EFFACEMENT_DANS_LE_CARNET, STATUTS, TYPES, enAttente, pluriel, quand, type LigneAValider } from './types';

export function ContactsAValiderPage() {
  return <ConsoleGate><Liste /></ConsoleGate>;
}

const nomDe = (l: LigneAValider): string => l.personne ?? l.entreprise ?? `Contenu retiré (n° ${l.id})`;

function Liste() {
  const qc = useQueryClient();
  const { etat: { statut, type }, page, filtrer, allerPage } = useEtatListe({ statut: '', type: '' }, { permis: { statut: ['', ...Object.keys(STATUTS)], type: ['', ...Object.keys(TYPES)] } });
  const [choix, setChoix] = useState<{ vue: string; ids: ReadonlySet<number> }>({ vue: '', ids: new Set() });
  const [lot, setLot] = useState<Array<{ id: number; nom: string }> | null>(null);

  const liste = useQuery({ queryKey: [...CLE, 'file', statut, type, page], queryFn: () => lireFile({ statut, type }, page), retry: false, gcTime: 0 });
  const r = liste.data;
  const lignes = r?.data ?? [];
  // Module éteint : chaque choix de filtre relancerait un appel refusé.
  const eteint = moduleEteint(liste.error);
  const derniere = r ? Math.max(1, Math.ceil(r.meta.total / PAR_PAGE)) : undefined;
  usePageBornee(page, derniere, allerPage);

  // La sélection ne vaut que pour la vue affichée, et pour des lignes encore là et sans doute.
  const vue = `${statut}|${type}|${page}`;
  const lotables = lignes.filter(sansDoute);
  const choisies = lotables.filter((l) => choix.vue === vue && choix.ids.has(l.id)).slice(0, PRISE_PAR_LOT);
  const choisir = (ids: Iterable<number>): void => { setChoix({ vue, ids: new Set(ids) }); };
  const plein = choisies.length >= PRISE_PAR_LOT;
  const prises = lotables.slice(0, PRISE_PAR_LOT);

  return (
    <Cadre actif="liste" eteint={eteint} sousTitre="Transmis par les apporteurs. Rien n’entre dans vos fiches sans votre accord.">
      {eteint ? null : <div className="mb-3 grid grid-cols-2 gap-2 sm:flex">
        <Filtre libelle="Statut" valeur={statut} tout="En attente" options={Object.entries(STATUTS).map(([k, [t]]) => [k, t])} onChange={(v) => { filtrer({ statut: v }); }} />
        <Filtre libelle="Type" valeur={type} tout="Tous" options={Object.entries(TYPES)} onChange={(v) => { filtrer({ type: v }); }} />
      </div>}

      {liste.isPending ? <Chargement quoi="des contacts à valider" />
        : r === undefined || r === null ? <LectureManquee error={liste.error} contexte="les contacts à valider" onRetry={() => { void liste.refetch(); }} />
          : (
            <>
              {liste.isRefetchError ? <RelecturePerdue onRetry={() => { void liste.refetch(); }} /> : null}
              {lignes.length === 0 ? (
                page > (derniere ?? 1) ? <Chargement quoi="de la dernière page" />
                  : statut !== '' || type !== '' ? <EmptyState title="Aucune ligne pour ce filtre" description="Changez le statut ou le type." />
                    : <EmptyState title="Rien à valider" description="Quand un apporteur transmettra un contact, il apparaîtra ici." />
              ) : (
                <>
                  {prises.length > 0 ? (
                    <label className="mb-2 inline-flex min-h-11 cursor-pointer items-center gap-3 px-4 text-sm">
                      <input type="checkbox" className="h-5 w-5" checked={choisies.length === prises.length} onChange={(e) => { choisir(e.target.checked ? prises.map((l) => l.id) : []); }} />
                      Tout choisir sur cette page ({prises.length})
                    </label>
                  ) : null}
                  <Card padding="none">
                    <ul aria-label="Contacts à valider" className="divide-y divide-slate-100 dark:divide-slate-800">
                      {lignes.map((l) => {
                        const prise = choisies.includes(l);
                        return (
                          <li key={l.id} className="flex items-center gap-1 px-2 py-2">
                            {sansDoute(l) ? (
                              <span className="flex h-11 w-11 shrink-0 items-center justify-center self-start md:self-center">
                                <input
                                  type="checkbox"
                                  className="h-5 w-5"
                                  aria-label={`Choisir ${nomDe(l)}`}
                                  checked={prise}
                                  disabled={plein && !prise}
                                  onChange={(e) => { choisir(e.target.checked ? [...choisies.map((c) => c.id), l.id] : choisies.filter((c) => c !== l).map((c) => c.id)); }}
                                />
                              </span>
                            ) : <span className="w-11 shrink-0" />}
                            <div className="flex min-w-0 flex-1 flex-col gap-1 md:flex-row md:items-center md:justify-between md:gap-3">
                            <div className="min-w-0">
                              <Link to="/contacts-a-valider/$transmissionId" params={{ transmissionId: String(l.id) }} className="inline-block py-1 font-medium text-slate-900 underline-offset-2 break-words hover:underline dark:text-white">{nomDe(l)}</Link>
                              <div className="text-xs text-slate-600 break-words dark:text-slate-300">{l.personne !== null && l.entreprise !== null ? `${l.entreprise} · ` : ''}reçu le {quand(l.recu_le)}</div>
                            </div>
                            <div className="flex flex-wrap items-center gap-2 md:shrink-0 md:justify-end">
                              {l.candidats > 0 ? <span className="text-xs text-slate-600 dark:text-slate-300">{pluriel(l.candidats, 'fiche proche', 'fiches proches')}</span> : null}
                              {l.alerte === EFFACEMENT_DANS_LE_CARNET ? <Pastille de={['Effacement à vérifier', 'warning']} /> : null}
                              <Pastille de={!enAttente(l.statut) ? STATUTS[l.statut] : l.type === 'media' ? ['Média : refus seulement', 'warning'] : l.statut === 'a_arbitrer' ? STATUTS.a_arbitrer : ACTIONS[l.action_proposee]} />
                            </div>
                            </div>
                          </li>
                        );
                      })}
                    </ul>
                  </Card>
                </>
              )}
              <Pagination page={page} lastPage={derniere ?? 1} total={r.meta.total} onChange={allerPage} />
              {choisies.length > 0 ? (
                <div role="region" aria-label="Sélection" className="sticky bottom-3 z-10 mt-3 flex flex-wrap items-center justify-between gap-2 rounded-2xl bg-white px-4 py-3 shadow-[var(--shadow-popover)] ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-700">
                  <strong role="status" className="text-sm">{pluriel(choisies.length, 'ligne choisie', 'lignes choisies')}</strong>
                  <span className="flex flex-wrap gap-2">
                    <Button variant="ghost" className="max-md:h-11" onClick={() => { choisir([]); }}>Tout enlever</Button>
                    <Button className="max-md:h-11" onClick={() => { setLot(choisies.map((l) => ({ id: l.id, nom: nomDe(l) }))); }}>Valider le lot</Button>
                  </span>
                </div>
              ) : null}
            </>
          )}
      {lot !== null ? <LotModale lignes={lot} onFermer={() => { setLot(null); choisir([]); void qc.invalidateQueries({ queryKey: CLE }); }} /> : null}
    </Cadre>
  );
}

function Filtre({ libelle, valeur, tout, options, onChange }: { libelle: string; valeur: string; tout: string; options: Array<[string, string]>; onChange: (v: string) => void }) {
  return (
    <label className="flex min-w-0 flex-col gap-1 text-sm">
      {libelle}
      <select value={valeur} onChange={(e) => { onChange(e.target.value); }} className="h-11 w-full rounded-lg bg-white px-3 text-sm text-slate-900 ring-1 ring-slate-300 focus:outline-none focus:ring-2 focus:ring-produit md:h-9 dark:bg-slate-900 dark:text-white dark:ring-slate-700">
        <option value="">{tout}</option>
        {options.map(([v, t]) => <option key={v} value={v}>{t}</option>)}
      </select>
    </label>
  );
}
