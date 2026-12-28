/** Ajouter ou corriger un contact presse à la main (`POST` / `PATCH /journalists`). */
import { useState } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import { Button, Input, Modal } from '@/components/ui';
import { api, messageApiLisible } from '@/lib/api';

const CHAMPS = [
  ['first_name', 'Prénom', 120], ['last_name', 'Nom', 120], ['email', 'E-mail', 255], ['phone', 'Téléphone', 32],
  ['role', 'Rôle', 160], ['beat', 'Rubrique', 160], ['linkedin_url', 'Adresse du profil LinkedIn', 500],
] as const;

type Cle = (typeof CHAMPS)[number][0];

export type ContactPresse = { id: number } & Partial<Record<Exclude<Cle, 'linkedin_url'>, string | null>>;

const saisieDe = (c: ContactPresse | undefined): Record<Cle, string> => ({
  first_name: c?.first_name ?? '', last_name: c?.last_name ?? '', email: c?.email ?? '', phone: c?.phone ?? '',
  role: c?.role ?? '', beat: c?.beat ?? '', linkedin_url: '',
});

export function FormulaireContactPresse({ contact }: { contact?: ContactPresse }) {
  const [ouvert, setOuvert] = useState(false);
  const [saisie, setSaisie] = useState(() => saisieDe(contact));
  const client = useQueryClient();
  const envoi = useMutation({
    mutationFn: async (force: boolean) => {
      // Seuls les champs changés partent : une coordonnée masquée ou inchangée n'est jamais réécrite.
      const depart = saisieDe(contact);
      const corps = Object.fromEntries(CHAMPS.filter(([cle]) => saisie[cle].trim() !== depart[cle].trim()).map(([cle]) => [cle, saisie[cle].trim() || null]));
      if (contact === undefined) await api.post<unknown>('/journalists', corps, force ? { params: { force: 1 } } : {});
      else await api.patch<unknown>(`/journalists/${contact.id}`, corps);
    },
    onSuccess: () => {
      toast.success(contact === undefined ? 'Journaliste ajouté' : 'Fiche modifiée');
      setOuvert(false);
      void client.invalidateQueries({ queryKey: ['journalists'] });
      if (contact !== undefined) void client.invalidateQueries({ queryKey: ['journalist', String(contact.id)] });
    },
  });
  const doublon = (envoi.error as { response?: { data?: { error?: string } } } | null)?.response?.data?.error === 'doublon_probable';
  const complet = saisie.first_name.trim() !== '' || saisie.last_name.trim() !== '';

  return (
    <>
      <Button droit={contact === undefined ? 'creer' : 'modifier'} variant="secondary" onClick={() => { setSaisie(saisieDe(contact)); envoi.reset(); setOuvert(true); }}>
        {contact === undefined ? 'Ajouter' : 'Modifier'}
      </Button>
      <Modal
        open={ouvert}
        onClose={() => setOuvert(false)}
        title={contact === undefined ? 'Ajouter un journaliste' : 'Modifier la fiche'}
        footer={
          <>
            <Button variant="secondary" onClick={() => setOuvert(false)}>Annuler</Button>
            <Button loading={envoi.isPending} disabled={!complet} onClick={() => envoi.mutate(doublon)}>{doublon ? 'Créer quand même' : 'Enregistrer'}</Button>
          </>
        }
      >
        <div className="space-y-3">
          {CHAMPS.map(([cle, nom, max]) => (
            <label key={cle} className="block text-sm font-medium text-slate-700 dark:text-slate-200">
              {nom}
              <Input value={saisie[cle]} maxLength={max} onChange={(e) => { envoi.reset(); setSaisie({ ...saisie, [cle]: e.target.value }); }} />
            </label>
          ))}
          {envoi.isError ? <p role="alert" className="text-sm text-rose-700">{messageApiLisible(envoi.error) ?? 'Enregistrement impossible.'}</p> : null}
        </div>
      </Modal>
    </>
  );
}
