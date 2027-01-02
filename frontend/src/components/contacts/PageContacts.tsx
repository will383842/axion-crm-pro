/** Le gabarit commun des listes de contacts : cases, recherche et filtres, liste ou tableau, aperçu. */
import { useEffect, useRef, useState, type ReactNode } from 'react';
import { Link } from '@tanstack/react-router';
import { Button, CompaniesTableSkeleton, EmptyState, PageHeader, QueryErrorState, RelecturePerdue, SegmentedControl, cn } from '@/components/ui';
import { useMedia } from '@/hooks/useMedia';
import { Apercu } from './Apercu';
import { BarreFiltres } from './BarreFiltres';
import { Cases } from './Cases';
import { caseActive, filtresChoisis, sansFiltres } from './filtres';
import { ListeFiches } from './ListeFiches';
import { Pastilles } from './Pastilles';
import { TableauFiches } from './TableauFiches';
import type { Canal, Canaux, Case, Colonne, Filtre, Filtres, Lecture, Ligne, Presence, Ton } from './types';

export interface PageContactsProps<T> {
  title: string; subtitle: string; parent?: { libelle: string; to: string }; ton: Ton; nom: { un: string; des: string; feminin?: boolean };
  actions?: ReactNode; onglets?: ReactNode; avant?: ReactNode;
  cases: Case[]; clesCase: string[];
  etat: Filtres; neutre: Filtres; filtrer: (v: Filtres) => void;
  recherche: { cle: string; label: string; placeholder: string };
  enLigne: Filtre[]; presences?: Presence[]; groupes?: { titre: string; filtres: Filtre[] }[];
  tri?: { cle: string; options: { value: string; label: string }[] };
  vues?: ReactNode; lecture: Lecture<T>;
  ligne: (l: T) => Ligne; canaux?: (l: T) => Canaux; ordreCanaux?: Canal[];
  colonnes: Colonne<T>[]; apercu: (l: T, fermer: () => void) => ReactNode;
  selection?: { cles: ReadonlySet<string>; max: number; changer: (c: ReadonlySet<string>) => void; selectionnable?: (l: T) => boolean; barre: ReactNode };
  bref?: ReactNode; videSansFiltre: { titre: string; texte: string };
}

