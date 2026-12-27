/** Corriger ce qui a été transmis avant de valider. Un champ vidé n'est pas repris ; ce qui a été reçu reste conservé côté serveur. */
import { useEffect, useRef, useState, type FormEvent } from 'react';
import { Button, Card, useAvantDePerdre } from '@/components/ui';
import { CHAMPS, type Entite, type TransmissionDetail, type Valeurs } from './types';

export type Corrections = Partial<Record<Entite, Valeurs>>;
const FIXES = new Set(['siren', 'siret']);

function faute(cle: string, v: string): string {
  if (v === '' && (cle === 'nom' || cle === 'denomination')) return 'Ce nom est obligatoire.';
  if (cle === 'email' && v !== '' && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v)) return 'Adresse e-mail incorrecte.';
  if (cle === 'site_web' && v !== '' && !/^https?:\/\//i.test(v)) return 'Commencez par https://';
  return '';
}

export function Correction({ transmis, depart, onGarder, onAbandonner }: { transmis: NonNullable<TransmissionDetail['transmis']>; depart: Corrections; onGarder: (c: Corrections) => void; onAbandonner: () => void }) {
  const [saisie, setSaisie] = useState<Record<string, string>>({});
  const [fautes, setFautes] = useState<Record<string, string>>({});
  const formulaire = useRef<HTMLFormElement>(null);
  const recu = (entite: Entite, cle: string): string => transmis[entite]?.[cle] ?? '';
  const lire = (entite: Entite, cle: string): string => {
    const corrigee = depart[entite]?.[cle];
    return saisie[`${entite}.${cle}`] ?? (corrigee === undefined ? recu(entite, cle) : corrigee ?? '');
  };
  const entites = (['entreprise', 'personne'] as const).filter((e) => transmis[e] !== null);
  const aPerdre = useAvantDePerdre(Object.entries(saisie).some(([champ, v]) => {
    const [entite, cle] = champ.split('.') as [Entite, string];
    const corrigee = depart[entite]?.[cle];
    return v !== (corrigee === undefined ? recu(entite, cle) : corrigee ?? '');
  }));

  useEffect(() => { formulaire.current?.querySelector<HTMLInputElement>('input:not([readonly])')?.focus(); }, []);

  const garder = (ev: FormEvent): void => {
    ev.preventDefault();
    const neuves: Record<string, string> = {};
    const corrections: Corrections = {};
    for (const entite of entites) {
      for (const { cle } of CHAMPS[entite]) {
        if (FIXES.has(cle)) continue;
        const v = lire(entite, cle).trim();
        const f = faute(cle, v);
        if (f !== '') neuves[`${entite}.${cle}`] = f;
        if (v !== recu(entite, cle)) corrections[entite] = { ...corrections[entite], [cle]: v === '' ? null : v };
      }
    }
    setFautes(neuves);
    const [premiere] = Object.keys(neuves);
    if (premiere !== undefined) formulaire.current?.querySelector<HTMLInputElement>(`[name="${premiere}"]`)?.focus();
    else onGarder(corrections);
  };

  return (
    <form ref={formulaire} noValidate onSubmit={garder} aria-label="Corriger ce qui a été transmis" className="flex flex-col gap-4">
      <p className="text-sm text-slate-600 dark:text-slate-300">Un champ vidé n’est pas repris. Ce qui a été reçu reste conservé.</p>
      {entites.map((entite) => (
        <Card key={entite}>
          <fieldset className="grid min-w-0 gap-3 md:grid-cols-2">
            <legend className="mb-3 font-semibold text-slate-900 dark:text-white">{entite === 'entreprise' ? 'Entreprise' : 'Personne'}</legend>
            {CHAMPS[entite].filter(({ cle }) => !FIXES.has(cle) || recu(entite, cle) !== '').map(({ cle, libelle, max }) => {
              const nom = `${entite}.${cle}`;
              const f = fautes[nom];
              return (
                <div key={cle} className="min-w-0">
                  <label htmlFor={nom} className="mb-1 block text-sm font-medium">{libelle}{FIXES.has(cle) ? ' (non modifiable)' : ''}</label>
                  <input
                    id={nom}
                    name={nom}
                    type={cle === 'email' ? 'email' : 'text'}
                    autoComplete="off"
                    maxLength={max}
                    readOnly={FIXES.has(cle)}
                    value={lire(entite, cle)}
                    onChange={(e) => { setSaisie((s) => ({ ...s, [nom]: e.target.value })); }}
                    aria-invalid={f !== undefined}
                    aria-describedby={f === undefined ? undefined : `${nom}-faute`}
                    className="h-11 w-full rounded-lg bg-white px-3 text-sm text-slate-900 ring-1 ring-slate-300 read-only:bg-slate-100 focus:outline-none focus:ring-2 focus:ring-produit md:h-9 dark:bg-slate-900 dark:text-white dark:ring-slate-700"
                  />
                  {f !== undefined ? <p id={`${nom}-faute`} className="mt-1 text-sm text-rose-700 dark:text-rose-300">{f}</p> : null}
                </div>
              );
            })}
          </fieldset>
        </Card>
      ))}
      <div className="flex flex-wrap gap-2">
        <Button type="submit" className="max-md:h-11">Garder ces corrections</Button>
        <Button type="button" variant="ghost" className="max-md:h-11" onClick={aPerdre.garder(onAbandonner)}>Abandonner</Button>
      </div>
    </form>
  );
}
