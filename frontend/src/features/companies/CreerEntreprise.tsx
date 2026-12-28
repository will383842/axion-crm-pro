/**
 * Créer une entreprise à la main. Le SIREN est obligatoire et ne se double pas ; un même nom dans la même ville est MONTRÉ, avec un lien, et
 * la personne décide. Rien d'autre ne se saisit ici : l'enrichissement complète la fiche.
 */
import { useState, type FormEvent } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { Link, useNavigate } from '@tanstack/react-router';
import { toast } from 'sonner';
import { Button, Modal, useAvantDePerdre, useFermetureRetenue } from '@/components/ui';
import { api, CREATION_PERDUE, reponsePerdue } from '@/lib/api';
import { ChampSaisie } from '@/features/contacts/ajout-rapide/ChampSaisie';
import { erreursDeChamps, messageServeur } from '@/features/contacts/ajout-rapide/types';

interface Doublon { id: number; denomination: string | null; siren: string | null; ville: string | null; code_postal: string | null }
const refusDoublon = (e: unknown) => (e as { response?: { data?: { error?: string; doublons?: Doublon[] } } } | null)?.response?.data;

export function CreerEntreprise() {
  const [ouverte, setOuverte] = useState(false);
  return (
    <>
      <Button droit="creer" variant="secondary" size="md" onClick={() => setOuverte(true)}>Créer une entreprise</Button>
      {ouverte ? <Fenetre onFermer={() => setOuverte(false)} /> : null}
    </>
  );
}

function Fenetre({ onFermer }: { onFermer: () => void }) {
  const [saisie, setSaisie] = useState({ siren: '', denomination: '', city: '', postcode: '' });
  const client = useQueryClient();
  const navigate = useNavigate();
  const siren = saisie.siren.replace(/\s/g, '');
  const pret = /^\d{9}$/.test(siren) && saisie.denomination.trim() !== '' && (saisie.postcode.trim() === '' || /^\d{5}$/.test(saisie.postcode.trim()));
  const creer = useMutation({
    mutationFn: async (malgreDoublons: boolean) =>
      (await api.post<{ id: number }>('/companies', { siren, denomination: saisie.denomination.trim(), city: saisie.city.trim(), postcode: saisie.postcode.trim(), malgre_doublons: malgreDoublons })).data,
    onSuccess: ({ id }) => {
      toast.success('Entreprise créée');
      aPerdre.oublier();
      void client.invalidateQueries({ queryKey: ['companies'] });
      onFermer();
      void navigate({ to: '/companies/$companyId', params: { companyId: String(id) } });
    },
  });
  const aPerdre = useAvantDePerdre(Object.values(saisie).some((v) => v.trim() !== ''));
  const retenue = useFermetureRetenue(creer.isPending, aPerdre.garder(onFermer), creer.isPaused);
  const changer = (cle: keyof typeof saisie) => (v: string) => { setSaisie((s) => ({ ...s, [cle]: v })); creer.reset(); };
  const refus = creer.isError ? refusDoublon(creer.error) : undefined;
  const doublons = refus?.doublons ?? [];
  const forcable = refus?.error === 'doublons';
  const erreurs = creer.isError ? erreursDeChamps(creer.error) : [];
  const envoyer = (e: FormEvent) => { e.preventDefault(); if (pret && !creer.isPending) creer.mutate(forcable); };

  return (
    <Modal
      open
      onClose={retenue.fermer}
      title="Créer une entreprise"
      description="Pour une entreprise française absente du CRM. Le SIREN et le nom suffisent."
      footer={
        <>
          <Button variant="secondary" onClick={retenue.fermer}>Annuler</Button>
          <Button variant="primary" loading={creer.isPending} disabled={!pret || refus?.error?.startsWith('siren_') === true} onClick={() => creer.mutate(forcable)}>{forcable ? 'Créer quand même' : 'Créer'}</Button>
        </>
      }
    >
      <form onSubmit={envoyer} noValidate>
        <fieldset disabled={creer.isPending} className="grid min-w-0 gap-3 sm:grid-cols-2">
          <ChampSaisie label="SIREN" obligatoire aide="9 chiffres.">{(id, cls) => <input id={id} inputMode="numeric" className={cls} value={saisie.siren} onChange={(e) => changer('siren')(e.target.value)} autoComplete="off" />}</ChampSaisie>
          <ChampSaisie label="Nom" obligatoire>{(id, cls) => <input id={id} maxLength={255} className={cls} value={saisie.denomination} onChange={(e) => changer('denomination')(e.target.value)} autoComplete="off" />}</ChampSaisie>
          <ChampSaisie label="Ville">{(id, cls) => <input id={id} maxLength={120} className={cls} value={saisie.city} onChange={(e) => changer('city')(e.target.value)} autoComplete="off" />}</ChampSaisie>
          <ChampSaisie label="Code postal">{(id, cls) => <input id={id} inputMode="numeric" className={cls} value={saisie.postcode} onChange={(e) => changer('postcode')(e.target.value)} autoComplete="off" />}</ChampSaisie>
        </fieldset>
        <button type="submit" className="sr-only" tabIndex={-1} aria-hidden>Valider</button>
      </form>
      {creer.isError ? (
        <div role="alert" className="mt-3 rounded-lg bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-amber-200">
          <p className="font-medium">{reponsePerdue(creer.error) ? CREATION_PERDUE : erreurs.length > 0 ? erreurs.join(' ') : (messageServeur(creer.error) ?? 'L’entreprise n’a pas pu être créée.')}</p>
          {doublons.length > 0 ? (
            <ul className="mt-1">
              {doublons.map((d) => (
                <li key={d.id}>
                  <Link to="/companies/$companyId" params={{ companyId: String(d.id) }} className="underline">{d.denomination ?? `Fiche ${d.id}`}</Link>
                  {[d.siren === null ? null : ` · SIREN ${d.siren}`, d.code_postal, d.ville].filter(Boolean).join(' ')}
                </li>
              ))}
            </ul>
          ) : null}
        </div>
      ) : null}
      {retenue.avis}
    </Modal>
  );
}
