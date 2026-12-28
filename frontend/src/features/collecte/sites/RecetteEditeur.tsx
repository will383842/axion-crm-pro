/** V4-14 — éditeur de recette à l'écran : formulaire vers « recette.v2 ». Enregistre par l'import existant (nouvelle version). */
import { useState } from 'react';
import { Button, Input, useAvantDePerdre, useFermetureRetenue } from '@/components/ui';
import { messageApiLisible } from '@/lib/api';
import { CHAMPS, DECODEURS, EXTRACTEURS, MODES, construireRecette, formDepuis, type Champ, type FormRecette } from './recetteForm';
import { libelleChemin } from './motsRecette';
import { useImportUnique } from './useImportUnique';

const LIB_MODE: Record<string, string> = { sitemap: 'Plan du site (sitemap)', pagination: 'Pages numérotées', listes: 'Pages de listes', api_json: 'Flux de données' };

export function RecetteEditeur({ id, domaine, courante, peutRegler, onFini }: { id: string; domaine: string; courante: unknown; peutRegler: boolean; onFini: () => void }) {
  const [f, setF] = useState<FormRecette>(() => formDepuis(courante));
  const maj = (p: Partial<FormRecette>) => setF((x) => ({ ...x, ...p }));
  const [depart] = useState(() => JSON.stringify(f));
  const saisie = useAvantDePerdre(JSON.stringify(f) !== depart);
  const enregistrer = useImportUnique(id, () => { saisie.oublier(); onFini(); });
  const retenue = useFermetureRetenue(enregistrer.isPending, saisie.garder(onFini), enregistrer.isPaused);
  const erreurs = (enregistrer.error as { response?: { data?: { erreurs?: Record<string, string> } } } | null)?.response?.data?.erreurs;
  const pagine = f.mode === 'pagination' || f.mode === 'api_json';
  return (
    <form aria-label="Éditeur de recette" className="space-y-3" onSubmit={(e) => { e.preventDefault(); enregistrer.importer(construireRecette(f, domaine, courante)); }}>
      <fieldset disabled={enregistrer.isPending} className="min-w-0 space-y-3">
      <label className="block text-sm font-medium">Moteur
        <select className="mt-1 block w-full rounded-lg border border-slate-300 p-2 text-base md:text-sm" value={f.moteur} onChange={(e) => maj({ moteur: e.target.value as FormRecette['moteur'] })}>
          <option value="http">Lecture simple (http)</option><option value="navigateur" disabled>Navigateur (pas encore utilisable)</option>
        </select>
      </label>
      {f.moteur === 'navigateur' ? <p role="note" className="text-sm text-amber-800">Avec le moteur « Navigateur », tout passage s’arrête aussitôt : choisissez « Lecture simple ».</p> : null}
      <label className="block text-sm font-medium">Découverte des fiches
        <select className="mt-1 block w-full rounded-lg border border-slate-300 p-2 text-base md:text-sm" value={f.mode} onChange={(e) => maj({ mode: e.target.value as FormRecette['mode'] })}>
          {MODES.map((m) => <option key={m} value={m}>{LIB_MODE[m]}</option>)}
        </select>
      </label>
      <label className="block text-sm font-medium">Adresse de départ<Input value={f.depart} onChange={(e) => maj({ depart: e.target.value })} /></label>
      <label className="block text-sm font-medium">Filtre des adresses (expression régulière, facultatif)<Input value={f.filtreUrl} onChange={(e) => maj({ filtreUrl: e.target.value })} /></label>
      {pagine ? (
        <fieldset className="space-y-2 rounded-lg border border-slate-200 p-3">
          <legend className="px-1 text-sm font-medium">Pagination</legend>
          {f.mode === 'pagination' ? <label className="block text-sm">Modèle d’adresse (contient {'{n}'})<Input value={f.modele} onChange={(e) => maj({ modele: e.target.value })} /></label> : null}
          <label className="block text-sm">Nombre de pages au plus<Input type="number" value={f.maxPages} onChange={(e) => maj({ maxPages: e.target.value })} /></label>
          <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={f.arretSiVide} onChange={(e) => maj({ arretSiVide: e.target.checked })} />S’arrêter à la première page vide</label>
        </fieldset>
      ) : null}
      <fieldset className="space-y-2 rounded-lg border border-slate-200 p-3">
        <legend className="px-1 text-sm font-medium">Champs de la fiche</legend>
        {CHAMPS.map((nom) => {
          const l = f.champs[nom] ?? { extracteur: 'css' as const, valeur: '', decodeur: '' };
          const set = (p: Partial<typeof l>) => maj({ champs: { ...f.champs, [nom]: { ...l, ...p } } });
          return (
            <div key={nom} className="grid grid-cols-1 gap-2 sm:grid-cols-[8rem_9rem_1fr_8rem]">
              <span className="self-center text-sm">{nom}</span>
              <select aria-label={`Méthode ${nom}`} className="rounded-lg border border-slate-300 p-2 text-base md:text-sm" value={l.extracteur} onChange={(e) => set({ extracteur: e.target.value as typeof l.extracteur })}>
                {EXTRACTEURS.map((x) => <option key={x} value={x}>{x}</option>)}
              </select>
              <Input aria-label={`Valeur ${nom}`} value={l.valeur} onChange={(e) => set({ valeur: e.target.value })} />
              <select aria-label={`Décodeur ${nom}`} className="rounded-lg border border-slate-300 p-2 text-base md:text-sm" value={l.decodeur} onChange={(e) => set({ decodeur: e.target.value })}>
                {DECODEURS.map((x) => <option key={x} value={x}>{x === '' ? 'aucun décodeur' : x}</option>)}
              </select>
            </div>
          );
        })}
      </fieldset>
      <fieldset className="space-y-2 rounded-lg border border-slate-200 p-3">
        <legend className="px-1 text-sm font-medium">Contrôle de la recette</legend>
        <div className="flex flex-wrap gap-3">
          {CHAMPS.map((nom: Champ) => (
            <label key={nom} className="flex items-center gap-1 text-sm">
              <input type="checkbox" checked={f.attendus.includes(nom)} onChange={(e) => maj({ attendus: e.target.checked ? [...f.attendus, nom] : f.attendus.filter((c) => c !== nom) })} />Attendu : {nom}
            </label>
          ))}
        </div>
        <label className="block text-sm">Seuil de casse (%)<Input type="number" value={f.seuil} onChange={(e) => maj({ seuil: e.target.value })} /></label>
      </fieldset>
      </fieldset>
      {erreurs ? <ul role="alert" className="text-sm text-rose-700">{Object.entries(erreurs).map(([c, m]) => <li key={c}>{libelleChemin(c)} : {m}</li>)}</ul>
        : enregistrer.isError ? <p role="alert" className="text-sm text-rose-700">{messageApiLisible(enregistrer.error) ?? 'La recette n’a pas pu être enregistrée.'}</p> : null}
      {retenue.avis}
      <div className="flex gap-2">
        <Button type="submit" disabled={!peutRegler} loading={enregistrer.isPending}>Enregistrer une nouvelle version</Button>
        <Button type="button" variant="secondary" onClick={retenue.fermer}>Annuler</Button>
      </div>
    </form>
  );
}
