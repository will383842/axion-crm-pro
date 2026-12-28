/**
 * V2-14 — segments de CONTACTS (commerciaux collectés) avec choix du canal (E-16).
 * Canaux : e-mail, SMS (préparé : aucun envoi) et appel (liste seulement : « appels plus tard », aucun appel n'est passé).
 * L'aperçu ne montre que des nombres, jamais une fiche ni une donnée personnelle ; les opposés sont exclus du compte.
 * « Créer » reste inactif tant que le compte n'est pas connu et positif, avec son motif à l'écran.
 */
import { useState } from 'react';
import { useMutation } from '@tanstack/react-query';
import { toast } from 'sonner';
import { Button, Card, Input, useAvantDePerdre } from '@/components/ui';
import { api, messageApiLisible } from '@/lib/api';
import { useCleDeGeste } from '@/hooks/useCleDeGeste';

export type CanalSegment = 'email' | 'sms' | 'appel';

export interface ApercuSegment {
  canal: CanalSegment;
  compte: number;
  exclus: number;
  correspondants: number;
  partiel: boolean;
  prepare: boolean;
  appels_plus_tard: boolean;
}

const CANAUX: { valeur: CanalSegment; libelle: string }[] = [
  { valeur: 'email', libelle: 'E-mail' },
  { valeur: 'sms', libelle: 'SMS (préparé)' },
  { valeur: 'appel', libelle: 'Appel (plus tard)' },
];

/** Le motif qui grise « Créer », ou null si la création est possible. */
export function motifCreationInactive(nom: string, apercu: ApercuSegment | null): string | null {
  if (nom.trim() === '') return 'Donnez un nom au segment.';
  if (apercu === null) return 'Lancez l’aperçu pour connaître le nombre de contacts.';
  if (apercu.compte === 0) return 'Aucun contact ne correspond : un segment vide ne se crée pas.';
  return null;
}

function liste(texte: string): string[] {
  return texte.split(',').map((v) => v.trim()).filter((v) => v !== '');
}

export function SegmentContactsCarte() {
  const [canal, setCanal] = useState<CanalSegment>('email');
  const [departements, setDepartements] = useState('');
  const [regions, setRegions] = useState('');
  const [nom, setNom] = useState('');
  const [apercu, setApercu] = useState<ApercuSegment | null>(null);

  const corps = () => ({
    canal,
    criteres: {
      ...(liste(departements).length > 0 ? { departement: liste(departements) } : {}),
      ...(liste(regions).length > 0 ? { region: liste(regions) } : {}),
    },
  });
  const voir = useMutation({
    mutationFn: async () => (await api.post<{ data: ApercuSegment }>('/prospects-segments/apercu', corps())).data.data,
    onSuccess: setApercu,
  });
  const geste = useCleDeGeste();
  const ecran = JSON.stringify([canal, departements, regions, nom]);
  const [enregistre, setEnregistre] = useState(ecran);
  useAvantDePerdre(ecran !== enregistre);
  const creer = useMutation({
    // Figé à l'envoi : ce qui est tapé pendant l'attente n'est pas enregistré.
    onMutate: () => ecran,
    mutationFn: async () => {
      const segment = { ...corps(), nom: nom.trim() };
      return (await api.post<{ data: { id: string } }>('/prospects-segments', segment, geste.pour(segment))).data.data;
    },
    // Double clic : deux réponses pour un seul segment (même clé), donc un seul message.
    onSuccess: (s, _v, envoye) => { setEnregistre(envoye); toast.success('Segment créé.', { id: `segment-contacts-${s.id}` }); },
  });
  const motif = motifCreationInactive(nom, apercu);
  const erreur = voir.error ?? creer.error;
  const change = () => setApercu(null); // un critère a bougé : l'ancien aperçu ne vaut plus

  return (
    <Card padding="md" className="mt-6 space-y-4" data-testid="segment-contacts">
      <div>
        <h2 className="text-base font-semibold">Segment de contacts</h2>
        <p className="text-sm text-slate-500 dark:text-slate-400">Les commerciaux repérés par la collecte, par canal. Aucun message ne part d’ici.</p>
      </div>

      <fieldset className="flex flex-wrap gap-4">
        <legend className="mb-1 text-xs font-semibold text-slate-600 dark:text-slate-300">Canal</legend>
        {CANAUX.map((c) => (
          <label key={c.valeur} className="flex items-center gap-2 text-sm">
            <input type="radio" name="canal-segment" checked={canal === c.valeur} onChange={() => { setCanal(c.valeur); change(); }} />
            {c.libelle}
          </label>
        ))}
      </fieldset>

      {canal === 'appel' && (
        <p role="note" className="rounded-md bg-amber-50 p-3 text-sm text-amber-900 dark:bg-amber-950 dark:text-amber-100">
          Les appels viendront plus tard : ce segment constitue une liste, aucun appel n’est passé.
        </p>
      )}
      {canal === 'sms' && (
        <p role="note" className="rounded-md bg-slate-50 p-3 text-sm text-slate-700 dark:bg-slate-900 dark:text-slate-200">
          Le SMS est préparé pour plus tard : aucun compte SMS, aucun envoi.
        </p>
      )}

      <div className="flex flex-wrap gap-3">
        <label className="flex flex-col gap-1 text-xs font-semibold text-slate-600 dark:text-slate-300">
          Départements (séparés par des virgules)
          <Input aria-label="Départements" value={departements} maxLength={100} placeholder="38, 69" onChange={(e) => { setDepartements(e.target.value); change(); }} className="w-56" />
        </label>
        <label className="flex flex-col gap-1 text-xs font-semibold text-slate-600 dark:text-slate-300">
          Régions (séparées par des virgules)
          <Input aria-label="Régions" value={regions} maxLength={200} onChange={(e) => { setRegions(e.target.value); change(); }} className="w-64" />
        </label>
        <label className="flex flex-col gap-1 text-xs font-semibold text-slate-600 dark:text-slate-300">
          Nom du segment
          <Input aria-label="Nom du segment" value={nom} maxLength={200} onChange={(e) => setNom(e.target.value)} className="w-64" />
        </label>
      </div>

      {apercu !== null && (
        <p data-testid="apercu-segment" className="text-sm">
          <strong>{apercu.compte}</strong> {apercu.compte > 1 ? 'contacts joignables' : 'contact joignable'} par ce canal
          {apercu.exclus > 0 ? ` — ${apercu.exclus} ${apercu.exclus > 1 ? 'exclus' : 'exclu'} (opposés, effacés ou sans ce canal)` : ''}
          {apercu.partiel ? ' — compte partiel (très grand segment)' : ''}.
        </p>
      )}
      {erreur !== null && <p role="alert" className="text-sm text-red-700 dark:text-red-400">{messageApiLisible(erreur) ?? 'Action impossible pour le moment.'}</p>}

      <div className="flex flex-wrap items-center gap-3">
        <Button type="button" variant="secondary" loading={voir.isPending} onClick={() => voir.mutate()}>Aperçu</Button>
        <Button type="button" disabled={motif !== null || creer.isPending} onClick={() => creer.mutate()}>Créer le segment de contacts</Button>
        {motif !== null && <span className="text-sm text-slate-500">{motif}</span>}
      </div>
    </Card>
  );
}
