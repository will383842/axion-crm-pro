/** Une fiche candidate, champ par champ. À 360 px, chaque valeur porte son libellé ; en large, les colonnes ont un titre (et le lecteur d'écran garde le libellé). */
import { Pastille } from './Cadre';
import { CHAMPS, EFFETS, type ChampCompare, type Entite } from './types';

function explication(c: ChampCompare, protegee: boolean): string {
  if (c.effet === 'laisse') {
    if (c.champ === 'personne.telephone') return 'Ce numéro ne sera pas écrit. Le reste l’est.';
    if (c.champ === 'personne.email') return 'Cette adresse ne sera pas écrite. Le reste l’est.';
    return c.champ === 'personne.nom' || c.champ === 'personne.prenom' ? 'Le nom d’une fiche ne change jamais ici.' : 'La fiche garde sa valeur.';
  }
  if (c.effet === 'bloquant') return 'La fiche porte une autre valeur : la validation sera refusée.';
  if (c.effet === 'conflit') return `${protegee ? 'Fiche protégée. ' : ''}Sans votre accord, la valeur transmise devient une proposition.`;
  return '';
}

const GRILLE = 'md:grid md:grid-cols-[7rem_minmax(0,1fr)_minmax(0,1fr)_minmax(0,1fr)_7.5rem] md:gap-x-3';

export function Comparaison({ entite, champs, protegee, acceptes, onAccepter }: { entite: Entite; champs: ChampCompare[]; protegee: boolean; acceptes: ReadonlySet<string>; onAccepter: (champ: string, pris: boolean) => void }) {
  const libelle = (champ: string): string => CHAMPS[entite].find((c) => `${entite}.${c.cle}` === champ)?.libelle ?? champ;
  const valeur = (titre: string, v: string | null, fort = false) => (
    <span className="block break-words">
      <span className="inline-block min-w-20 text-xs text-slate-600 md:sr-only dark:text-slate-300">{titre} : </span>
      {v === null ? <span className="text-slate-600 dark:text-slate-300">vide</span> : <span className={fort ? 'font-semibold' : ''}>{v}</span>}
    </span>
  );
  return (
    <div className="mt-3 text-sm">
      <div aria-hidden="true" className={`hidden ${GRILLE} pb-1 text-xs text-slate-600 dark:text-slate-300`}><span>Champ</span><span>Avant</span><span>Transmis</span><span>Après</span><span /></div>
      <ul className="divide-y divide-slate-100 border-t border-slate-100 dark:divide-slate-800 dark:border-slate-800">
        {champs.map((c) => {
          const pris = c.effet === 'conflit' && acceptes.has(c.champ);
          const texte = pris ? '' : explication(c, protegee);
          return (
            <li key={c.champ} className={`py-2 ${GRILLE}`}>
              <span className="font-semibold">{libelle(c.champ)}</span>
              {valeur('Avant', c.avant)}
              {valeur('Transmis', c.transmis)}
              {valeur('Après', pris ? c.transmis : c.apres, true)}
              <span className="mt-1 block md:mt-0 md:text-right"><Pastille de={pris ? ['Sera remplacé', 'success'] : EFFETS[c.effet]} /></span>
              {texte !== '' || c.effet === 'conflit' ? (
                <div className="text-xs text-slate-600 md:col-span-4 md:col-start-2 dark:text-slate-300">
                  {texte}
                  {c.effet === 'conflit' ? (
                    <label className="flex min-h-11 cursor-pointer items-center gap-2 text-sm text-slate-900 md:min-h-8 dark:text-white">
                      <input type="checkbox" className="h-5 w-5" checked={pris} onChange={(e) => { onAccepter(c.champ, e.target.checked); }} />
                      Prendre la valeur transmise<span className="sr-only"> : {libelle(c.champ)}</span>
                    </label>
                  ) : null}
                </div>
              ) : null}
            </li>
          );
        })}
      </ul>
    </div>
  );
}
