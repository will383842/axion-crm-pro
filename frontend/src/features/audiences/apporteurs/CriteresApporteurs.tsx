/** V2-14b — critères combinables des apporteurs, et leur compte. Des nombres seulement : jamais une fiche, aucun envoi. */
import { useEffect, useRef, useState } from 'react';
import { Button, Input, Skeleton } from '@/components/ui';
import { motifApporteurs, useCompteApporteurs, useRegistreCriteres, type CritereApporteur, type Segment } from './criteres';

const ETIQUETTE = 'flex flex-col gap-1 text-xs font-semibold text-slate-600 dark:text-slate-300';

function Valeur({ critere, valeur, changer }: { critere: CritereApporteur; valeur: unknown; changer: (v: unknown) => void }) {
  // La saisie brute est gardée ici : « 38, » doit rester tel quel pendant la frappe.
  const [liste, setListe] = useState(() => (Array.isArray(valeur) ? valeur.join(', ') : ''));
  const bornes = (typeof valeur === 'object' && valeur !== null ? valeur : {}) as Record<string, string | number>;

  if (critere.type === 'booleen') {
    return (
      <label className={ETIQUETTE}>
        {critere.libelle}
        <select className="h-9 rounded-lg border border-slate-300 bg-white px-2 text-base md:text-sm dark:bg-slate-900" value={valeur === false ? 'non' : 'oui'} onChange={(e) => { changer(e.target.value === 'oui'); }}>
          <option value="oui">Oui</option>
          <option value="non">Non</option>
        </select>
      </label>
    );
  }
  if (critere.type === 'liste') {
    return (
      <label className={ETIQUETTE}>
        {critere.libelle} (séparés par des virgules)
        <Input
          value={liste}
          maxLength={500}
          onChange={(e) => {
            setListe(e.target.value);
            changer(e.target.value.split(',').map((v) => v.trim()).filter((v) => v !== ''));
          }}
        />
      </label>
    );
  }
  const dates = critere.type === 'dates';
  return (
    <fieldset className="flex flex-wrap gap-2">
      <legend className="mb-1 text-xs font-semibold text-slate-600 dark:text-slate-300">{critere.libelle}</legend>
      {(dates ? [['du', 'du'], ['au', 'au']] : [['min', 'au moins'], ['max', 'au plus']]).map(([cle = '', mot = '']) => (
        <label key={cle} className={ETIQUETTE}>
          {mot}
          <Input
            aria-label={`${critere.libelle} : ${mot}`}
            type={dates ? 'date' : 'number'}
            min={dates ? undefined : 0}
            className="w-40"
            value={bornes[cle] ?? ''}
            onChange={(e) => {
              const suite = { ...bornes };
              if (e.target.value === '') delete suite[cle];
              else suite[cle] = dates ? e.target.value : Number(e.target.value);
              changer(suite);
            }}
          />
        </label>
      ))}
    </fieldset>
  );
}

