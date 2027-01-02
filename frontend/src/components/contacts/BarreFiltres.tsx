import { useId, useState } from 'react';
import { Search, SlidersHorizontal } from 'lucide-react';
import { Button, Input, cn } from '@/components/ui';
import { useMesPermissions } from '@/lib/permissions';
import type { Filtre, Filtres, Presence } from './types';

interface Props {
  recherche: { cle: string; label: string; placeholder: string };
  enLigne: Filtre[]; presences?: Presence[]; groupes?: { titre: string; filtres: Filtre[] }[];
  etat: Filtres; neutre: Filtres; filtrer: (v: Filtres) => void;
}

const CHAMP = 'h-11 w-full rounded-lg bg-white px-2.5 text-base md:text-sm text-slate-900 ring-1 ring-slate-200 md:h-10';

function Champ({ filtre: f, valeur, changer }: { filtre: Filtre; valeur: string; changer: (v: string) => void }) {
  const id = useId();
  return (
    <div className="min-w-0 md:min-w-36">
      <label htmlFor={id} className="mb-1 block text-sm font-medium text-slate-700">{f.libelle}</label>
      {f.genre === 'choix' ? (
        <select id={id} className={CHAMP} value={valeur} onChange={(e) => { changer(e.target.value); }} aria-describedby={f.aide ? `${id}-aide` : undefined}>
          {f.options?.map((o) => <option key={o.value} value={o.value}>{o.nombre === undefined ? o.label : `${o.label} (${o.nombre.toLocaleString('fr-FR')})`}</option>)}
        </select>
      ) : (
        <input id={id} type={f.genre === 'date' ? 'date' : 'text'} maxLength={120} className={CHAMP} value={valeur} onChange={(e) => { changer(e.target.value); }} aria-describedby={f.aide ? `${id}-aide` : undefined} />
      )}
      {f.aide ? <p id={`${id}-aide`} className="mt-1 text-sm text-slate-600">{f.aide}</p> : null}
    </div>
  );
}

export function BarreFiltres({ recherche, enLigne, presences = [], groupes = [], etat, neutre, filtrer }: Props) {
  const [ouvert, setOuvert] = useState(false);
  const [tous, setTous] = useState(false);
  const id = useId();
  const sansCoordonnees = useMesPermissions().refuse('voirCoordonnees');
  const montrables = <F extends { coordonnee?: true; visible?: boolean }>(l: F[]) => l.filter((f) => f.visible !== false && !(sansCoordonnees && f.coordonnee));
  const avoir = montrables<Presence>(presences);
  const blocs = groupes.map((g) => ({ ...g, filtres: montrables(g.filtres) })).filter((g) => g.filtres.length > 0);
  const champ = (f: Filtre) => <Champ key={f.cle} filtre={f} valeur={etat[f.cle] ?? ''} changer={(v) => { filtrer({ [f.cle]: v }); }} />;
  return (
    <div className="mb-3 flex flex-wrap items-end gap-2.5">
      <div className="min-w-0 flex-1 md:max-w-xs">
        <label htmlFor={id} className="sr-only mb-1 block text-sm font-medium text-slate-700 md:not-sr-only">{recherche.label}</label>
        <Input id={id} type="search" maxLength={120} className="[&_input]:h-11 md:[&_input]:h-10" iconLeft={<Search className="h-4 w-4" aria-hidden />} placeholder={recherche.placeholder} value={etat[recherche.cle] ?? ''} onChange={(e) => { filtrer({ [recherche.cle]: e.target.value }); }} />
      </div>
      {/* Au téléphone, tout passe dans un panneau ; au-delà, la ligne reste visible. */}
      <Button variant="secondary" size="lg" className={cn('md:order-last md:h-10', blocs.length === 0 && 'md:hidden')} iconLeft={<SlidersHorizontal className="h-4 w-4" aria-hidden />} aria-expanded={ouvert} aria-controls={`${id}-plus`} onClick={() => { setOuvert((o) => !o); }}>
        <span className="md:hidden">Filtres</span>
        <span className="hidden md:inline">Plus de filtres</span>
      </Button>
      <div className={cn('w-full flex-wrap items-end gap-2.5 md:flex md:w-auto', ouvert ? 'flex' : 'hidden')}>
        {montrables(enLigne).map(champ)}
        {avoir.length > 0 ? (
          <div role="group" aria-label="Il doit avoir">
            <span aria-hidden className="mb-1 block text-sm font-medium text-slate-700">Il doit avoir</span>
            <div className="flex flex-wrap gap-2">
              {avoir.map((p) => {
                const actif = etat[p.cle] === p.valeur;
                return (
                  <button key={p.cle} type="button" aria-pressed={actif} onClick={() => { filtrer({ [p.cle]: actif ? (neutre[p.cle] ?? '') : p.valeur }); }}
                    className={cn('inline-flex h-11 items-center gap-1.5 rounded-lg px-3 text-sm font-medium md:h-10', actif ? 'bg-slate-900 text-white' : 'bg-slate-100 text-slate-900 hover:bg-slate-200')}>
                    <p.icone className="h-4 w-4" aria-hidden />{p.libelle}
                  </button>
                );
              })}
            </div>
          </div>
        ) : null}
      </div>
      <div id={`${id}-plus`} className={cn('order-last w-full rounded-2xl bg-slate-100 p-4', !(ouvert && blocs.length > 0) && 'hidden')}>
        <div className="grid gap-x-8 gap-y-4 md:grid-cols-2">
          {(tous ? blocs : blocs.slice(0, 2)).map((g) => (
            <fieldset key={g.titre} className="min-w-0">
              <legend className="mb-2 text-sm font-extrabold">{g.titre}</legend>
              <div className="grid gap-3">{g.filtres.map(champ)}</div>
            </fieldset>
          ))}
        </div>
        {!tous && blocs.length > 2 ? <Button variant="ghost" className="mt-3 max-md:h-11" onClick={() => { setTous(true); }}>Montrer les autres filtres</Button> : null}
      </div>
    </div>
  );
}