export function PageContacts<T>(p: PageContactsProps<T>) {
  const { lecture, etat, neutre, filtrer, selection, tri } = p;
  const [vue, setVue] = useState<'liste' | 'tableau'>('liste');
  const [choisie, setChoisie] = useState<string | null>(null);
  const [aCocher, setACocher] = useState(false);
  const large = useMedia('(min-width: 1101px)', false);

  // La sélection ne survit pas à un changement de filtre : on n'agit jamais sur des fiches qu'on ne voit plus. Le tri et la page la gardent.
  const filtres = JSON.stringify(Object.keys(neutre).filter((k) => k !== tri?.cle).map((k) => etat[k] ?? ''));
  const avant = useRef(filtres);
  useEffect(() => {
    if (avant.current === filtres) return;
    avant.current = filtres;
    selection?.changer(new Set());
    // eslint-disable-next-line react-hooks/exhaustive-deps -- seulement quand les filtres changent
  }, [filtres]);

  const ouverte = lecture.lignes.find((l) => p.ligne(l).cle === choisie);
  // Une ligne sortie de la liste est oubliée : son aperçu ne revient pas seul prendre le focus pendant la frappe.
  if (choisie !== null && !ouverte) setChoisie(null);
  const cadre = useRef<HTMLDivElement>(null);
  /** Ferme l'aperçu et rend le focus à la ligne qui l'avait ouvert. */
  const fermer = () => {
    [...(cadre.current?.querySelectorAll<HTMLElement>('[data-ligne]') ?? [])].find((b) => b.dataset.ligne === choisie)?.focus();
    setChoisie(null);
  };
  const enFenetre = !large || vue === 'tableau';
  const vide = lecture.lignes.length === 0;
  const tous = [...p.enLigne, ...(p.groupes ?? []).flatMap((g) => g.filtres)];
  const gardees = [...(caseActive(p.cases, p.clesCase, etat, neutre) ? p.clesCase : []), ...(tri ? [tri.cle] : [])];
  const filtree = (etat[p.recherche.cle] ?? '') !== '' || filtresChoisis(tous, p.presences ?? [], gardees, etat, neutre).length > 0;
  const dansUneCase = p.clesCase.some((k) => (etat[k] ?? '') !== (neutre[k] ?? ''));

  const coche = selection && aCocher ? (l: T) => {
    const { cle } = p.ligne(l);
    const cochee = selection.cles.has(cle);
    return {
      cochee,
      // Les anciennes lignes restent affichées le temps de relire : on n'agit pas sur elles.
      interdite: lecture.precedent || (!cochee && (selection.cles.size >= selection.max || selection.selectionnable?.(l) === false)),
      basculer: () => { const suite = new Set(selection.cles); if (!suite.delete(cle)) suite.add(cle); selection.changer(suite); },
    };
  } : undefined;

  const pagination = lecture.pagination;
  const total = lecture.total === null ? '…' : lecture.total.toLocaleString('fr-FR');
  const e = p.nom.feminin ? 'e' : '';
  const fiches = { lignes: lecture.lignes, ligne: p.ligne, choisie, choisir: setChoisie, coche };

  let corps: ReactNode;
  if (vide && lecture.erreur != null) corps = <QueryErrorState error={lecture.erreur} contexte="la liste" onRetry={lecture.recharger} />;
  else if (vide && lecture.chargement) corps = <CompaniesTableSkeleton rows={6} />;
  else if (vide && filtree) {
    corps = <EmptyState title="Aucun résultat avec ces filtres" description="Essayez avec moins de filtres." action={<Button variant="secondary" onClick={() => { filtrer(sansFiltres(neutre, gardees)); }}>Enlever les filtres</Button>} />;
  } else if (vide && dansUneCase) corps = <EmptyState title="Rien dans cet ensemble" description="Choisissez une autre case." />;
  else if (vide) corps = <EmptyState title={p.videSansFiltre.titre} description={p.videSansFiltre.texte} />;
  else {
    corps = vue === 'liste'
      ? <ListeFiches {...fiches} canaux={p.canaux} ordreCanaux={p.ordreCanaux} />
      : <TableauFiches {...fiches} colonnes={p.colonnes} />;
  }

  return (
    <div data-ton={p.ton}>
      <PageHeader subtitle={p.subtitle} actions={p.actions} title={p.parent ? (
        <><Link to={p.parent.to as never} className="font-semibold text-slate-600 hover:underline">{p.parent.libelle}</Link> <span aria-hidden className="text-slate-500">›</span> {p.title}</>
      ) : p.title} />
      {p.onglets}
      {p.avant}
      <Cases cases={p.cases} clesCase={p.clesCase} etat={etat} neutre={neutre} filtrer={filtrer} />
      <BarreFiltres recherche={p.recherche} enLigne={p.enLigne} presences={p.presences ?? []} groupes={p.groupes ?? []} etat={etat} neutre={neutre} filtrer={filtrer} />
      <Pastilles filtres={tous} presences={p.presences ?? []} cases={p.cases} clesCase={p.clesCase} etat={etat} neutre={neutre} filtrer={filtrer} garder={tri ? [tri.cle] : []} />

      <div className="mb-3 flex flex-wrap items-center gap-2.5">
        <p data-testid="compte" role="status" className="mr-auto text-lg font-bold">
          <span className="text-2xl font-extrabold text-produit">{total}</span> {lecture.total !== null && lecture.total <= 1 ? p.nom.un : p.nom.des}
          {lecture.calculeLe ? <span className="ml-2 text-sm font-normal text-slate-600">nombre du {new Date(lecture.calculeLe).toLocaleDateString('fr-FR')}{lecture.aRelire ? ', recalcul en cours' : ''}</span> : null}
        </p>
        {p.vues}
        {tri ? (
          <select aria-label="Trier par" className="h-11 rounded-lg bg-white px-2.5 text-base md:text-sm ring-1 ring-slate-200 md:h-10" value={etat[tri.cle] ?? ''} onChange={(ev) => { filtrer({ [tri.cle]: ev.target.value }); }}>
            {tri.options.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
          </select>
        ) : null}
        {selection ? (
          <Button variant="secondary" size="lg" className="md:h-10" aria-pressed={aCocher} onClick={() => { if (aCocher) selection.changer(new Set()); setACocher(!aCocher); }}>
            {aCocher ? 'Terminer la sélection' : 'Sélectionner'}
          </Button>
        ) : null}
        <SegmentedControl<'liste' | 'tableau'> options={[{ id: 'liste', label: 'Liste' }, { id: 'tableau', label: 'Tableau' }]} value={vue} onChange={(v) => { setVue(v); if (v === 'tableau') setChoisie(null); }} className="max-md:[&_button]:min-h-11" />
      </div>

      {selection && selection.cles.size > 0 ? (
        <div className="mb-3 flex flex-wrap items-center gap-3 rounded-xl bg-slate-100 p-3">
          <span role="status" className="text-sm font-semibold">
            {selection.cles.size} sélectionné{e}{selection.cles.size > 1 ? 's' : ''}{selection.cles.size >= selection.max ? ` (maximum atteint : ${selection.max})` : ''}
          </span>
          {selection.barre}
        </div>
      ) : null}
      {lecture.avis ? (
        <p role="status" className={cn('mb-3 rounded-lg px-3 py-2 text-sm', lecture.avis.ton === 'attention' ? 'bg-amber-50 text-amber-900' : 'bg-slate-100 text-slate-900')}>{lecture.avis.message}</p>
      ) : null}
      {!vide && lecture.erreur != null ? <RelecturePerdue onRetry={lecture.recharger} /> : null}

      <div className={cn(ouverte && !enFenetre && 'grid grid-cols-[minmax(0,1fr)_21rem] items-start gap-4')}>
        <div ref={cadre} className={cn('min-w-0', lecture.precedent && 'opacity-60')} aria-busy={lecture.precedent}>
          {corps}
          {pagination.genre === 'curseur' ? pagination.rendre : !vide && (pagination.page > 1 || pagination.suite) ? (
            <nav aria-label="Pages" className="mt-3 flex flex-wrap items-center justify-center gap-3">
              <Button variant="secondary" size="lg" disabled={pagination.page <= 1} onClick={() => { pagination.aller(pagination.page - 1); }}>Page précédente</Button>
              <span className="text-sm">Page {pagination.page}{pagination.derniere === null ? '' : ` / ${pagination.derniere}`}</span>
              <Button variant="secondary" size="lg" disabled={!pagination.suite} onClick={() => { pagination.aller(pagination.page + 1); }}>Page suivante</Button>
            </nav>
          ) : null}
          {p.bref ? <div className="mt-3 text-sm text-slate-600">{p.bref}</div> : null}
        </div>
        {ouverte ? (
          <Apercu key={p.ligne(ouverte).cle} ligne={p.ligne(ouverte)} enFenetre={enFenetre} fermer={fermer}>
            {p.apercu(ouverte, fermer)}
          </Apercu>
        ) : null}
      </div>
    </div>
  );
}
