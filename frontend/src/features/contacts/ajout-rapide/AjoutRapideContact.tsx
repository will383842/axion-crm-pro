/**
 * Ajout rapide d'un contact (DM1-CON).
 *
 * Deux règles : la PROVENANCE est obligatoire (sans elle, aucune fiche), et un
 * doublon probable est SIGNALÉ pendant la saisie — on propose de fusionner ou
 * de garder les deux, jamais de décider à la place de l'utilisateur.
 */
import { useEffect, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import { Button, Modal, QueryErrorState, useAvantDePerdre, useFermetureRetenue } from '@/components/ui';
import { api, CREATION_PERDUE, reponsePerdue } from '@/lib/api';
import { useAntiRebond } from '@/hooks/useAntiRebond';
import { ChoixEntreprise, type EntrepriseChoisie } from '@/features/crm-console/ChoixEntreprise';
import { ChampSaisie } from './ChampSaisie';
import { PROVENANCES, RAISONS_DOUBLON, erreursDeChamps, messageServeur, type AjoutReponse, type DoublonsReponse } from './types';

interface Saisie {
  first_name: string;
  last_name: string;
  email: string;
  phone: string;
  fonction: string;
  provenance: string;
}

const VIDE: Saisie = { first_name: '', last_name: '', email: '', phone: '', fonction: '', provenance: '' };
const RE_EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

/** L'identifiant décide ; le nom l'accompagne pour un serveur qui ne lirait que lui. */
const deLEntreprise = (e: EntrepriseChoisie | null) => (e === null ? {} : { company_id: e.id, organisation: e.denomination ?? '' });

export function AjoutRapideContact({ open, onClose }: { open: boolean; onClose: () => void }) {
  const [saisie, setSaisie] = useState<Saisie>(VIDE);
  const [entreprise, setEntreprise] = useState<EntrepriseChoisie | null>(null);
  const [erreurs, setErreurs] = useState<string[]>([]);
  const client = useQueryClient();

  useEffect(() => {
    if (open) {
      setSaisie(VIDE);
      setEntreprise(null);
      setErreurs([]);
    }
  }, [open]);

  const modifier = (champ: keyof Saisie, valeur: string) => setSaisie((s) => ({ ...s, [champ]: valeur }));
  const differee = useAntiRebond(saisie);
  const assezPourChercher = RE_EMAIL.test(differee.email.trim()) || (differee.first_name.trim() !== '' && differee.last_name.trim() !== '');

  const doublons = useQuery<DoublonsReponse>({
    queryKey: ['crm', 'contacts-doublons', differee.email, differee.first_name, differee.last_name, entreprise?.id],
    enabled: open && assezPourChercher,
    queryFn: async () => {
      const params = new URLSearchParams({ email: differee.email.trim(), prenom: differee.first_name.trim(), nom: differee.last_name.trim(), ...(entreprise === null ? {} : { company_id: String(entreprise.id), organisation: entreprise.denomination ?? '' }) });
      return (await api.get<DoublonsReponse>(`/crm/contacts/doublons?${params.toString()}`)).data;
    },
  });
  // « Aucun doublon » ne doit jamais être affirmé quand la recherche a échoué (V1-11).
  const echecDoublons = assezPourChercher && doublons.error !== null && doublons.data === undefined;
  const propositions = assezPourChercher ? (doublons.data?.data ?? []) : [];

  const envoyer = useMutation({
    mutationFn: async (options: { doublon?: 'fusionner' | 'garder'; fusionnerAvec?: number }) =>
      (await api.post<AjoutReponse>('/crm/contacts', { ...saisie, ...deLEntreprise(entreprise), doublon: options.doublon, fusionner_avec: options.fusionnerAvec })).data,
    onSuccess: (r) => {
      toast.success(r.resultat === 'fusionne' ? 'Fiches fusionnées' : 'Contact ajouté');
      void client.invalidateQueries({ queryKey: ['crm'] });
      onClose();
    },
    onError: (e) => {
      if (reponsePerdue(e)) { setErreurs([CREATION_PERDUE]); void client.invalidateQueries({ queryKey: ['crm'] }); return; }
      const liste = erreursDeChamps(e);
      setErreurs(liste.length > 0 ? liste : [messageServeur(e) ?? 'L’ajout n’a pas pu être enregistré.']);
    },
  });

  const aPerdre = useAvantDePerdre(open && (entreprise !== null || (Object.keys(VIDE) as (keyof Saisie)[]).some((champ) => saisie[champ].trim() !== '')));
  const retenue = useFermetureRetenue(envoyer.isPending, aPerdre.garder(onClose), envoyer.isPaused);

  const verifier = (): boolean => {
    const liste: string[] = [];
    if (saisie.last_name.trim() === '') liste.push('Le nom est obligatoire.');
    if (saisie.email.trim() !== '' && !RE_EMAIL.test(saisie.email.trim())) liste.push('Indiquez une adresse e-mail valide, ou laissez-la vide.');
    if (entreprise === null) liste.push('L’organisation est obligatoire : cherchez l’entreprise, puis choisissez-la dans la liste.');
    if (saisie.provenance === '') liste.push('La provenance est obligatoire : d’où vient cette personne ?');
    setErreurs(liste);
    return liste.length === 0;
  };

  const ajouter = (options: { doublon?: 'fusionner' | 'garder'; fusionnerAvec?: number }) => {
    if (verifier()) envoyer.mutate(options);
  };

  const premier = propositions[0];

  return (
    <Modal
      open={open}
      onClose={retenue.fermer}
      title="Ajouter un contact"
      description="Une fiche en quelques secondes. La provenance est obligatoire."
      size="lg"
      footer={
        <>
          <Button variant="secondary" onClick={retenue.fermer}>
            Annuler
          </Button>
          <Button variant="primary" loading={envoyer.isPending} onClick={() => ajouter(premier ? { doublon: 'garder' } : {})}>
            {premier ? 'Garder les deux fiches' : 'Ajouter ce contact'}
          </Button>
        </>
      }
    >
      <form
        className="grid max-h-[60vh] content-start gap-3 overflow-y-auto -ml-1 px-1 sm:min-h-96 sm:grid-cols-2"
        onSubmit={(e) => {
          e.preventDefault();
          ajouter(premier ? { doublon: 'garder' } : {});
        }}
        noValidate
      >
        <fieldset disabled={envoyer.isPending} className="contents">
        <ChampSaisie label="Prénom">{(id, cls) => <input id={id} className={cls} value={saisie.first_name} onChange={(e) => modifier('first_name', e.target.value)} autoComplete="off" />}</ChampSaisie>
        <ChampSaisie label="Nom" obligatoire>{(id, cls) => <input id={id} className={cls} value={saisie.last_name} onChange={(e) => modifier('last_name', e.target.value)} autoComplete="off" />}</ChampSaisie>
        <ChampSaisie label="E-mail">{(id, cls) => <input id={id} type="email" className={cls} value={saisie.email} onChange={(e) => modifier('email', e.target.value)} autoComplete="off" />}</ChampSaisie>
        {/* Échap ferme d'abord la liste ouverte ; sans cela la fenêtre entière se fermerait avec elle. */}
        <div onKeyDown={(e) => { if (e.key === 'Escape' && e.defaultPrevented) e.stopPropagation(); }}>
          {open ? <ChoixEntreprise libelle="Organisation (obligatoire)" valeur={entreprise} onChange={setEntreprise} disabled={envoyer.isPending} /> : null}
        </div>
        <ChampSaisie label="Téléphone">{(id, cls) => <input id={id} type="tel" maxLength={40} className={cls} value={saisie.phone} onChange={(e) => modifier('phone', e.target.value)} autoComplete="off" />}</ChampSaisie>
        <ChampSaisie label="Fonction">{(id, cls) => <input id={id} className={cls} value={saisie.fonction} onChange={(e) => modifier('fonction', e.target.value)} autoComplete="off" />}</ChampSaisie>
        <ChampSaisie label="Provenance" obligatoire aide="D’où vient cette personne ? Elle sert à justifier la fiche.">
          {(id, cls) => (
            <select id={id} className={cls} value={saisie.provenance} onChange={(e) => modifier('provenance', e.target.value)}>
              <option value="">Choisir…</option>
              {PROVENANCES.map((p) => (
                <option key={p.valeur} value={p.valeur}>
                  {p.libelle}
                </option>
              ))}
            </select>
          )}
        </ChampSaisie>

        {erreurs.length > 0 ? (
          <div role="alert" className="rounded-lg bg-rose-50 p-3 text-sm text-rose-800 ring-1 ring-rose-200 sm:col-span-2">
            <ul className="list-disc pl-4">
              {erreurs.map((e) => (
                <li key={e}>{e}</li>
              ))}
            </ul>
          </div>
        ) : null}

        {echecDoublons ? (
          <div className="sm:col-span-2">
            <QueryErrorState error={doublons.error} contexte="la recherche de doublons" onRetry={() => void doublons.refetch()} />
          </div>
        ) : null}

        {premier ? (
          <div role="status" className="rounded-lg bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-amber-200 sm:col-span-2">
            <p className="font-medium">Cette personne existe peut-être déjà</p>
            <ul className="mt-1 text-sm">
              {propositions.map((d) => (
                <li key={d.id}>
                  {[d.nom_complet, d.email, d.organisation].filter(Boolean).join(' · ')} ({RAISONS_DOUBLON[d.raison]})
                </li>
              ))}
            </ul>
            {saisie.phone.trim() === '' ? null : <p className="mt-2 text-sm">Si la fiche existante a déjà un numéro, celui que vous avez saisi est ignoré à la fusion.</p>}
            <div className="mt-2 flex flex-wrap gap-2">
              <Button type="button" variant="secondary" size="sm" className="h-11 md:h-8" loading={envoyer.isPending} onClick={() => ajouter({ doublon: 'fusionner', fusionnerAvec: premier.id })}>
                Fusionner avec la fiche existante
              </Button>
            </div>
          </div>
        ) : null}
        {/* Entrée au clavier : le bouton de validation est dans le pied de la fenêtre. */}
        <button type="submit" className="sr-only" tabIndex={-1} aria-hidden>
          Valider
        </button>
        </fieldset>
      </form>
      {retenue.avis}
    </Modal>
  );
}
