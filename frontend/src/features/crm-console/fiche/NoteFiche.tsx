/** Lot 3 F9 — ajouter une note interne (route `notes`, F10). Un refus garde le texte saisi. */
import { useState } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import { Button, Modal, useAvantDePerdre, useFermetureRetenue } from '@/components/ui';
import { useUneFois } from '@/hooks/useUneFois';
import { api, CREATION_PERDUE, reponsePerdue } from '@/lib/api';
import { erreursDeChamps, messageServeur } from '@/features/contacts/ajout-rapide/types';

function messageDeRefus(e: unknown): string {
  if (reponsePerdue(e)) return CREATION_PERDUE.replace('la liste', 'l’historique');
  const r = (e as { response?: { status?: number; data?: { error?: string } } }).response;
  if (r?.status === 409) {
    return `Cette personne a été ${r.data?.error === 'efface' ? 'effacée' : 'mise à l’écart'} : aucune note possible.`;
  }
  return erreursDeChamps(e).join(' ') || (messageServeur(e) ?? 'La note n’a pas pu être enregistrée.');
}

export function NoteFiche({ personKey }: { personKey: string }) {
  const client = useQueryClient();
  const [ouvert, setOuvert] = useState(false);
  const [texte, setTexte] = useState('');
  const uneFois = useUneFois();
  const note = useMutation({
    onSettled: () => uneFois.liberer(),
    mutationFn: async () => { await api.post(`/crm/persons/${personKey}/notes`, { texte }); },
    onSuccess: () => {
      toast.success('Note ajoutée');
      setOuvert(false);
      void client.invalidateQueries({ queryKey: ['crm'] });
    },
    onError: (e) => { if (reponsePerdue(e)) void client.invalidateQueries({ queryKey: ['crm'] }); },
  });
  const ouvrir = () => {
    setTexte('');
    note.reset();
    setOuvert(true);
  };

  // t11 : Échap, la croix, le voile ou « Annuler » ne jettent pas un texte tapé sans le demander.
  const saisie = useAvantDePerdre(ouvert && !note.isSuccess && texte.trim() !== '');
  const retenue = useFermetureRetenue(note.isPending, saisie.garder(() => setOuvert(false)), note.isPaused);

  return (
    <>
      <Button variant="secondary" onClick={ouvrir}>Ajouter une note</Button>
      <Modal
        open={ouvert}
        onClose={retenue.fermer}
        title="Ajouter une note"
        description="Note interne : elle n’est jamais envoyée à la personne."
        footer={
          <>
            <Button variant="secondary" onClick={retenue.fermer}>Annuler</Button>
            <Button variant="primary" loading={note.isPending} disabled={texte.trim() === ''} onClick={() => uneFois.lancer(() => note.mutate())}>Enregistrer</Button>
          </>
        }
      >
        <label className="flex flex-col gap-1 text-sm font-medium text-slate-700">
          Note
          <textarea readOnly={note.isPending} maxLength={5000} className="min-h-24 w-full rounded-lg bg-white p-3 text-sm max-md:text-base text-slate-900 ring-1 ring-slate-300 focus:outline-none focus:ring-2 focus:ring-produit" value={texte} onChange={(e) => setTexte(e.target.value)} />
        </label>
        {note.isError ? <p role="alert" className="mt-3 rounded-lg bg-rose-50 p-3 text-sm text-rose-800 ring-1 ring-rose-200">{messageDeRefus(note.error)}</p> : null}
        {retenue.avis}
      </Modal>
    </>
  );
}
