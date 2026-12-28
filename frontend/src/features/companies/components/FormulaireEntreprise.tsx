/** A3 — créer ou corriger une entreprise à la main. Aucun effacement : seulement ces deux gestes. */
import { useState, type FormEvent } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useNavigate } from '@tanstack/react-router';
import { isAxiosError } from 'axios';
import { toast } from 'sonner';
import { Button, FicheModifieeAilleurs, Modal, useAvantDePerdre, useFermetureRetenue } from '@/components/ui';
import { api, messageApiLisible } from '@/lib/api';

const CHAMP = 'mt-1 h-9 w-full rounded-lg bg-white px-3 text-sm max-md:text-base text-slate-900 ring-1 ring-slate-200 focus:ring-2 focus:ring-slate-300 focus:outline-none';

function Saisie({ nom, valeur, onChange, max }: { nom: string; valeur: string; onChange: (v: string) => void; max: number }) {
  return (
    <label className="block text-sm text-slate-700">
      {nom}
      <input className={CHAMP} value={valeur} maxLength={max} onChange={(e) => onChange(e.target.value)} />
    </label>
  );
}

function Refus({ erreur, defaut }: { erreur: unknown; defaut: string }) {
  return <p role="alert" className="text-sm text-rose-700">{messageApiLisible(erreur) ?? defaut}</p>;
}

export function NouvelleEntreprise() {
  const [ouvert, setOuvert] = useState(false);
  return (
    <>
      <Button droit="creer" variant="secondary" size="md" onClick={() => setOuvert(true)}>Nouvelle entreprise</Button>
      {ouvert ? <Creation fermer={() => setOuvert(false)} /> : null}
    </>
  );
}

function Creation({ fermer }: { fermer: () => void }) {
  const qc = useQueryClient();
  const navigate = useNavigate();
  const [siren, setSiren] = useState('');
  const [nom, setNom] = useState('');
  const chiffres = siren.replace(/\s+/g, '');
  const creer = useMutation({
    mutationFn: async () => (await api.post<{ id: number }>('/companies', { siren: chiffres, ...(nom.trim() ? { denomination: nom.trim() } : {}) })).data,
    onSuccess: ({ id }) => {
      aPerdre.oublier();
      toast.success('Entreprise créée');
      void qc.invalidateQueries({ queryKey: ['companies'] });
      void navigate({ to: '/companies/$companyId', params: { companyId: String(id) } });
    },
  });
  const aPerdre = useAvantDePerdre((chiffres !== '' || nom.trim() !== '') && !creer.isSuccess);
  const retenue = useFermetureRetenue(creer.isPending, aPerdre.garder(fermer), creer.isPaused);
  const pret = /^\d{9}$/.test(chiffres) && !creer.isPending;
  const envoyer = (e: FormEvent) => {
    e.preventDefault();
    if (pret) creer.mutate();
  };
  return (
    <Modal open onClose={retenue.fermer} title="Nouvelle entreprise" description="Le SIREN a 9 chiffres." size="sm">
      <form className="space-y-3" onSubmit={envoyer}>
        <fieldset disabled={creer.isPending} className="min-w-0 space-y-3">
        <Saisie nom="SIREN" valeur={siren} onChange={setSiren} max={11} />
        <Saisie nom="Nom" valeur={nom} onChange={setNom} max={255} />
        </fieldset>
        {creer.isError ? <Refus erreur={creer.error} defaut="La fiche n’a pas été créée. Réessayez." /> : null}
        <div className="flex justify-end gap-2">
          <Button type="button" variant="secondary" onClick={retenue.fermer}>Annuler</Button>
          <Button type="submit" disabled={!pret} loading={creer.isPending}>Créer</Button>
        </div>
        {retenue.avis}
      </form>
    </Modal>
  );
}

export interface EntrepriseModifiable {
  id: number;
  version?: string | null;
  denomination?: string | null;
  website?: string | null;
  phone?: string | null;
  linkedin_url?: string | null;
  linkedin_masque?: boolean;
  priority?: string | null;
}

const CHAMPS = ['denomination', 'website', 'phone', 'linkedin_url', 'priority'] as const;
type Cle = (typeof CHAMPS)[number];
const valeursDe = (c: EntrepriseModifiable) => Object.fromEntries(CHAMPS.map((k) => [k, c[k] ?? ''])) as Record<Cle, string>;

