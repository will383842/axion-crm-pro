/**
 * t2 — créer une affaire (`POST /crm/affaires`), depuis la fiche d'une entreprise ou depuis l'écran Affaires : l'entreprise se choisit
 * alors dans une liste. Un refus garde la saisie.
 */
import { useState } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Link } from '@tanstack/react-router';
import { toast } from 'sonner';
import { Button, Card, CardEyebrow, CardHeader, CardTitle, Input, Modal, useFermetureRetenue, useAvantDePerdre } from '@/components/ui';
import { useUneFois } from '@/hooks/useUneFois';
import { ChoixEntreprise, type EntrepriseChoisie } from '@/features/crm-console/ChoixEntreprise';
import { api } from '@/lib/api';
import { CLE_AFFAIRES, erreursDeSaisie, messageRefus, nombreSaisi } from './api';

const VIDE = { titre: '', montant: '', chance: '', signature: '' };
export const CHAMPS = [
  { cle: 'titre', label: 'Intitulé', props: { maxLength: 300 } },
  { cle: 'montant', label: 'Montant estimé (€)', props: { inputMode: 'decimal', maxLength: 20 } },
  { cle: 'chance', label: 'Chance de réussite (%)', props: { inputMode: 'numeric', maxLength: 5 } },
  { cle: 'signature', label: 'Signature prévue le', props: { type: 'date' } },
] as const;

/** Montée à l'ouverture seulement : une saisie abandonnée ne revient pas. `entreprise` absente : elle se choisit dans la fenêtre. */
export function FenetreCreerAffaire({ entreprise, onFermer }: { entreprise?: { id: number; nom: string }; onFermer: () => void }) {
  const client = useQueryClient();
  const [saisie, setSaisie] = useState(VIDE);
  const [choisie, setChoisie] = useState<EntrepriseChoisie | null>(null);
  const entrepriseId = entreprise?.id ?? choisie?.id;
  const uneFois = useUneFois();
  // Une date à moitié tapée vaut « vide » pour le navigateur : elle ne doit pas partir comme telle.
  const [dateIllisible, setDateIllisible] = useState(false);
  const dateLue = (e: { target: HTMLInputElement }) => { setDateIllisible(e.target.validity.badInput); };
  const erreurs: Partial<typeof VIDE> = { ...erreursDeSaisie(saisie), ...(dateIllisible ? { signature: 'Date incomplète.' } : {}) };
  const creer = useMutation({
    mutationFn: async () => {
      await api.post('/crm/affaires', {
        entreprise_id: entrepriseId, titre: saisie.titre.trim() || null, montant: nombreSaisi(saisie.montant), chance: nombreSaisi(saisie.chance), signature_prevue: saisie.signature || null,
      });
    },
    onSuccess: () => { toast.success('Affaire créée'); onFermer(); },
    onSettled: () => { uneFois.liberer(); void client.invalidateQueries({ queryKey: CLE_AFFAIRES }); },
  });
  const aPerdre = useAvantDePerdre(choisie !== null || CHAMPS.some(({ cle }) => saisie[cle] !== VIDE[cle]));
  const retenue = useFermetureRetenue(creer.isPending, aPerdre.garder(onFermer), creer.isPaused);

  return (
    <Modal
      open
      onClose={retenue.fermer}
      title="Créer une affaire"
      description={entreprise
        ? `Pour ${entreprise.nom}. Elle commence à l’étape « À contacter ». Tout est facultatif.`
        : 'Choisissez l’entreprise ; le reste est facultatif. L’affaire commence à l’étape « À contacter ».'}
      footer={
        <>
          <Button variant="secondary" onClick={retenue.fermer}>Annuler</Button>
          <Button variant="primary" loading={creer.isPending} disabled={entrepriseId === undefined || Object.keys(erreurs).length > 0} onClick={() => uneFois.lancer(() => creer.mutate())}>Créer l’affaire</Button>
        </>
      }
    >
      <fieldset disabled={creer.isPending} className="grid min-w-0 gap-3 sm:grid-cols-2">
        {entreprise ? null : <ChoixEntreprise valeur={choisie} onChange={setChoisie} className="sm:col-span-2" />}
        {CHAMPS.map(({ cle, label, props }) => (
          <label key={cle} className="flex flex-col gap-1 text-sm font-medium text-slate-700">
            {label}
            <Input {...props} value={saisie[cle]} invalid={erreurs[cle] !== undefined} onChange={(e) => { setSaisie({ ...saisie, [cle]: e.target.value }); if (cle === 'signature') dateLue(e); }} onBlur={cle === 'signature' ? dateLue : undefined} />
            {erreurs[cle] ? <span role="alert" className="text-sm font-normal text-rose-700">{erreurs[cle]}</span> : null}
          </label>
        ))}
      </fieldset>
      {creer.isError ? (
        <p role="alert" className="mt-3 rounded-lg bg-rose-50 p-3 text-sm text-rose-800 ring-1 ring-rose-200">
          {messageRefus(creer.error, 'L’affaire n’a pas pu être créée.', 'Regardez l’écran Affaires avant de recommencer.')}
        </p>
      ) : null}
      {retenue.avis}
    </Modal>
  );
}

export function CreerAffaire({ companyId, entreprise }: { companyId: number; entreprise: string }) {
  const [ouvert, setOuvert] = useState(false);
  return (
    <Card padding="md">
      <CardHeader>
        <div>
          <CardEyebrow>Affaires</CardEyebrow>
          <CardTitle>Une vente en vue ?</CardTitle>
        </div>
      </CardHeader>
      <div className="flex flex-col gap-2">
        <Button droit="modifier" variant="secondary" size="md" full onClick={() => setOuvert(true)}>
          Créer une affaire
        </Button>
        <Link to="/affaires" className="text-sm text-brand-700 underline">Voir les affaires</Link>
      </div>
      {ouvert ? <FenetreCreerAffaire entreprise={{ id: companyId, nom: entreprise }} onFermer={() => setOuvert(false)} /> : null}
    </Card>
  );
}
