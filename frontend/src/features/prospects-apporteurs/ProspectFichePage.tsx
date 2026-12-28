/**
 * V2-09 — fiche d'un prospect apporteur d'affaires (écran E-11) : provenance (« vu sur N sites »), correction, opposition par canal, rattachement.
 * Une opposition est DÉFINITIVE : aucun bouton pour la retirer. Un conflit (409) est affiché, jamais avalé : le PUT envoie `updated_at`
 * (verrou optimiste), donc une fiche modifiée entre-temps est refusée au lieu d'être écrasée. Vider le téléphone n'est pas une correction :
 * le champ vide n'est pas envoyé. Un rattachement ne supprime rien ; ensuite on ouvre la fiche principale (l'ancienne n'est plus servie). Le serveur filtre l'espace et la permission.
 */
import { useEffect, useRef, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Link, useNavigate, useParams } from '@tanstack/react-router';
import { Button, Card, HORS_LIGNE, Input, LinkedinMasque, Modal, PageHeader, QueryErrorState, Spinner, SiDroit, useAvantDePerdre } from '@/components/ui';
import { api, qualifierErreur, reponsePerdue } from '@/lib/api';
import { useCleDeGeste } from '@/hooks/useCleDeGeste';
import { ChoixProspect, type ProspectChoisi } from './ChoixProspect';
import { LIBELLES_CHAMPS, LigneOrigine, type Champ, type ValeurVue } from './origines';

interface Fiche {
  id: string;
  site_id: string;
  /** `null` : le profil LinkedIn d'une personne, que ce compte ne voit pas. */
  url: string | null;
  nom: string | null;
  telephone: string | null;
  code_postal: string | null;
  departement: string | null;
  region: string | null;
  vu_sur_sites: number;
  derniere_vue_le?: string | null;
  absente_depuis?: string | null;
  oppositions: string[];
  updated_at: string | null;
  /** V2-04 — d'où vient chaque information ; `retenue` faux : vue ailleurs, jamais écrite sur la fiche. */
  origines?: (ValeurVue & { champ: Champ; retenue: boolean })[];
  a_decider?: number;
  a_plus_tard?: number;
  sources: { site_id: string; url: string | null; vu_le: string | null }[];
}

const CANAUX: { cle: 'email' | 'sms' | 'appel'; libelle: string }[] = [
  { cle: 'email', libelle: 'E-mail (professionnel et grand public)' },
  { cle: 'sms', libelle: 'SMS' },
  { cle: 'appel', libelle: 'Appel (fixe et automatisé)' },
];

/** Adresse : un champ vidé est envoyé vide (`null`), le serveur l'accepte. */
const LIEU = [
  { cle: 'code_postal', libelle: 'Code postal', max: 5, largeur: 'w-32' },
  { cle: 'departement', libelle: 'Département', max: 3, largeur: 'w-32' },
  { cle: 'region', libelle: 'Région', max: 100, largeur: 'w-56' },
] as const;
type Lieu = Partial<Record<(typeof LIEU)[number]['cle'], string>>;

const jour = (date: string) => new Date(date).toLocaleDateString('fr-FR');

const NUMERO_REFUSE = 'Données refusées : vérifiez le numéro (exemple : 06 39 98 00 88, ou +33… pour un numéro à l’étranger).';
/** Champs refusés par le serveur (`erreurs`) : on nomme celui qui est en cause. */
const REFUS: Record<string, string> = {
  nom: 'le nom ne peut pas être vide (200 caractères au plus).',
  code_postal: 'le code postal compte 5 chiffres.',
  departement: 'le département s’écrit 01 à 95, 2A, 2B ou 971 à 976.',
  region: 'la région fait 100 caractères au plus.',
};

const CIBLE_REFUSEE = 'Rattachement refusé : cette fiche n’est plus disponible. Choisissez-en une autre dans la liste.';

