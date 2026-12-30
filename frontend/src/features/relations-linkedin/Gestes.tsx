/**
 * Les gestes sur une relation : la rattacher à une entreprise, dire « c'est la même personne », ne plus la garder.
 * Jamais de fusion sans un clic ; « Ne plus garder » se confirme, car il ne se défait pas.
 */
import { useId, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Button, Confirmation, QueryErrorState, Skeleton } from '@/components/ui';
import { messageServeur } from '@/features/contacts/ajout-rapide/types';
import { ChoixEntreprise, type EntrepriseChoisie } from '@/features/crm-console/ChoixEntreprise';
import { direAutrePersonne, direMemePersonne, lireFichesAComparer, rattacher, retirer, type Fiche, type Motif, type Relation } from './api';

const nomDe = (r: Relation): string => `${r.prenom} ${r.nom}`.trim() || 'Nom non indiqué';

const SUR_LA_FICHE: Record<Fiche['profil'], string> = {
  aucun: 'Pas de lien de profil sur la fiche : il y sera ajouté.',
  meme: 'La fiche porte déjà ce profil.',
  autre: 'La fiche a déjà un autre lien : il sera gardé.',
};

const reponse = (e: unknown) => (e as { response?: { data?: { error?: string; doublons?: Fiche[] } } } | null)?.response?.data;

/** Toute réponse, bonne ou refusée, fait relire la liste : le serveur fait foi. */
function useGeste<V>(envoyer: (v: V) => Promise<unknown>, apres?: () => void) {
  const client = useQueryClient();
  return useMutation({
    mutationFn: envoyer,
    onSettled: () => {
      void client.invalidateQueries({ queryKey: ['crm', 'relations-linkedin'] });
    },
    onSuccess: () => apres?.(),
  });
}

function Refus({ erreur }: { erreur: unknown }) {
  if (!erreur) return null;
  return (
    <div role="alert" className="rounded-lg bg-rose-50 p-3 text-sm text-rose-800 ring-1 ring-rose-200">
      {messageServeur(erreur) ?? 'Le geste n’a pas pu se faire.'}
    </div>
  );
}

function FicheProposee({ fiche, occupe, onMeme }: { fiche: Fiche; occupe: boolean; onMeme: () => void }) {
  const nom = `${fiche.prenom} ${fiche.nom}`.trim();
  return (
    <li className="flex flex-col gap-1 rounded-lg bg-white p-3 ring-1 ring-slate-200">
      <span className="text-sm font-semibold text-slate-600">Fiche du CRM</span>
      <span className="break-words font-medium text-slate-900">{nom}</span>
      {fiche.organisation ? <span className="break-words text-slate-700">{fiche.organisation}</span> : null}
      {fiche.fonction ? <span className="break-words text-slate-700">{fiche.fonction}</span> : null}
      <span className="text-slate-600">{SUR_LA_FICHE[fiche.profil]}</span>
      <div>
        <Button size="sm" disabled={occupe} aria-label={`C’est la même personne (fiche ${nom})`} onClick={onMeme}>C’est la même personne</Button>
      </div>
    </li>
  );
}

export function Rattacher({ relation, onFermer }: { relation: Relation; onFermer: () => void }) {
  const [entreprise, setEntreprise] = useState<EntrepriseChoisie | null>(null);
  const [fonction, setFonction] = useState('');
  const idFonction = useId();
  const geste = useGeste((fusion: number | undefined) => rattacher(relation.id, {
    company_id: entreprise!.id,
    ...(fonction.trim() === '' ? {} : { fonction: fonction.trim() }),
    ...(fusion === undefined ? {} : { fusionner_avec: fusion }),
  }), onFermer);
  const proposees = reponse(geste.error)?.doublons ?? [];

  return (
    <div className="flex w-full flex-col gap-3 rounded-lg bg-slate-50 p-3">
      <p className="text-slate-700">Rattachée, cette personne devient un contact comme les autres : si une adresse e-mail lui est ajoutée plus tard, elle pourra recevoir vos campagnes, avec les protections habituelles.</p>
      <ChoixEntreprise valeur={entreprise} onChange={(e) => { setEntreprise(e); geste.reset(); }} disabled={geste.isPending} />
      <label htmlFor={idFonction} className="flex max-w-md flex-col gap-1 text-slate-700">
        Fonction (facultative)
        <input id={idFonction} value={fonction} maxLength={120} onChange={(e) => setFonction(e.target.value)}
          className="h-9 rounded-lg bg-white px-3 text-sm max-md:text-base text-slate-900 ring-1 ring-slate-200 focus:outline-none focus:ring-2 focus:ring-slate-300" />
      </label>
      <Refus erreur={geste.error} />
      {proposees.length > 0 ? (
        <ul className="grid gap-3 sm:grid-cols-2">
          {proposees.map((f) => <FicheProposee key={f.id} fiche={f} occupe={geste.isPending} onMeme={() => geste.mutate(f.id)} />)}
        </ul>
      ) : null}
      <div className="flex flex-wrap gap-2">
        <Button disabled={entreprise === null} loading={geste.isPending} onClick={() => geste.mutate(undefined)}>Rattacher à cette entreprise</Button>
        <Button variant="secondary" onClick={onFermer}>Fermer</Button>
      </div>
    </div>
  );
}

