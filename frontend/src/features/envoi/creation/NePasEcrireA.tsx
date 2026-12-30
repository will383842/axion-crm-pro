/** Étape 1 — « Ne pas écrire à » : les règles toujours appliquées, en une phrase, et les campagnes dont on écarte les destinataires. */
import type { ReactNode } from 'react';
import { useCampagnes } from '../campagnes/api';
import { useRegles } from '../conformite/composants/api';
import type { Saisie } from './saisie';

/** Les états dans lesquels une campagne a pu écrire à quelqu'un. */
const A_PU_ECRIRE = new Set(['programmee', 'en_cours', 'en_pause', 'terminee', 'arretee']);
const CHOIX_MAX = 20;

const delai = (n: number): string => (n === 0 ? 'aucun délai' : `au moins ${n.toLocaleString('fr-FR')} ${n > 1 ? 'jours' : 'jour'}`);

export function phraseDesRegles(entreprise: number | undefined, personne: number | undefined): string {
  const debut = 'La même campagne n’écrit jamais deux fois à une entreprise.';
  if (entreprise === undefined || personne === undefined) return `${debut} Un délai est aussi respecté entre deux campagnes différentes.`;
  if (entreprise === 0 && personne === 0) return `${debut} Aucun délai n’est demandé entre deux campagnes différentes.`;
  return `${debut} Entre deux campagnes différentes : ${delai(entreprise)} pour une entreprise, ${entreprise > 0 && personne > 0 ? delai(personne).replace('au moins ', '') : delai(personne)} pour une personne.`;
}

export function NePasEcrireA({
  saisie,
  modifier,
  brouillonId,
  children,
}: {
  saisie: Saisie;
  modifier: (patch: Partial<Saisie>) => void;
  brouillonId: string | null;
  /** Les autres exclusions de l'étape. */
  children?: ReactNode;
}) {
  const regles = useRegles();
  const campagnes = useCampagnes('');
  const choisies = saisie.exclureCampagnes;
  const connues = (campagnes.data?.data ?? []).map((c) => ({ id: String(c.id), nom: c.nom, statut: c.statut }));
  // Une campagne déjà choisie reste visible, même absente de la liste : sans cela, on ne pourrait plus la décocher.
  const absentes = campagnes.data === undefined ? [] : choisies.filter((id) => !connues.some((c) => c.id === id)).map((id) => ({ id, nom: 'Campagne absente de la liste' }));
  const choix = [...absentes, ...connues.filter((c) => c.id !== brouillonId && (A_PU_ECRIRE.has(c.statut) || choisies.includes(c.id)))];

  const basculer = (id: string, coche: boolean) => {
    modifier({ exclureCampagnes: coche ? [...choisies, id] : choisies.filter((x) => x !== id), exclureCampagnesModifie: true });
  };

  return (
    <fieldset className="mt-4 min-w-0 rounded-xl p-3 ring-1 ring-slate-200">
      <legend className="px-1 text-sm font-semibold text-slate-900">Ne pas écrire à</legend>
      <p className="text-sm text-slate-600">{phraseDesRegles(regles.data?.delai_entreprise_jours, regles.data?.delai_recontact_jours)}</p>
      {campagnes.isError ? (
        <p className="mt-2 text-sm text-rose-800">La liste des campagnes n’a pas pu être lue : rechargez la page pour en exclure.</p>
      ) : choix.length === 0 ? null : (
        <fieldset className="mt-3 min-w-0">
          <legend className="text-sm font-medium text-slate-900">Exclure aussi ceux qui ont reçu</legend>
          <div className="mt-1 max-h-52 overflow-y-auto">
            {choix.map(({ id, nom }) => {
              const coche = choisies.includes(id);
              return (
                <label key={id} className="flex min-h-11 items-center gap-2 text-sm text-slate-900">
                  <input
                    type="checkbox"
                    className="h-4 w-4 shrink-0 rounded border-slate-300 accent-[var(--color-produit)]"
                    checked={coche}
                    disabled={!coche && choisies.length >= CHOIX_MAX}
                    onChange={(e) => { basculer(id, e.target.checked); }}
                  />
                  <span className="min-w-0 break-words">{nom}</span>
                </label>
              );
            })}
          </div>
        </fieldset>
      )}
      {children}
    </fieldset>
  );
}
