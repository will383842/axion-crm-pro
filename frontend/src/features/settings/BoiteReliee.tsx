import { useState, type FormEvent } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import { Button, Card, CardEyebrow, CardHeader, CardTitle, Input, Modal, QueryErrorState, StatusPill } from '@/components/ui';
import { api, messageApiLisible } from '@/lib/api';

type Etat = 'branchee' | 'en_panne' | 'mot_de_passe_refuse';
interface Boite {
  adresse: string;
  hote: string;
  avec_texte: boolean;
  etat: Etat;
  point_rouge: boolean;
  branchee_le: string;
  derniere_lecture_le: string | null;
}
interface Reponse {
  disponible: boolean;
  boite: Boite | null;
}

const CLE = ['compte', 'boite'];
const SERVICES = [
  { hote: 'imap.gmail.com', nom: 'Gmail' },
  { hote: 'imappro.zoho.eu', nom: 'Zoho Europe, adresse de votre entreprise' },
  { hote: 'imap.zoho.eu', nom: 'Zoho Europe, adresse personnelle' },
  { hote: 'imappro.zoho.com', nom: 'Zoho hors d’Europe, adresse de votre entreprise' },
  { hote: 'imap.zoho.com', nom: 'Zoho hors d’Europe, adresse personnelle' },
] as const;
const quand = (iso: string) => new Date(iso).toLocaleString('fr-FR', { day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit' });
const raison = (e: unknown) => messageApiLisible(e) ?? 'Cela n’a pas marché. Réessayez dans un instant.';

/** EM-16 — « Ma boîte e-mail » : brancher, voir l'état, débrancher. Absente tant que la fonction est éteinte et qu'aucune boîte n'est branchée. */
export function BoiteReliee() {
  const qc = useQueryClient();
  const [aDebrancher, setADebrancher] = useState(false);
  const lu = useQuery({
    queryKey: CLE,
    queryFn: async () => (await api.get<{ data: Reponse }>('/compte/boite')).data.data,
    // La première lecture se fait en arrière-plan : l'écran la suit jusqu'à sa fin, deux minutes au plus.
    refetchInterval: (q) => (q.state.data?.boite?.etat === 'branchee' && q.state.data.boite.derniere_lecture_le === null && q.state.dataUpdateCount < 25 ? 5_000 : false),
  });
  const recu = (r: { data: { data: Reponse } }) => qc.setQueryData(CLE, r.data.data);
  const lire = useMutation({
    mutationFn: () => api.post<{ data: Reponse }>('/compte/boite/lire'),
    onSuccess: (r) => {
      recu(r);
      toast.success('Lecture demandée. Le résultat s’affiche dans un instant.');
    },
    onError: (e) => toast.error(raison(e)),
  });
  const debrancher = useMutation({
    mutationFn: () => api.delete<{ data: Reponse }>('/compte/boite'),
    onSuccess: (r) => {
      recu(r);
      setADebrancher(false);
      toast.success('Boîte débranchée.');
    },
  });

  if (lu.error !== null && lu.data === undefined) return <QueryErrorState error={lu.error} contexte="votre boîte e-mail" onRetry={() => void lu.refetch()} />;
  if (lu.data === undefined || (!lu.data.disponible && lu.data.boite === null)) return null;
  const { disponible, boite } = lu.data;

  return (
    <Card>
      <CardHeader>
        <div>
          <CardEyebrow>Mon compte</CardEyebrow>
          <CardTitle className="mt-1 text-base">Ma boîte e-mail</CardTitle>
        </div>
        {boite !== null ? <Pastille boite={boite} /> : null}
      </CardHeader>
      <p className="mb-4 text-sm text-slate-600 dark:text-slate-300">
        Reliez votre boîte Gmail ou Zoho pour retrouver ici les e-mails que vous avez envoyés à des contacts déjà présents dans le CRM. Nous lisons seulement vos
        messages envoyés&nbsp;: rien n’est modifié dans votre boîte, et rien ne part d’ici.
      </p>
      {boite === null ? (
        <Brancher />
      ) : (
        <div className="space-y-4 text-sm">
          <p className="text-slate-700 dark:text-slate-300">
            <span className="font-medium">{boite.adresse}</span>, branchée le {quand(boite.branchee_le)}.{' '}
            {boite.derniere_lecture_le === null ? 'Pas encore lue.' : `Dernière lecture le ${quand(boite.derniere_lecture_le)}.`}{' '}
            {boite.avec_texte ? 'L’objet et le texte de vos messages sont gardés.' : 'Seul l’objet de vos messages est gardé.'}
          </p>
          {!disponible ? <p>La lecture est arrêtée pour le moment. Vous pouvez débrancher votre boîte.</p> : null}
          {disponible && boite.etat === 'en_panne' ? <p role="alert">Nous n’arrivons pas à lire votre boîte. Réessayez dans quelques minutes.</p> : null}
          {disponible && boite.etat === 'mot_de_passe_refuse' ? (
            <>
              <p role="alert">Le mot de passe a été refusé. Nous n’essaierons plus tant que vous ne l’aurez pas saisi de nouveau.</p>
              <Brancher boite={boite} />
            </>
          ) : null}
          <div className="flex flex-wrap justify-end gap-2 border-t border-slate-100 pt-4 dark:border-slate-800">
            {disponible && boite.etat !== 'mot_de_passe_refuse' ? (
              <Button variant="secondary" loading={lire.isPending} onClick={() => lire.mutate()}>
                {boite.etat === 'en_panne' ? 'Réessayer' : 'Lire maintenant'}
              </Button>
            ) : null}
            <Button variant="secondary" onClick={() => setADebrancher(true)}>
              Débrancher
            </Button>
          </div>
        </div>
      )}
      {aDebrancher ? (
        <Modal
          open
          onClose={() => setADebrancher(false)}
          title="Débrancher votre boîte ?"
          description="Nous ne la lirons plus et son mot de passe sera effacé. Les e-mails déjà retrouvés restent dans l’historique."
          footer={
            <>
              <Button variant="secondary" onClick={() => setADebrancher(false)}>
                Annuler
              </Button>
              <Button variant="primary" loading={debrancher.isPending} onClick={() => debrancher.mutate()}>
                Oui, débrancher
              </Button>
            </>
          }
        >
          {debrancher.error !== null ? <p role="alert">{raison(debrancher.error)}</p> : null}
        </Modal>
      ) : null}
    </Card>
  );
}

function Pastille({ boite }: { boite: Boite }) {
  if (boite.point_rouge) return <StatusPill tone="danger">{boite.etat === 'en_panne' ? 'Ne répond pas' : 'Mot de passe refusé'}</StatusPill>;
  return boite.derniere_lecture_le === null ? <StatusPill tone="running">Première lecture en cours</StatusPill> : <StatusPill tone="success">Branchée</StatusPill>;
}

/** Première saisie, ou nouvelle saisie du mot de passe d'une boîte qui l'a refusé (`boite`) : son adresse ne change pas. */
function Brancher({ boite }: { boite?: Boite }) {
  const qc = useQueryClient();
  const [hote, setHote] = useState<string>(boite?.hote ?? SERVICES[0].hote);
  const [adresse, setAdresse] = useState(boite?.adresse ?? '');
  const [motDePasse, setMotDePasse] = useState('');
  const [avecTexte, setAvecTexte] = useState(boite?.avec_texte ?? false);
  const envoi = useMutation({
    mutationFn: () => api.post<{ data: Reponse }>('/compte/boite', { hote, adresse, mot_de_passe: motDePasse, avec_texte: avecTexte }),
    onSuccess: (r) => qc.setQueryData(CLE, r.data.data),
    onSettled: () => setMotDePasse(''), // jamais gardé à l'écran
  });
  const soumettre = (e: FormEvent) => {
    e.preventDefault();
    envoi.mutate();
  };

  return (
    <form onSubmit={soumettre} className="space-y-4 text-sm" aria-label="Brancher ma boîte">
      {boite === undefined ? (
        <>
          <label className="block">
            <span className="mb-1 block font-medium text-slate-700 dark:text-slate-300">Votre messagerie</span>
            <select
              className="block min-h-11 w-full rounded-lg border border-slate-300 bg-white px-2 md:min-h-9 dark:border-slate-700 dark:bg-slate-900"
              value={hote}
              onChange={(e) => setHote(e.target.value)}
            >
              {SERVICES.map((s) => (
                <option key={s.hote} value={s.hote}>
                  {s.nom}
                </option>
              ))}
            </select>
          </label>
          <label className="block">
            <span className="mb-1 block font-medium text-slate-700 dark:text-slate-300">Votre adresse e-mail</span>
            <Input type="email" required value={adresse} onChange={(e) => setAdresse(e.target.value)} autoComplete="off" />
          </label>
        </>
      ) : null}
      <label className="block">
        <span className="mb-1 block font-medium text-slate-700 dark:text-slate-300">Mot de passe d’application</span>
        <Input type="password" required value={motDePasse} onChange={(e) => setMotDePasse(e.target.value)} autoComplete="off" aria-describedby="aide-mot-de-passe" />
        <span id="aide-mot-de-passe" className="mt-1 block text-xs text-slate-500">
          Ce n’est pas votre mot de passe habituel&nbsp;: créez-en un dans les réglages de sécurité de Google ou de Zoho. Il est chiffré et ne sera plus jamais affiché.
        </span>
      </label>
      <label className="flex items-start gap-2">
        <input type="checkbox" className="mt-0.5" checked={avecTexte} onChange={(e) => setAvecTexte(e.target.checked)} />
        <span>Garder aussi le texte de mes messages (chiffré, sans les messages auxquels je réponds). Sinon, seul l’objet est gardé.</span>
      </label>
      {envoi.error !== null ? (
        <p role="alert" className="text-rose-700 dark:text-rose-300">
          {raison(envoi.error)}
        </p>
      ) : null}
      <div className="flex justify-end">
        <Button type="submit" variant="primary" loading={envoi.isPending}>
          {boite === undefined ? 'Brancher ma boîte' : 'Enregistrer le mot de passe'}
        </Button>
      </div>
    </form>
  );
}
