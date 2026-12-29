/**
 * Modifier ou retirer une personne SANS e-mail : elle n'a pas de clé, donc pas de fiche à elle. Mêmes routes que la fiche, par identifiant.
 * Seuls les champs changés partent. Lui donner une adresse lui donne sa fiche.
 */
import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import { Button, Confirmation, Modal, SiDroit, useAvantDePerdre, useFermetureRetenue } from '@/components/ui';
import { api, GESTE_PERDU, reponsePerdue } from '@/lib/api';
import { useAntiRebond } from '@/hooks/useAntiRebond';
import { ChampSaisie } from '@/features/contacts/ajout-rapide/ChampSaisie';
import { RAISONS_DOUBLON, erreursDeChamps, libelleFonction, messageServeur, type DoublonsReponse } from '@/features/contacts/ajout-rapide/types';
import type { ContactItem } from './ContactsCard';

const CHAMPS = [
  { cle: 'first_name', label: 'Prénom', type: 'text' },
  { cle: 'last_name', label: 'Nom', type: 'text' },
  { cle: 'email', label: 'E-mail', type: 'email' },
  { cle: 'phone', label: 'Téléphone', type: 'tel' },
  { cle: 'fonction', label: 'Fonction', type: 'text' },
] as const;

const lus = (c: ContactItem) => ({ first_name: c.first_name ?? '', last_name: c.last_name, email: c.email ?? '', phone: c.phone ?? '', fonction: libelleFonction(c.role ?? '') });

export function GestesSansFiche({ contact, companyId }: { contact: ContactItem; companyId: number }) {
  const [ouverte, setOuverte] = useState<'modifier' | 'retirer' | null>(null);
  const client = useQueryClient();
  const relire = () => { void client.invalidateQueries({ queryKey: ['company', String(companyId)] }); void client.invalidateQueries({ queryKey: ['crm'] }); };
  const retirer = useMutation({
    mutationFn: async () => { await api.post(`/crm/contacts/${contact.id}/retirer`); },
    onSuccess: () => { toast.success('Fiche placée dans la corbeille'); relire(); },
    onError: (e) => { toast.error(messageServeur(e) ?? 'Le retrait n’a pas pu se faire.'); if (reponsePerdue(e)) relire(); },
    onSettled: () => setOuverte(null),
  });
  const nom = [contact.first_name, contact.last_name].filter(Boolean).join(' ');
  return (
    <div className="mt-1 flex flex-wrap gap-2">
      <SiDroit droit="modifier"><Button size="sm" variant="ghost" className="max-md:h-11" aria-label={`Modifier ${nom}`} onClick={() => setOuverte('modifier')}>Modifier</Button></SiDroit>
      <SiDroit droit="supprimer"><Button size="sm" variant="ghost" className="max-md:h-11" aria-label={`Retirer ${nom}`} onClick={() => setOuverte('retirer')}>Retirer</Button></SiDroit>
      {ouverte === 'modifier' ? <FenetreModifier contact={contact} companyId={companyId} onFermer={() => setOuverte(null)} relire={relire} /> : null}
      {ouverte === 'retirer' ? (
        <Confirmation titre={`Retirer ${nom} ?`} libelle="Retirer" enCours={retirer.isPending} horsLigne={retirer.isPaused} onConfirmer={() => retirer.mutate()} onFermer={() => setOuverte(null)}>
          <p>La fiche va dans la corbeille de l’écran Contacts. Elle n’est pas supprimée : vous pourrez la restaurer.</p>
        </Confirmation>
      ) : null}
    </div>
  );
}