export function CriteresApporteurs({ segment, changer }: { segment: Segment; changer: (s: Segment) => void }) {
  const choisis = Object.keys(segment.criteres);
  const [ouvert, setOuvert] = useState(choisis.length > 0);
  const registre = useRegistreCriteres(ouvert);

  // Clavier : après un ajout ou un retrait, le bouton utilisé disparaît ; le focus va au critère ajouté, sinon à la liste des critères.
  const zone = useRef<HTMLDivElement>(null);
  const aFocaliser = useRef<string | null>(null);
  useEffect(() => {
    if (aFocaliser.current === null || zone.current === null) return;
    const cible = zone.current.querySelector<HTMLElement>(`[data-critere="${aFocaliser.current}"] :is(input, select)`);
    if (cible === null) return;
    aFocaliser.current = null;
    cible.focus();
  });

  if (!ouvert) {
    return (
      <Button type="button" variant="secondary" onClick={() => { aFocaliser.current = 'ajout'; setOuvert(true); }}>
        + Ajouter un critère apporteur
      </Button>
    );
  }
  if (registre.isError) {
    return (
      <div role="alert" className="space-y-2 text-sm text-red-700 dark:text-red-400">
        <p>{motifApporteurs(registre.error)}</p>
        <Button type="button" variant="secondary" onClick={() => { void registre.refetch(); }}>Réessayer</Button>
      </div>
    );
  }
  if (registre.data === undefined) return <Skeleton className="h-10 w-full" />;
  if (registre.data.length === 0) return <p className="text-sm text-slate-600">Aucun critère n’est disponible.</p>;

  const critere = (nom: string) => registre.data.find((c) => c.nom === nom);
  const avecPeriode = choisis.some((n) => critere(n)?.periode === true);

  return (
    <div ref={zone} className="space-y-3">
      {choisis.map((nom) => {
        const c = critere(nom);
        if (c === undefined) return null;
        return (
          <div key={nom} data-critere={nom} className="flex flex-wrap items-end gap-2 rounded-xl bg-slate-50 p-3 ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-700">
            <Valeur critere={c} valeur={segment.criteres[nom]} changer={(v) => { changer({ ...segment, criteres: { ...segment.criteres, [nom]: v } }); }} />
            <Button
              type="button"
              variant="ghost"
              size="sm"
              aria-label={`Retirer le critère ${c.libelle}`}
              onClick={() => {
                const suite = { ...segment.criteres };
                delete suite[nom];
                aFocaliser.current = 'ajout';
                changer({ ...segment, criteres: suite });
              }}
            >
              Retirer
            </Button>
          </div>
        );
      })}

      <label data-critere="ajout" className={ETIQUETTE}>
        Ajouter un critère
        <select
          className="h-9 max-w-md rounded-lg border border-slate-300 bg-white px-2 text-base md:text-sm dark:bg-slate-900"
          value=""
          onChange={(e) => {
            const c = critere(e.target.value);
            if (c === undefined) return;
            aFocaliser.current = c.nom;
            const initial = c.type === 'booleen' ? true : c.type === 'liste' ? [] : {};
            changer({ ...segment, criteres: { ...segment.criteres, [c.nom]: initial } });
          }}
        >
          <option value="">Choisir…</option>
          {registre.data.filter((c) => !choisis.includes(c.nom)).map((c) => (
            <option key={c.nom} value={c.nom}>{c.libelle}</option>
          ))}
        </select>
      </label>

      {avecPeriode ? (
        <fieldset className="flex flex-wrap gap-2">
          <legend className="mb-1 text-xs font-semibold text-slate-600 dark:text-slate-300">Période des ventes</legend>
          {(['du', 'au'] as const).map((cle) => (
            <label key={cle} className={ETIQUETTE}>
              {cle}
              <Input aria-label={`Période ${cle}`} type="date" className="w-44" value={segment.periode[cle]} onChange={(e) => { changer({ ...segment, periode: { ...segment.periode, [cle]: e.target.value } }); }} />
            </label>
          ))}
        </fieldset>
      ) : null}
    </div>
  );
}

export function CompteurApporteurs({ segment }: { segment: Segment }) {
  const q = useCompteApporteurs(segment);
  return (
    <div role="status" aria-live="polite" className="rounded-xl bg-slate-50 p-3 text-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-700" data-testid="compte-apporteurs">
      {q.isError ? (
        <p className="text-red-700 dark:text-red-400">{motifApporteurs(q.error)}</p>
      ) : q.data === undefined ? (
        <Skeleton className="h-5 w-48" />
      ) : (
        <>
          <p>
            <strong>{q.data.compte.toLocaleString('fr-FR')}</strong> apporteur(s) au contrat
            {q.data.compte === 0 ? ' : personne à qui écrire.' : '.'}
          </p>
          {q.data.compte > 0 && q.data.avertissement !== null ? <p className="mt-1 text-amber-800 dark:text-amber-300">Moins de 10 destinataires : l’avertissement sera journalisé.</p> : null}
        </>
      )}
    </div>
  );
}
