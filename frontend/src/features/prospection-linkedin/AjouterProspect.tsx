/** A8 — ajouter un prospect à la main. Rien n'est envoyé à LinkedIn ; le serveur refuse les personnes opposées. */
import { useState, type FormEvent } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Button } from '@/components/ui';
import { ajouterProspect, refusDe, SOURCES } from './api';

const CHAMP = 'mt-1 h-9 w-full rounded-lg bg-white px-3 text-sm max-md:text-base text-slate-900 ring-1 ring-slate-200 focus:ring-2 focus:ring-slate-300 focus:outline-none';
const REFUS: Record<string, string> = {
  oppose: 'Cette personne s’est opposée : elle n’est pas ajoutée.',
  profil_invalide: 'Cette adresse n’est pas un profil LinkedIn.',
};

export function AjouterProspect({ cle }: { cle: readonly string[] }) {
  const qc = useQueryClient();
  const [ouvert, setOuvert] = useState(false);
  const [profil, setProfil] = useState('');
  const [source, setSource] = useState<string>(SOURCES[0].valeur);
  const [entreprise, setEntreprise] = useState('');
  const ajout = useMutation({
    mutationFn: ajouterProspect,
    onSuccess: () => {
      setProfil('');
      setEntreprise('');
      void qc.invalidateQueries({ queryKey: cle });
    },
  });
  if (!ouvert) return <Button variant="secondary" onClick={() => setOuvert(true)}>Ajouter un prospect</Button>;
  const envoyer = (e: FormEvent) => {
    e.preventDefault();
    if (profil.trim() === '' || ajout.isPending) return;
    ajout.mutate({ profil: profil.trim(), source, ...(entreprise.trim() ? { entreprise: entreprise.trim() } : {}) });
  };
  return (
    <form onSubmit={envoyer} className="max-w-md space-y-3 rounded-xl bg-white p-4 ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
      <label className="block text-sm text-slate-700 dark:text-slate-200">
        Adresse du profil LinkedIn
        <input className={CHAMP} value={profil} maxLength={300} onChange={(e) => setProfil(e.target.value)} />
      </label>
      <label className="block text-sm text-slate-700 dark:text-slate-200">
        Trouvé par
        <select className={CHAMP} value={source} onChange={(e) => setSource(e.target.value)}>
          {SOURCES.map((s) => <option key={s.valeur} value={s.valeur}>{s.libelle}</option>)}
        </select>
      </label>
      <label className="block text-sm text-slate-700 dark:text-slate-200">
        Entreprise (facultatif)
        <input className={CHAMP} value={entreprise} maxLength={200} onChange={(e) => setEntreprise(e.target.value)} />
      </label>
      {ajout.isError ? (
        <p role="alert" className="text-sm text-rose-700">{REFUS[refusDe(ajout.error) ?? ''] ?? 'Le prospect n’a pas été ajouté. Réessayez.'}</p>
      ) : null}
      {ajout.isSuccess ? (
        <p role="status" className="text-sm text-slate-700 dark:text-slate-200">{ajout.data.cree ? 'Prospect ajouté.' : 'Ce prospect était déjà enregistré.'}</p>
      ) : null}
      <div className="flex gap-2">
        <Button type="submit" disabled={profil.trim() === ''} loading={ajout.isPending}>Ajouter</Button>
        <Button type="button" variant="secondary" onClick={() => setOuvert(false)}>Fermer</Button>
      </div>
    </form>
  );
}