export function Comparer({ relation, onFermer }: { relation: Relation; onFermer: () => void }) {
  const fiches = useQuery({
    queryKey: ['crm', 'relations-linkedin', 'fiches', relation.id],
    queryFn: ({ signal }) => lireFichesAComparer(relation.id, signal),
  });
  const meme = useGeste((contact: number) => direMemePersonne(relation.id, contact), onFermer);
  const autre = useGeste((_: null) => direAutrePersonne(relation.id), onFermer);
  const occupe = meme.isPending || autre.isPending;

  return (
    <div className="flex w-full flex-col gap-3 rounded-lg bg-slate-50 p-3">
      {fiches.data === undefined ? (
        fiches.error ? <QueryErrorState error={fiches.error} contexte="les fiches à comparer" onRetry={() => void fiches.refetch()} />
          : <div role="status" aria-label="Chargement des fiches"><Skeleton className="h-24 w-full" /></div>
      ) : (
        <ul className="grid gap-3 sm:grid-cols-2">
          <li className="flex flex-col gap-1 rounded-lg bg-white p-3 ring-1 ring-slate-200">
            <span className="text-sm font-semibold text-slate-600">Votre relation</span>
            <span className="break-words font-medium text-slate-900">{nomDe(relation)}</span>
            {relation.lien !== null ? (
              <a href={relation.lien} target="_blank" rel="noopener noreferrer" className="font-medium text-produit underline">Ouvrir son profil</a>
            ) : <span className="text-slate-600">Pas de lien de profil</span>}
          </li>
          {fiches.data.fiches.map((f) => <FicheProposee key={f.id} fiche={f} occupe={occupe} onMeme={() => meme.mutate(f.id)} />)}
        </ul>
      )}
      {fiches.data !== undefined && fiches.data.fiches.length === 0 ? (
        <p className="text-slate-700">{fiches.data.presse ? 'Une fiche presse porte le même nom.' : 'Aucune fiche de contact ne porte plus ce nom.'}</p>
      ) : null}
      <Refus erreur={meme.error ?? autre.error} />
      <div className="flex flex-wrap gap-2">
        <Button variant="secondary" loading={autre.isPending} disabled={occupe} onClick={() => autre.mutate(null)}>Ce n’est pas elle</Button>
        <Button variant="ghost" onClick={onFermer}>Fermer</Button>
      </div>
    </div>
  );
}

const MOTIFS: Array<{ valeur: Motif; libelle: string; suite: string }> = [
  { valeur: 'ne_plus_garder', libelle: 'Je ne veux plus la garder', suite: 'Si sa fiche porte ce profil, plus aucun message ne lui sera envoyé.' },
  { valeur: 'opposition', libelle: 'Cette personne s’y est opposée', suite: 'L’adresse e-mail et le numéro de sa fiche sont aussi fermés, partout. Une fiche sans adresse ni profil est retirée de vos contacts.' },
];

export function NePlusGarder({ relation, onFermer }: { relation: Relation; onFermer: () => void }) {
  const [motif, setMotif] = useState<Motif>('ne_plus_garder');
  const [erreur, setErreur] = useState<unknown>(null);
  const geste = useGeste((m: Motif) => retirer(relation.id, m).catch((e: unknown) => { setErreur(e); throw e; }), onFermer);

  if (erreur) {
    return (
      <div className="flex w-full flex-col gap-2">
        <Refus erreur={erreur} />
        <div><Button variant="secondary" onClick={onFermer}>Fermer</Button></div>
      </div>
    );
  }

  return (
    <Confirmation titre={`Ne plus garder ${nomDe(relation)} ?`} libelle="Ne plus garder" enCours={geste.isPending} horsLigne={geste.isPaused}
      onConfirmer={() => geste.mutate(motif)} onFermer={onFermer}
      description="Elle sera retirée de vos relations et ne reviendra pas, même avec un nouveau fichier. Ce geste ne se défait pas.">
      <fieldset className="flex flex-col gap-2">
        <legend className="sr-only">Pourquoi</legend>
        {MOTIFS.map((m) => (
          <label key={m.valeur} className="flex items-start gap-2">
            <input type="radio" name="motif" className="mt-1" checked={motif === m.valeur} onChange={() => setMotif(m.valeur)} />
            <span>{m.libelle}</span>
          </label>
        ))}
      </fieldset>
      <p>{MOTIFS.find((m) => m.valeur === motif)!.suite}</p>
    </Confirmation>
  );
}
