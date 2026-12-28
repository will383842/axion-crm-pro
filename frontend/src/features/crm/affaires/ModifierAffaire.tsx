/**
 * Corriger le montant, la date de signature ou la chance d'une affaire (`PUT /crm/affaires/{id}`). Seuls les champs changés partent ;
 * si quelqu'un d'autre les a changés entre-temps, le serveur refuse et la saisie reste à l'écran.
 */
import { useState } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { Button, FicheModifieeAilleurs, Input, Modal, useAvantDePerdre, useFermetureRetenue } from '@/components/ui';
import { useUneFois } from '@/hooks/useUneFois';
import { estConflitDeVersion } from '@/lib/version';
import { CLE_AFFAIRES, erreursDeSaisie, messageRefus, nombreSaisi, useModifierAffaire, type ChampsModifies } from './api';
import { CHAMPS } from './CreerAffaire';
import type { Affaire, ReponseAffaires } from './etapes';

type Saisie = Record<'montant' | 'chance' | 'signature', string>;
const saisieDe = (a: Affaire): Saisie => ({ montant: a.montant === null ? '' : String(a.montant), chance: String(a.chance), signature: a.signature_prevue ?? '' });

export function ModifierAffaire({ affaire: ouverte, onFermer }: { affaire: Affaire; onFermer: () => void }) {
  const client = useQueryClient();
  // Figée à l'ouverture : une relecture pendant la saisie ne rajeunit pas la version envoyée.
  const [affaire, setAffaire] = useState(ouverte);
  const [saisie, setSaisie] = useState(() => saisieDe(ouverte));
  const uneFois = useUneFois();
  // Une date à moitié tapée vaut « vide » pour le navigateur : elle ne doit pas partir comme telle.
  const [dateIllisible, setDateIllisible] = useState(false);
  const dateLue = (e: { target: HTMLInputElement }) => { setDateIllisible(e.target.validity.badInput); };
  const modifier = useModifierAffaire(onFermer);

  const lue = saisieDe(affaire);
  const erreurs: Partial<Saisie> = { ...erreursDeSaisie(saisie), ...(dateIllisible ? { signature: 'Date incomplète.' } : {}) };
  const illisible = Object.keys(erreurs).length > 0;
  const champs: ChampsModifies = {
    ...(saisie.montant !== lue.montant && erreurs.montant === undefined ? { montant: nombreSaisi(saisie.montant) ?? null } : {}),
    ...(saisie.chance !== lue.chance && erreurs.chance === undefined ? { chance: nombreSaisi(saisie.chance) ?? null } : {}),
    ...(saisie.signature !== lue.signature ? { signature_prevue: saisie.signature || null } : {}),
  };
  const change = Object.keys(champs).length > 0;
  const aPerdre = useAvantDePerdre(change || illisible);
  const retenue = useFermetureRetenue(modifier.isPending, aPerdre.garder(onFermer), modifier.isPaused);

  const recharger = async () => {
    await client.refetchQueries({ queryKey: CLE_AFFAIRES, exact: true });
    const relue = client.getQueryData<ReponseAffaires>(CLE_AFFAIRES)?.data.find((a) => a.id === affaire.id);
    if (relue === undefined) return;
    setAffaire(relue);
    setSaisie(saisieDe(relue));
    modifier.reset();
  };

  return (
    <Modal
      open
      onClose={retenue.fermer}
      title="Modifier l’affaire"
      description={[affaire.entreprise, affaire.titre].filter(Boolean).join(' · ')}
      footer={
        <>
          <Button variant="secondary" onClick={retenue.fermer}>Annuler</Button>
          <Button
            variant="primary"
            disabled={!change || illisible}
            loading={modifier.isPending}
            onClick={() => uneFois.lancer(() => modifier.mutate({ affaire, champs }, { onSettled: () => uneFois.liberer() }))}
          >
            Enregistrer
          </Button>
        </>
      }
    >
      <fieldset disabled={modifier.isPending} className="grid min-w-0 gap-3 sm:grid-cols-2">
        {CHAMPS.map(({ cle, label, props }) => (cle === 'titre' ? null : (
          <label key={cle} className="flex flex-col gap-1 text-sm font-medium text-slate-700">
            {label}
            <Input {...props} value={saisie[cle]} invalid={erreurs[cle] !== undefined} onChange={(e) => { setSaisie({ ...saisie, [cle]: e.target.value }); if (cle === 'signature') dateLue(e); }} onBlur={cle === 'signature' ? dateLue : undefined} />
            {erreurs[cle] ? <span role="alert" className="text-sm font-normal text-rose-700">{erreurs[cle]}</span> : null}
          </label>
        )))}
      </fieldset>
      {estConflitDeVersion(modifier.error) ? (
        <div className="mt-3"><FicheModifieeAilleurs onRecharger={() => void recharger()} /></div>
      ) : modifier.isError ? (
        <p role="alert" className="mt-3 rounded-lg bg-rose-50 p-3 text-sm text-rose-800 ring-1 ring-rose-200">
          {messageRefus(modifier.error, 'L’affaire n’a pas pu être modifiée.', 'Regardez l’affaire avant de recommencer.')}
        </p>
      ) : null}
      {retenue.avis}
    </Modal>
  );
}