function messageErreur(e: unknown, siRefusees: string): string {
  const r = (e as { response?: { status?: number; data?: { message?: string; erreurs?: Record<string, unknown> } } }).response;
  if (r?.status === 409) return r.data?.message === 'numero oppose' ? 'Ce numéro est opposé : la modification est refusée.' : (r.data?.message ?? 'Conflit : la fiche a changé.');
  if (r?.status === 422 && siRefusees === NUMERO_REFUSE) {
    const autres = Object.keys(r.data?.erreurs ?? {}).flatMap((champ) => REFUS[champ] ?? []);
    if (autres.length > 0) return `Données refusées : ${autres.join(' ')}`;
  }
  if (r?.status === 422 || (r?.status === 404 && siRefusees === CIBLE_REFUSEE)) return siRefusees;
  return r?.data?.message ?? 'L’action a échoué.';
}

export function ProspectFichePage() {
  const { prospectId } = useParams({ strict: false });
  const qc = useQueryClient();
  const navigate = useNavigate();
  const cle = ['prospect-apporteur', prospectId];
  const fiche = useQuery({ queryKey: cle, queryFn: async () => (await api.get<{ data: Fiche }>(`/prospects-apporteurs/${prospectId}`)).data.data });
  const [nom, setNom] = useState<string | null>(null);
  const [tel, setTel] = useState<string | null>(null);
  const [lieu, setLieu] = useState<Lieu>({});
  const lieuSaisi = Object.fromEntries(Object.entries(lieu).map(([champ, v]) => [champ, v.trim() === '' ? null : v.trim()]));
  /** L'autre fiche : le nom tapé, puis celle choisie dans la liste. */
  const [cherche, setCherche] = useState('');
  const [vers, setVers] = useState<ProspectChoisi | null>(null);
  const [aOpposer, setAOpposer] = useState<(typeof CANAUX)[number] | null>(null);
  const [attente, setAttente] = useState(false);
  const [erreur, setErreur] = useState<string | null>(null);
  const [message, setMessage] = useState<string | null>(null);
  /** Fiche quittée (l'écran est remonté à chaque fiche) : une réponse tardive n'y ramène pas. */
  const quittee = useRef(false);
  useEffect(() => { quittee.current = false; return () => { quittee.current = true; }; }, []);
  const apres = (texte: string) => () => { setErreur(null); setMessage(texte); void qc.invalidateQueries({ queryKey: cle }); };
  const echec = (e: unknown) => {
    setMessage(null);
    if (!reponsePerdue(e)) { setErreur(messageErreur(e, NUMERO_REFUSE)); return; }
    setErreur('La réponse du serveur s’est perdue : nous ne savons pas si c’est enregistré. Vérifiez la fiche avant de recommencer.');
    void qc.invalidateQueries({ queryKey: cle });
  };

  const aPerdre = useAvantDePerdre((nom !== null && nom !== (fiche.data?.nom ?? '')) || (tel !== null && tel !== (fiche.data?.telephone ?? '')) || LIEU.some((c) => lieu[c.cle] !== undefined && lieu[c.cle] !== (fiche.data?.[c.cle] ?? '')) || cherche.trim() !== '');
  const geste = useCleDeGeste();
  const corriger = useMutation({
    mutationFn: async (saisie: Record<string, string | null>) => {
      const corps = { ...saisie, updated_at: fiche.data?.updated_at ?? null };
      return (await api.put<unknown>(`/prospects-apporteurs/${prospectId}`, corps, geste.pour(corps))).data;
    },
    onSuccess: () => { setNom(null); setTel(null); setLieu({}); apres('Correction enregistrée.')(); }, onError: (e) => echec(e),
  });
  const opposer = useMutation({
    mutationFn: async (canal: string) => (await api.post<unknown>(`/prospects-apporteurs/${prospectId}/opposition`, { canal })).data,
    onSuccess: () => { setAOpposer(null); apres('Opposition enregistrée : elle est définitive.')(); },
    // Réponse perdue : la fiche relue dit si l'opposition est enregistrée. Sinon la fenêtre reste ouverte ; la poser deux fois est sans effet.
    onError: (e, canal) => {
      if (!reponsePerdue(e)) return;
      void fiche.refetch().then((relue) => {
        if (relue.isError || !relue.data?.oppositions.includes(canal)) return;
        setAOpposer((ouverte) => (ouverte?.cle === canal ? null : ouverte));
        apres('Opposition enregistrée : elle est définitive.')();
      });
    },
  });
  /** La fiche rattachée n'est plus servie (404) : on ouvre la fiche principale, sans relire l'ancienne. */
  const ouvrirPrincipale = (cible: string) => {
    // Rattachée : la fiche quittée n'existe plus, rien à demander.
    aPerdre.oublier();
    if (quittee.current) return;
    setErreur(null);
    qc.removeQueries({ queryKey: cle });
    void navigate({ to: '/prospects-apporteurs/$prospectId', params: { prospectId: cible } });
  };
  const rattacher = useMutation({
    mutationFn: async (cible: string) => (await api.post<unknown>(`/prospects-apporteurs/${prospectId}/rattacher`, { vers: cible })).data,
    onSuccess: (_rendu, cible) => ouvrirPrincipale(cible),
    // Réponse perdue : la fiche relue n'est plus servie (404), c'est donc rattaché.
    // Sinon l'erreur se dit sous le bouton, là où l'on vient de cliquer (`rattacher.error`).
    onError: (e, cible) => {
      setMessage(null);
      if (reponsePerdue(e)) void fiche.refetch().then((r) => { if (qualifierErreur(r.error).status === 404) ouvrirPrincipale(cible); });
    },
  });

  const renoncer = () => {
    if (opposer.isPending) { setAttente(true); return; }
    setAOpposer(null);
    if (opposer.error === null) { setMessage('Aucune opposition n’a été enregistrée.'); return; }
    // Une réponse perdue ne dit pas si le serveur a enregistré : on relit la fiche.
    setErreur('L’opposition n’a pas été confirmée par le serveur : vérifiez le canal ci-dessous, et recommencez s’il n’est pas « Opposé ».');
    void qc.invalidateQueries({ queryKey: cle });
  };

  if (fiche.isPending) return <div className="flex justify-center py-12"><Spinner /></div>;
  // Relecture perdue elle aussi : la fiche et la fenêtre d'opposition restent à l'écran.
  if (fiche.error !== null && (fiche.data === undefined || !reponsePerdue(fiche.error))) return <QueryErrorState error={fiche.error} contexte="cette fiche prospect" onRetry={() => void fiche.refetch()} />;
  const f = fiche.data;

  return (
    <div>
      <PageHeader title={f.nom ?? 'Prospect sans nom'} subtitle={`Vu sur ${f.vu_sur_sites} site${f.vu_sur_sites > 1 ? 's' : ''}`} />
      {erreur !== null && <p role="alert" className="mb-4 rounded border border-red-300 bg-red-50 p-3 text-sm text-red-800">{erreur}</p>}
      {fiche.error !== null && (
        <div role="alert" className="mb-4 rounded border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900">La fiche n’a pas pu être relue : ce qui est affiché peut dater d’avant. <Button size="sm" variant="secondary" onClick={() => void fiche.refetch()}>Relire la fiche</Button></div>
      )}
      {message !== null && <p role="status" className="mb-4 text-sm text-green-800">{message}</p>}

      <Card padding="md" className="mb-6">
        <h2 className="mb-3 text-sm font-semibold">D’où vient chaque information</h2>
        {(f.a_decider ?? 0) > 0 && (
          <p className="mb-3 text-sm"><Link to="/prospects-apporteurs/a-verifier" search={{ prospect: f.id }} className="font-semibold underline max-md:inline-flex max-md:min-h-11 max-md:items-center">À vérifier : {f.a_decider} question{f.a_decider === 1 ? '' : 's'} sur cette fiche</Link></p>
        )}
        {(f.a_plus_tard ?? 0) > 0 && (
          <p className="mb-3 text-sm"><Link to="/prospects-apporteurs/a-verifier" search={{ prospect: f.id, vue: 'plus_tard' }} className="underline max-md:inline-flex max-md:min-h-11 max-md:items-center">Remis à plus tard : {f.a_plus_tard} question{f.a_plus_tard === 1 ? '' : 's'} sur cette fiche</Link></p>
        )}
        <dl className="mb-4 space-y-2 text-sm">
          {(f.origines ?? []).map((o, i) => (
            <div key={i} data-testid={`origine-${o.champ}`} className={o.retenue ? '' : 'pl-4 text-slate-600 dark:text-slate-300'}>
              <dt className="inline font-semibold">{o.retenue ? LIBELLES_CHAMPS[o.champ] : `${LIBELLES_CHAMPS[o.champ]}, autre valeur vue`} : </dt>
              <dd className="inline"><span className="break-words">{o.valeur}</span><span className="block text-xs text-slate-600 dark:text-slate-300"><LigneOrigine o={o} /></span></dd>
            </div>
          ))}
        </dl>
        {f.derniere_vue_le ? <p className="mb-2 text-sm">Dernière vue le {jour(f.derniere_vue_le)}</p> : null}
        {f.absente_depuis ? <p className="mb-2 text-sm text-amber-800">N’est plus sur le site depuis le {jour(f.absente_depuis)}</p> : null}
        <h3 className="mb-1 text-xs font-semibold">Pages où la fiche a été vue</h3>
        <ul className="text-sm">
          {f.sources.map((s) => (<li key={`${s.site_id}-${s.url}`}>{s.url ?? <LinkedinMasque />}</li>))}
          {f.sources.length === 0 && <li>{f.url ?? <LinkedinMasque />}</li>}
        </ul>
      </Card>

      <SiDroit
        droit="modifier"
        sinon={
          <Card padding="md" className="mb-6">
            <h2 className="mb-3 text-sm font-semibold">Téléphone</h2>
            <p className="text-sm" data-testid="telephone-en-lecture">{f.telephone ?? '—'}</p>
          </Card>
        }
      >
      <Card padding="md" className="mb-6">
        <h2 className="mb-3 text-sm font-semibold">Corriger</h2>
        <div className="flex flex-wrap items-end gap-3">
          <label className="flex flex-col gap-1 text-xs font-semibold">Nom
            <Input aria-label="Nom" value={nom ?? f.nom ?? ''} maxLength={200} onChange={(e) => setNom(e.target.value)} className="w-64" />
          </label>
          <label className="flex flex-col gap-1 text-xs font-semibold">Téléphone
            <Input aria-label="Téléphone" value={tel ?? f.telephone ?? ''} placeholder="06 39 98 00 88" onChange={(e) => setTel(e.target.value)} className="w-48" />
          </label>
          {LIEU.map((c) => (
            <label key={c.cle} className="flex flex-col gap-1 text-sm md:text-xs font-semibold">{c.libelle}
              <Input aria-label={c.libelle} value={lieu[c.cle] ?? f[c.cle] ?? ''} maxLength={c.max} onChange={(e) => setLieu((avant) => ({ ...avant, [c.cle]: e.target.value }))} className={c.largeur} />
            </label>
          ))}
          <Button variant="secondary" className="max-md:h-11" disabled={corriger.isPending || (nom === null && (tel === null || tel.trim() === '') && Object.keys(lieu).length === 0)}
            onClick={() => corriger.mutate({ ...(nom !== null ? { nom } : {}), ...(tel !== null && tel.trim() !== '' ? { telephone: tel.trim() } : {}), ...lieuSaisi })}>
            Enregistrer la correction
          </Button>
        </div>
      </Card>
      </SiDroit>

      <Card padding="md" className="mb-6">
        <h2 className="mb-3 text-sm font-semibold">Opposition par canal (définitive)</h2>
        <ul className="space-y-2 text-sm">
          {CANAUX.map((c) => {
            const oppose = f.oppositions.includes(c.cle);
            return (
              <li key={c.cle} className={oppose ? 'flex min-h-8 flex-wrap items-center gap-2 text-slate-500' : 'flex min-h-8 flex-wrap items-center gap-2'} data-testid={`canal-${c.cle}`}>
                <span>{c.libelle}</span>
                {oppose ? <strong>Opposé</strong> : (
                  <SiDroit droit="modifier">
                  <Button variant="secondary" size="sm" className="max-md:h-11" disabled={opposer.isPending} aria-label={`Poser l’opposition ${c.cle}`}
                    onClick={() => { setMessage(null); setErreur(null); setAttente(false); opposer.reset(); setAOpposer(c); }}>Poser l’opposition</Button>
                  </SiDroit>
                )}
              </li>
            );
          })}
        </ul>
      </Card>

      {/* Un échec laisse la fenêtre ouverte, avec sa raison ; fermer sans confirmer se dit : une opposition ne se perd jamais en silence. */}
      <Modal
        open={aOpposer !== null}
        onClose={renoncer}
        title="Poser une opposition définitive ?"
        description={`${f.nom ?? 'Ce prospect'} ne sera plus jamais contacté par ce canal : ${aOpposer?.libelle ?? ''}. Personne ne pourra retirer cette opposition.`}
        footer={
          <>
            <Button variant="secondary" disabled={opposer.isPending} onClick={renoncer}>Annuler</Button>
            <Button variant="destructive" loading={opposer.isPending} onClick={() => { if (aOpposer !== null) opposer.mutate(aOpposer.cle); }}>Confirmer l’opposition</Button>
          </>
        }
      >
        {opposer.isPaused ? <p role="status" className="text-sm">{HORS_LIGNE}</p> : attente && opposer.isPending ? <p role="status" className="text-sm">Enregistrement en cours : cette fenêtre reste ouverte jusqu’à la réponse du serveur, pour que l’opposition ne se perde pas.</p> : null}
        {opposer.error !== null ? <p role="alert" className="text-sm text-red-800">{reponsePerdue(opposer.error)
            ? `La réponse du serveur s’est perdue : nous ne savons pas si l’opposition est enregistrée. Confirmez de nouveau : la demander deux fois est sans risque.${fiche.error !== null ? ' La fiche n’a pas pu être relue.' : ''}`
            : <>L’opposition n’est pas encore enregistrée : {messageErreur(opposer.error, 'demande refusée.')} Réessayez.</>}</p> : null}
      </Modal>

      <SiDroit droit="modifier">
      <Card padding="md">
        <h2 className="mb-1 text-sm font-semibold">Rattacher à une autre fiche</h2>
        <p className="mb-3 text-sm text-slate-600 dark:text-slate-300">Si c’est la même personne : l’autre fiche reste, avec les pages des deux. Celle-ci est gardée mais disparaît des listes.</p>
        <ChoixProspect sauf={f.id} choisi={vers} saisie={cherche} onSaisie={(texte) => { setCherche(texte); setVers(null); rattacher.reset(); }} onChoix={(fiche) => { setCherche(fiche.nom); setVers(fiche); }} />
        <Button variant="secondary" className="mt-3 max-md:h-11" disabled={rattacher.isPending || vers === null} onClick={() => { if (vers !== null) rattacher.mutate(vers.id); }}>Rattacher</Button>
        {rattacher.error !== null ? (
          <p role="alert" className="mt-3 rounded border border-red-300 bg-red-50 p-3 text-sm text-red-800">
            {reponsePerdue(rattacher.error) ? 'La réponse du serveur s’est perdue : nous ne savons pas si c’est enregistré. Vérifiez la fiche avant de recommencer.' : messageErreur(rattacher.error, CIBLE_REFUSEE)}
          </p>
        ) : null}
      </Card>
      </SiDroit>
    </div>
  );
}
