/** t2 — créer une affaire depuis la fiche d'une entreprise (`POST /crm/affaires`). Un refus garde la saisie. */
import { useState } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Link } from '@tanstack/react-router';
import { toast } from 'sonner';
import { Button, Card, CardEyebrow, CardHeader, CardTitle, Input, Modal, useFermetureRetenue, useAvantDePerdre } from '@/components/ui';
import { useUneFois } from '@/hooks/useUneFois';
import { api, GESTE_PERDU, messageApiLisible, reponsePerdue } from '@/lib/api';
import { CLE_AFFAIRES } from './api';

const VIDE = { titre: '', montant: '', chance: '', signature: '' };
const CHAMPS = [
  { cle: 'titre', label: 'Intitulé', props: { maxLength: 300 } },
  { cle: 'montant', label: 'Montant estimé (€)', props: { type: 'number', min: 0, step: '0.01' } },
  { cle: 'chance', label: 'Chance de réussite (%)', props: { type: 'number', min: 0, max: 100 } },
  { cle: 'signature', label: 'Signature prévue le', props: { type: 'date' } },
] as const;

export function CreerAffaire({ companyId, entreprise }: { companyId: number; entreprise: string }) {
  const client = useQueryClient();
  const [ouvert, setOuvert] = useState(false);
  const [saisie, setSaisie] = useState(VIDE);
  const uneFois = useUneFois();
  const creer = useMutation({
    mutationFn: async () => {
      const nombre = (v: string) => (v === '' ? null : Number(v));
      await api.post('/crm/affaires', {
        entreprise_id: companyId, titre: saisie.titre.trim() || null, montant: nombre(saisie.montant), chance: nombre(saisie.chance), signature_prevue: saisie.signature || null,
      });
    },
    onSuccess: () => { toast.success('Affaire créée'); setOuvert(false); },
    onSettled: () => { uneFois.liberer(); void client.invalidateQueries({ queryKey: CLE_AFFAIRES }); },
  });
  const aPerdre = useAvantDePerdre(ouvert && CHAMPS.some(({ cle }) => saisie[cle] !== VIDE[cle]));
  const retenue = useFermetureRetenue(creer.isPending, aPerdre.garder(() => setOuvert(false)), creer.isPaused);

  return (
    <Card padding="md">
      <CardHeader>
        <div>
          <CardEyebrow>Affaires</CardEyebrow>
          <CardTitle>Une vente en vue ?</CardTitle>
        </div>
      </CardHeader>
      <div className="flex flex-col gap-2">
        <Button droit="modifier" variant="secondary" size="md" full onClick={() => { setSaisie(VIDE); creer.reset(); setOuvert(true); }}>
          Créer une affaire
        </Button>
        <Link to="/affaires" className="text-sm text-brand-700 underline">Voir les affaires</Link>
      </div>
      <Modal
        open={ouvert}
        onClose={retenue.fermer}
        title="Créer une affaire"
        description={`Pour ${entreprise}. Elle commence à l’étape « À contacter ». Tout est facultatif.`}
        footer={
          <>
            <Button variant="secondary" onClick={retenue.fermer}>Annuler</Button>
            <Button variant="primary" loading={creer.isPending} onClick={() => uneFois.lancer(() => creer.mutate())}>Créer l’affaire</Button>
          </>
        }
      >
        <fieldset disabled={creer.isPending} className="grid min-w-0 gap-3 sm:grid-cols-2">
          {CHAMPS.map(({ cle, label, props }) => (
            <label key={cle} className="flex flex-col gap-1 text-sm font-medium text-slate-700">
              {label}
              <Input {...props} value={saisie[cle]} onChange={(e) => setSaisie({ ...saisie, [cle]: e.target.value })} />
            </label>
          ))}
        </fieldset>
        {creer.isError ? (
          <p role="alert" className="mt-3 rounded-lg bg-rose-50 p-3 text-sm text-rose-800 ring-1 ring-rose-200">
            {reponsePerdue(creer.error) ? `${GESTE_PERDU} Regardez l’écran Affaires avant de recommencer.` : messageApiLisible(creer.error) ?? 'L’affaire n’a pas pu être créée.'}
          </p>
        ) : null}
        {retenue.avis}
      </Modal>
    </Card>
  );
}
