import { useId, useRef, useState, type FormEvent } from 'react';
import { Send } from 'lucide-react';
import { Button } from '@/components/ui';
import { GESTE_PERDU, reponsePerdue } from '@/lib/api';
import { messageErreur } from '../../infrastructure/composants/format';
import { GESTE_HORS_LIGNE } from './libelles';
import { HorsLigne, useRaccourcis, useRepondre } from './requetes';

/** « Répondre » : même fil, même boîte. Réponses rapides, attribution à un collègue. */
export function FormulaireReponse({ id, partie = false, onEnvoyee }: { id: string; /** La réponse a quitté la liste : l'envoi se confirme. */ partie?: boolean; onEnvoyee?: () => void }) {
  const idTexte = useId();
  const idCollegue = useId();
  const [corps, setCorps] = useState('');
  const [raccourciId, setRaccourciId] = useState<string | undefined>(undefined);
  const [collegue, setCollegue] = useState('');
  const [aConfirmer, setAConfirmer] = useState(false);
  /** Les boutons de la confirmation disparaissent avec elle : le clavier repart du formulaire. */
  const formulaire = useRef<HTMLFormElement>(null);
  const fermerConfirmation = () => { setAConfirmer(false); formulaire.current?.focus(); };
  const raccourcis = useRaccourcis();
  const repondre = useRepondre();

  function soumettre(e: FormEvent) {
    e.preventDefault();
    if (partie) setAConfirmer(true);
    else envoyer();
  }
  function envoyer() {
    if (corps.trim() === '') return;
    repondre.mutate(
      { id, corps: corps.trim(), ...(raccourciId ? { raccourci_id: raccourciId } : {}), attribuer_a: collegue === '' ? null : collegue },
      {
        onSuccess: () => {
          setCorps('');
          setRaccourciId(undefined);
          onEnvoyee?.();
        },
      },
    );
  }

  return (
    <form ref={formulaire} tabIndex={-1} onSubmit={soumettre} className="space-y-3 outline-none" aria-label="Répondre dans le même fil">
      <p className="text-xs text-slate-500">Même fil, même boîte</p>
      <div role="group" aria-label="Réponses rapides" className="flex flex-wrap gap-2">
        {(raccourcis.data?.data ?? []).map((r) => (
          <button
            key={r.id}
            type="button"
            onClick={() => {
              setCorps(r.corps);
              setRaccourciId(r.id);
            }}
            className="inline-flex min-h-9 items-center rounded-full bg-white px-3 text-xs font-medium text-slate-700 ring-1 ring-slate-200 hover:bg-slate-50 max-md:min-h-11"
          >
            {r.nom}
          </button>
        ))}
      </div>
      <div className="flex flex-col gap-1">
        <label htmlFor={idTexte} className="text-xs font-medium text-slate-600">
          Votre réponse
        </label>
        <textarea
          id={idTexte}
          value={corps}
          onChange={(e) => setCorps(e.target.value)}
          rows={4}
          className="w-full rounded-lg bg-white p-3 text-sm text-slate-900 ring-1 ring-slate-200 focus:outline-none focus:ring-2 focus:ring-produit"
        />
      </div>
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div className="flex min-w-0 flex-col gap-1">
          <label htmlFor={idCollegue} className="text-xs font-medium text-slate-600">
            Attribuer à
          </label>
          <select
            id={idCollegue}
            value={collegue}
            onChange={(e) => setCollegue(e.target.value)}
            className="h-9 rounded-lg bg-white px-3 text-sm text-slate-900 ring-1 ring-slate-200 max-md:h-11"
          >
            <option value="">Moi</option>
            {(raccourcis.data?.collegues ?? []).map((c) => (
              <option key={c.id} value={c.nom}>
                {c.nom}
              </option>
            ))}
          </select>
        </div>
        <Button type="submit" variant="secondary" className="max-md:h-11" iconLeft={<Send className="h-4 w-4" aria-hidden />} loading={repondre.isPending} disabled={corps.trim() === ''}>
          Envoyer la réponse
        </Button>
      </div>
      {aConfirmer && partie ? (
        <div role="alert" className="space-y-3 rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
          <p>Rien n’est encore parti. Cette réponse n’est plus dans la liste : quelqu’un l’a peut-être déjà traitée. Envoyer votre message quand même ?</p>
          <div className="flex flex-wrap gap-2">
            <Button type="button" variant="secondary" className="max-md:h-11" onClick={fermerConfirmation}>Ne pas envoyer</Button>
            <Button type="button" className="max-md:h-11" onClick={() => { fermerConfirmation(); envoyer(); }}>Envoyer quand même</Button>
          </div>
        </div>
      ) : null}
      {repondre.isError ? (
        <p role="alert" className="text-sm text-rose-700">
          {repondre.error instanceof HorsLigne ? GESTE_HORS_LIGNE : reponsePerdue(repondre.error)
            ? `${GESTE_PERDU} Regardez les échanges ci-dessus avant de recommencer : votre réponse pourrait partir deux fois.`
            : messageErreur(repondre.error, 'La réponse n’a pas pu partir. Rien n’est perdu : réessayez dans un instant.')}
        </p>
      ) : null}
    </form>
  );
}
