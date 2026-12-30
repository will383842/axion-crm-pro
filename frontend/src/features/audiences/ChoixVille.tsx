/** « Ville ou code postal », puis « Dans un rayon de… km » (vide : la ville seule). */
import { useEffect, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { X } from 'lucide-react';
import { Button } from '@/components/ui';
import { Input } from '@/components/ui/Input';
import { chercherCommunes, useLieux } from './lieux';

const KM_MAX = 100;

export function ChoixVille({ commune, km, onChange }: { commune: string; km: number; onChange: (commune: string, km: number) => void }) {
  const [saisie, setSaisie] = useState('');
  const [terme, setTerme] = useState('');
  useEffect(() => {
    const t = setTimeout(() => setTerme(saisie.trim()), 250);
    return () => clearTimeout(t);
  }, [saisie]);
  const recherche = useQuery({
    queryKey: ['communes', 'recherche', terme],
    queryFn: ({ signal }) => chercherCommunes(terme, signal),
    enabled: terme.length >= 2 && commune === '',
  });
  const critere = commune === '' ? [] : [km > 0 ? { field: 'autour_de', op: 'eq', value: { commune, km } } : { field: 'commune', op: 'in', value: [commune] }];
  const lieux = useLieux({ all: critere });
  const phrase = lieux[km > 0 ? `${commune}:${km}` : commune];
  const nomSeul = useLieux({ all: commune === '' ? [] : [{ field: 'commune', op: 'in', value: [commune] }] })[commune];

  if (commune === '') {
    return (
      <div className="space-y-2">
        <label className="block space-y-1 text-sm font-medium text-slate-800 dark:text-slate-200">
          Ville ou code postal
          <Input value={saisie} onChange={(e) => setSaisie(e.target.value)} placeholder="ex : Lyon, 69001" autoComplete="off" />
        </label>
        {recherche.isError ? <p role="alert" className="text-sm text-rose-700">Recherche indisponible. Réessayez.</p> : null}
        {recherche.data !== undefined && recherche.data.length === 0 ? <p className="text-sm text-slate-600">Aucune commune trouvée.</p> : null}
        {recherche.data !== undefined && recherche.data.length > 0 ? (
          <ul aria-label="Communes proposées" className="max-h-56 overflow-y-auto rounded-lg ring-1 ring-slate-200">
            {recherche.data.map((c) => (
              <li key={c.code}>
                <button
                  type="button"
                  className="flex min-h-9 w-full items-center justify-between gap-2 px-3 py-1.5 text-left text-sm text-slate-800 hover:bg-slate-100 dark:text-slate-200"
                  onClick={() => { setSaisie(''); setTerme(''); onChange(c.code, km); }}
                >
                  <span>{c.nom}</span>
                  <span className="text-slate-600">{c.codes_postaux.slice(0, 3).join(', ')}{c.codes_postaux.length > 3 ? '…' : ''}</span>
                </button>
              </li>
            ))}
          </ul>
        ) : null}
      </div>
    );
  }

  return (
    <div className="space-y-2">
      <div className="flex flex-wrap items-center gap-2 text-sm text-slate-800 dark:text-slate-200">
        <span className="font-medium">Ville : {nomSeul ?? 'commune choisie'}</span>
        <Button type="button" variant="ghost" size="sm" iconLeft={<X className="h-3.5 w-3.5" />} onClick={() => onChange('', 0)}>Retirer la ville</Button>
      </div>
      <label className="flex flex-wrap items-center gap-2 text-sm font-medium text-slate-800 dark:text-slate-200">
        Dans un rayon de
        <span className="inline-block w-24">
          <Input
            type="number"
            min={1}
            max={KM_MAX}
            aria-label="Rayon en kilomètres"
            value={km > 0 ? String(km) : ''}
            onChange={(e) => onChange(commune, Math.min(KM_MAX, Math.max(0, Math.trunc(Number(e.target.value)) || 0)))}
          />
        </span>
        km
      </label>
      <p role="status" aria-label="Lieu visé" className="text-sm text-slate-700 dark:text-slate-300">
        {km > 0 ? phrase ?? 'Calcul du rayon…' : 'Sans rayon : la ville seule.'}
      </p>
    </div>
  );
}
