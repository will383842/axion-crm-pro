import { useState } from 'react';
import { Button, Modal, useFermetureRetenue } from '@/components/ui';
import { useMesPermissions } from '@/lib/permissions';
import { EXTENSION_SANS_DROIT, STOP_SANS_DROIT, etatEntreprise, nomComplet, type Reponse } from './libelles';
import { useDetailReponse } from './requetes';

export interface ModaleStopProps {
  reponse: Reponse;
  ouverte: boolean;
  /** STOP déjà classé : la fenêtre ne sert plus qu'à l'étendre à l'organisation. */
  deja?: boolean;
  enCours: boolean;
  /** L'envoi attend la connexion : rien n'est parti. */
  horsLigne?: boolean;
  erreur?: string | null;
  onAnnuler: () => void;
  onConfirmer: (touteOrganisation: boolean) => void;
}

/** Confirmation du STOP : mise à l'écart des envois, données gardées, jamais de suppression. */
export function ModaleStop({ reponse, ouverte, deja = false, enCours, horsLigne = false, erreur = null, onAnnuler, onConfirmer }: ModaleStopProps) {
  const [organisation, setOrganisation] = useState(false);
  const retenue = useFermetureRetenue(enCours, onAnnuler, horsLigne);
  // Une ligne de la liste ne dit rien de l'entreprise tant qu'elle n'est pas un STOP : le détail le dit.
  const detail = useDetailReponse(ouverte && reponse.extension_stop === undefined ? String(reponse.id) : null);
  const extension = reponse.extension_stop ?? detail.data?.reponse.extension_stop;
  const entreprise = extension?.organisation ?? reponse.organisation;
  // D11 : sans le droit, la consigne tout de suite, et aucun geste que le serveur refuserait.
  if (useMesPermissions().refuse('gererEspace')) {
    return (
      <Modal open={ouverte} onClose={onAnnuler} title={deja ? 'Étendre ce STOP : à faire par le propriétaire' : `STOP de ${nomComplet(reponse)} : prévenez le propriétaire`}
        footer={<Button variant="secondary" className="max-md:h-11" onClick={onAnnuler}>Fermer</Button>}>
        <p role="alert" className="text-sm font-medium text-rose-700">{deja ? EXTENSION_SANS_DROIT : STOP_SANS_DROIT}</p>
        <p className="mt-2 break-words text-sm text-slate-700">Adresse : {reponse.de}</p>
      </Modal>
    );
  }
  // Une case cochée ne disparaît jamais ; tant que le serveur n'a rien dit, l'organisation affichée suffit.
  const proposer = !deja && (organisation || (extension && extension.etat !== 'inconnu' ? extension.etat === 'possible' : Boolean(reponse.organisation)));
  return (
    <Modal
      open={ouverte}
      onClose={retenue.fermer}
      title={deja ? `Étendre le STOP de ${nomComplet(reponse)} à toute l’organisation ?` : `Mettre ${nomComplet(reponse)} à l’écart des envois ?`}
      description={deja
        ? 'Les campagnes n’écriront plus à cette entreprise. Le STOP de la personne reste enregistré ; aucune autre personne n’est inscrite au registre d’opposition. Rien n’est supprimé.'
        : 'L’adresse est inscrite au registre d’opposition et les relances sont annulées. Les données sont conservées : rien n’est supprimé.'}
      footer={
        <>
          <Button variant="secondary" className="max-md:h-11" onClick={retenue.fermer}>
            Annuler
          </Button>
          <Button variant="destructive" className="max-md:h-11" loading={enCours} onClick={() => onConfirmer(deja || organisation)}>
            {deja ? 'Étendre à toute l’organisation' : 'Confirmer le STOP'}
          </Button>
        </>
      }
    >
      {deja ? <p className="text-sm font-semibold text-slate-900">{entreprise}</p> : null}
      {proposer ? (
        <label className="flex items-start gap-2 text-sm text-slate-700">
          <input
            type="checkbox"
            className="mt-0.5 h-4 w-4 rounded border-slate-300"
            checked={organisation}
            disabled={enCours}
            onChange={(e) => setOrganisation(e.target.checked)}
          />
          <span>Étendre à toute l’organisation ({entreprise})</span>
        </label>
      ) : null}
      {extension ? <p className="mt-2 text-sm text-slate-600">{etatEntreprise(extension)}</p> : null}
      {!proposer && !extension && !deja ? (
        <p className="text-sm text-slate-600">
          {detail.isError ? 'L’entreprise n’a pas pu être lue : vous pourrez étendre ce STOP depuis « Réponses traitées ».'
            : detail.isSuccess || detail.isPaused ? 'Le serveur n’a pas dit quelle entreprise serait visée : seul le STOP de cette personne sera enregistré.' : 'Recherche de l’entreprise…'}
        </p>
      ) : null}
      {erreur !== null ? <p role="alert" className="mt-3 text-sm text-rose-700">{erreur}</p> : null}
      {retenue.avis}
    </Modal>
  );
}
