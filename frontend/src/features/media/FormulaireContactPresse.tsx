/** Ajouter ou corriger un contact presse à la main (`POST` / `PATCH /journalists`). */
import { useState } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import { Button, Input, Modal, useAvantDePerdre, useFermetureRetenue } from '@/components/ui';
import { useUneFois } from '@/hooks/useUneFois';
import { api, messageApiLisible } from '@/lib/api';

const CHAMPS = [
  ['first_name', 'Prénom', 120], ['last_name', 'Nom', 120], ['email', 'E-mail', 255], ['phone', 'Téléphone', 32],
  ['role', 'Rôle', 160], ['beat', 'Rubrique', 160], ['linkedin_url', 'Adresse du profil LinkedIn', 500],
] as const;

type Cle = (typeof CHAMPS)[number][0];

export type ContactPresse = { id: number; updated_at?: string | null } & Partial<Record<Exclude<Cle, 'linkedin_url'>, string | null>>;

const saisieDe = (c: ContactPresse | undefined): Record<Cle, string> => ({
  first_name: c?.first_name ?? '', last_name: c?.last_name ?? '', email: c?.email ?? '', phone: c?.phone ?? '',
  role: c?.role ?? '', beat: c?.beat ?? '', linkedin_url: '',
});

/** Montée à l’ouverture seulement : une saisie abandonnée ne revient pas. */
function FenetreContact({ contact, onFermer }: { contact: ContactPresse | undefined; onFermer: () => void }) {
  // Figés à l’ouverture : une relecture en arrière-plan ne change ni ce qui part, ni la version que le serveur compare.
  const [{ depart, version }] = useState(() => ({ depart: saisieDe(contact), version: contact?.updated_at }));
  const [saisie, setSaisie] = useState(depart);
  const client = useQueryClient();
  const uneFois = useUneFois();
  const envoi = useMutation({
    mutationFn: async (force: boolean) => {
      // Seuls les champs changés partent : une coordonnée masquée ou inchangée n'est jamais réécrite.
      const corps = Object.fromEntries(CHAMPS.filter(([cle]) => saisie[cle].trim() !== depart[cle].trim()).map(([cle]) => [cle, saisie[cle].trim() || null]));
      if (contact === undefined) await api.post<unknown>('/journalists', corps, force ? { params: { force: 1 } } : {});
      else await api.patch<unknown>(`/journalists/${contact.id}`, version ? { ...corps, updated_at: version } : corps);
    },
    onSuccess: () => {
      toast.success(contact === undefined ? 'Journaliste ajouté' : 'Fiche modifiée');
      onFermer();
      void client.invalidateQueries({ queryKey: ['journalists'] });
    },
    onSettled: () => {
      uneFois.liberer();
      // Après un refus pour version dépassée, rouvrir la fenêtre part de la fiche relue.
      if (contact !== undefined) void client.invalidateQueries({ queryKey: ['journalist', String(contact.id)] });
    },
  });
  const refus = (envoi.error as { response?: { data?: { error?: string; candidats?: { motif?: string }[] } } } | null)?.response?.data;
  // Un profil LinkedIn ne vit que sur une fiche : la base refuserait aussi « Créer quand même ».
  const profilPris = refus?.error === 'meme_profil_linkedin' || refus?.candidats?.some((c) => c.motif === 'meme_profil_linkedin') === true;
  const doublon = refus?.error === 'doublon_probable' && !profilPris;
  const complet = saisie.first_name.trim() !== '' || saisie.last_name.trim() !== '';

  const aPerdre = useAvantDePerdre(CHAMPS.some(([cle]) => saisie[cle] !== depart[cle]));
  const retenue = useFermetureRetenue(envoi.isPending, aPerdre.garder(onFermer), envoi.isPaused);

  return (
      <Modal
        open
        onClose={retenue.fermer}
        title={contact === undefined ? 'Ajouter un journaliste' : 'Modifier la fiche'}
        footer={
          <>
            <Button variant="secondary" onClick={retenue.fermer}>Annuler</Button>
            {profilPris ? null : <Button loading={envoi.isPending} disabled={!complet} onClick={() => uneFois.lancer(() => envoi.mutate(doublon))}>{doublon ? 'Créer quand même' : 'Enregistrer'}</Button>}
          </>
        }
      >
        <fieldset disabled={envoi.isPending} className="min-w-0 space-y-3">
          {CHAMPS.map(([cle, nom, max]) => (
            <label key={cle} className="block text-sm font-medium text-slate-700 dark:text-slate-200">
              {nom}
              <Input value={saisie[cle]} maxLength={max} onChange={(e) => { envoi.reset(); setSaisie({ ...saisie, [cle]: e.target.value }); }} />
            </label>
          ))}
          {envoi.isError ? <p role="alert" className="text-sm text-rose-700">{profilPris ? 'Ce profil LinkedIn est déjà sur une autre fiche.' : messageApiLisible(envoi.error) ?? 'Enregistrement impossible.'}</p> : null}
        </fieldset>
        {retenue.avis}
      </Modal>
  );
}

export function FormulaireContactPresse({ contact }: { contact?: ContactPresse }) {
  const [ouvert, setOuvert] = useState(false);
  return (
    <>
      <Button droit={contact === undefined ? 'creer' : 'modifier'} variant="secondary" onClick={() => setOuvert(true)}>
        {contact === undefined ? 'Ajouter' : 'Modifier'}
      </Button>
      {ouvert ? <FenetreContact contact={contact} onFermer={() => setOuvert(false)} /> : null}
    </>
  );
}