function FenetreModifier({ contact, companyId, onFermer, relire }: { contact: ContactItem; companyId: number; onFermer: () => void; relire: () => void }) {
  const [depart] = useState(() => lus(contact));
  const [saisie, setSaisie] = useState(depart);
  const changes = Object.fromEntries(Object.entries(saisie).filter(([cle, v]) => v !== depart[cle as keyof typeof depart]));
  const modifier = useMutation({
    mutationFn: async () => (await api.patch<{ etat_telephone?: string }>(`/crm/contacts/${contact.id}`, changes)).data,
    onSuccess: (r) => {
      if (r.etat_telephone === 'oppose') toast.warning('Fiche enregistrée. Ce numéro ne doit pas être appelé.');
      else toast.success('Fiche enregistrée');
      relire();
      onFermer();
    },
    onError: (e) => { if (reponsePerdue(e)) relire(); },
  });
  const saisieEnCours = useAvantDePerdre(Object.keys(changes).length > 0);
  const retenue = useFermetureRetenue(modifier.isPending, saisieEnCours.garder(onFermer), modifier.isPaused);
  const erreurs = modifier.isError ? erreursDeChamps(modifier.error) : [];
  return (
    <Modal
      open
      onClose={retenue.fermer}
      title="Modifier la personne"
      footer={
        <>
          <Button variant="secondary" onClick={retenue.fermer}>Annuler</Button>
          <Button variant="primary" loading={modifier.isPending} disabled={Object.keys(changes).length === 0 || saisie.last_name.trim() === ''} onClick={() => modifier.mutate()}>Enregistrer</Button>
        </>
      }
    >
      <fieldset disabled={modifier.isPending} className="grid min-w-0 gap-3 sm:grid-cols-2">
        {CHAMPS.map(({ cle, label, type }) => (
          <ChampSaisie key={cle} label={label} obligatoire={cle === 'last_name'}>
            {(id, cls) => <input id={id} type={type} className={cls} value={saisie[cle]} onChange={(e) => setSaisie((s) => ({ ...s, [cle]: e.target.value }))} autoComplete="off" />}
          </ChampSaisie>
        ))}
      </fieldset>
      <AvantEnregistrer contact={contact} companyId={companyId} email={saisie.email === depart.email ? '' : saisie.email} prenom={saisie.first_name} nom={saisie.last_name} />
      {modifier.isError ? (
        <p role="alert" className="mt-3 rounded-lg bg-rose-50 p-3 text-sm text-rose-800 ring-1 ring-rose-200">
          {reponsePerdue(modifier.error) ? GESTE_PERDU : erreurs.length > 0 ? erreurs.join(' ') : (messageServeur(modifier.error) ?? 'La modification n’a pas pu se faire.')}
        </p>
      ) : null}
      {retenue.avis}
    </Modal>
  );
}

/** Une nouvelle adresse est donnée : dit, avant d'enregistrer, si elle est opposée et quelles autres fiches lui ressemblent. */
function AvantEnregistrer({ contact, companyId, email, prenom, nom }: { contact: ContactItem; companyId: number; email: string; prenom: string; nom: string }) {
  const adresse = useAntiRebond(email.trim());
  const assez = /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(adresse);
  const lecture = useQuery<DoublonsReponse>({
    queryKey: ['crm', 'contacts-doublons', adresse, prenom, nom, companyId],
    enabled: assez,
    queryFn: async () => {
      const params = new URLSearchParams({ email: adresse, prenom: prenom.trim(), nom: nom.trim(), company_id: String(companyId) });
      return (await api.get<DoublonsReponse>(`/crm/contacts/doublons?${params.toString()}`)).data;
    },
  });
  if (!assez) return null;
  if (lecture.isError) return <p role="status" className="mt-3 text-sm text-amber-800">Cette adresse n’a pas pu être vérifiée (opposition, doublons).</p>;
  const autres = (lecture.data?.data ?? []).filter((d) => d.id !== contact.id);
  const etat = lecture.data?.adresse;
  if (autres.length === 0 && !etat) return null;
  return (
    <div role="status" className="mt-3 rounded-lg bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-amber-200">
      {etat === 'opposee' ? <p className="font-medium">Cette adresse a demandé à ne plus être contactée : aucun message ne doit lui être envoyé.</p> : null}
      {etat === 'fermee' ? <p className="font-medium">Cette adresse ne fonctionne pas (message revenu en erreur, ou adresse invalide).</p> : null}
      {autres.length === 0 ? null : (
        <>
          <p className="font-medium">Une fiche proche existe déjà :</p>
          <ul className="mt-1 text-xs">
            {autres.map((d) => <li key={d.id}>{[d.nom_complet, d.email, d.organisation].filter(Boolean).join(' · ')} ({RAISONS_DOUBLON[d.raison]})</li>)}
          </ul>
        </>
      )}
    </div>
  );
}