export function ModifierEntreprise({ entreprise }: { entreprise: EntrepriseModifiable }) {
  // L'état lu à l'ouverture : c'est lui qu'on compare, et sa version qu'on renvoie.
  const [lue, setLue] = useState<EntrepriseModifiable | null>(null);
  return (
    <>
      <Button droit="modifier" variant="secondary" size="md" onClick={() => setLue(entreprise)}>Modifier</Button>
      {lue ? <Modification key={lue.version ?? ''} lue={lue} relue={setLue} fermer={() => setLue(null)} /> : null}
    </>
  );
}

function Modification({ lue, relue, fermer }: { lue: EntrepriseModifiable; relue: (c: EntrepriseModifiable) => void; fermer: () => void }) {
  const qc = useQueryClient();
  const [v, setV] = useState(() => valeursDe(lue));
  const depart = valeursDe(lue);
  const changes = Object.fromEntries(CHAMPS.filter((k) => v[k].trim() !== depart[k]).map((k) => [k, v[k].trim()]));
  const enregistrer = useMutation({
    mutationFn: async () => {
      await api.put<EntrepriseModifiable>(`/companies/${lue.id}`, changes, lue.version ? { headers: { 'If-Match': lue.version } } : {});
    },
    onSuccess: () => {
      toast.success('Entreprise enregistrée');
      void qc.invalidateQueries({ queryKey: ['company', String(lue.id)] });
      void qc.invalidateQueries({ queryKey: ['companies'] });
      fermer();
    },
  });
  const recharger = useMutation({
    mutationFn: async () => (await api.get<EntrepriseModifiable>(`/companies/${lue.id}`)).data,
    onSuccess: (c) => {
      void qc.invalidateQueries({ queryKey: ['company', String(lue.id)] });
      relue(c);
    },
  });
  const conflit = isAxiosError(enregistrer.error) && enregistrer.error.response?.status === 409;
  const rien = Object.keys(changes).length === 0;
  const aPerdre = useAvantDePerdre(!rien && !enregistrer.isSuccess);
  const retenue = useFermetureRetenue(enregistrer.isPending, aPerdre.garder(fermer), enregistrer.isPaused);
  const poser = (k: Cle) => (x: string) => setV((a) => ({ ...a, [k]: x }));
  const envoyer = (e: FormEvent) => {
    e.preventDefault();
    if (!rien && !enregistrer.isPending) enregistrer.mutate();
  };
  return (
    <Modal open onClose={retenue.fermer} title="Modifier l’entreprise" size="md">
      <form className="space-y-3" onSubmit={envoyer}>
        <fieldset disabled={enregistrer.isPending} className="min-w-0 space-y-3">
        <Saisie nom="Nom" valeur={v.denomination} onChange={poser('denomination')} max={255} />
        <Saisie nom="Site web" valeur={v.website} onChange={poser('website')} max={255} />
        <Saisie nom="Téléphone" valeur={v.phone} onChange={poser('phone')} max={32} />
        {lue.linkedin_masque === true ? null : <Saisie nom="Lien LinkedIn" valeur={v.linkedin_url} onChange={poser('linkedin_url')} max={255} />}
        <label className="block text-sm text-slate-700">
          Priorité
          <select className={CHAMP} value={v.priority} onChange={(e) => poser('priority')(e.target.value)}>
            <option value="">Aucune</option>
            <option value="haute">Haute</option>
            <option value="moyenne">Moyenne</option>
            <option value="basse">Basse</option>
            <option value="gelee">Gelée</option>
          </select>
        </label>
        </fieldset>
        {conflit ? (
          <FicheModifieeAilleurs onRecharger={() => recharger.mutate()} enCours={recharger.isPending} />
        ) : enregistrer.isError ? (
          <Refus erreur={enregistrer.error} defaut="Rien n’a été enregistré. Réessayez." />
        ) : null}
        {conflit && recharger.isError ? <Refus erreur={null} defaut="La fiche n’a pas pu être rechargée. Réessayez." /> : null}
        <div className="flex justify-end gap-2">
          <Button type="button" variant="secondary" onClick={retenue.fermer}>Annuler</Button>
          <Button type="submit" disabled={rien || conflit} loading={enregistrer.isPending}>Enregistrer</Button>
        </div>
        {retenue.avis}
      </form>
    </Modal>
  );
}
