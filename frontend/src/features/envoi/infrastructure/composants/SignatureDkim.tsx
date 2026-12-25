/**
 * EM-14 — signature DKIM d'un domaine. La clé secrète est créée et reste sur le serveur d'envoi : l'écran ne montre que l'enregistrement
 * DNS à copier. Créer demande le code à usage unique envoyé au propriétaire ; il part en en-tête et ne reste pas à l'écran.
 */
import { useState, type FormEvent } from 'react';
import { isAxiosError } from 'axios';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Button, Modal, StatusPill, useFermetureRetenue } from '@/components/ui';
import { api, reponsePerdue } from '@/lib/api';
import { ENTETE_CONFIRMATION } from '@/lib/confirmation-forte';
import type { components } from '@/features/envoi/api/infrastructure';
import { BOUTON_TACTILE, ChampTexte, MessageErreur } from './Formulaire';
import { messageErreur } from './format';
import { useDroitsBoites } from './permissions';

type ClesDkim = components['schemas']['ClesDkim'];
type Role = components['schemas']['RoleDkim'];

const NOM: Record<Role, string> = { principal: 'clé principale', secours: 'clé de secours' };
const ROLES: readonly Role[] = ['principal', 'secours'];
const REFAIRE = 'La réponse s’est perdue. Refaites la demande : si la clé a été créée, elle sera retrouvée.';

function phrase(e: unknown): string {
  if (reponsePerdue(e)) return REFAIRE;
  const d = isAxiosError(e) ? (e.response?.data as { error?: string; message?: string } | undefined) : undefined;
  // Ces deux pannes ont leur propre phrase : la phrase générique dirait à tort que rien n'a changé.
  return (d?.error === 'serveur_injoignable' || d?.error === 'courriel_indisponible') && d.message ? d.message : messageErreur(e);
}

function Creation({ domaineId, role, fermer }: { domaineId: string; role: Role; fermer: () => void }) {
  const client = useQueryClient();
  const [code, setCode] = useState('');
  const demander = useMutation({ mutationFn: () => api.post(`/envoi/domaines/${domaineId}/dkim/code`, { role }) });
  const creer = useMutation({
    mutationFn: (c: string) => api.post(`/envoi/domaines/${domaineId}/dkim`, { role }, { headers: { [ENTETE_CONFIRMATION]: c } }),
    onSuccess: async () => {
      await client.invalidateQueries({ queryKey: ['envoi'] }); // le feu vert a pu changer aussi
      fermer();
    },
    onError: () => client.invalidateQueries({ queryKey: ['envoi'] }), // réponse perdue : le feu vert est retiré, l'écran doit le montrer
    onSettled: () => setCode(''),
  });
  const retenue = useFermetureRetenue(demander.isPending || creer.isPending, fermer);
  const erreur = creer.error ?? demander.error;
  const envoyer = (e: FormEvent) => {
    e.preventDefault();
    if (demander.isSuccess) creer.mutate(code);
    else demander.mutate();
  };
  return (
    <Modal open onClose={retenue.fermer} title={`Créer la ${NOM[role]}`} description="Le serveur d’envoi crée la clé et garde sa partie secrète. Une clé existante n’est jamais remplacée.">
      <form className="space-y-3" onSubmit={envoyer} autoComplete="off">
        <p className="text-sm text-slate-700">Un code part par e-mail au propriétaire. Il ne vaut que pour cette clé et ce domaine. Si un feu vert est en place, il sera retiré.</p>
        {demander.isSuccess ? (
          <ChampTexte label="Code reçu par e-mail" aide="Valable 10 minutes, une seule fois." inputMode="numeric" autoComplete="one-time-code" value={code} onChange={(e) => setCode(e.target.value.trim())} />
        ) : null}
        {erreur ? <MessageErreur>{phrase(erreur)}</MessageErreur> : null}
        {retenue.avis}
        <div className="flex flex-wrap justify-end gap-2">
          <Button type="button" variant="secondary" className={BOUTON_TACTILE} onClick={retenue.fermer}>Fermer</Button>
          {creer.isError ? <Button type="button" variant="secondary" className={BOUTON_TACTILE} loading={demander.isPending} onClick={() => { creer.reset(); demander.mutate(); }}>Recevoir un autre code</Button> : null}
          <Button type="submit" variant="primary" className={BOUTON_TACTILE} loading={demander.isPending || creer.isPending} disabled={demander.isSuccess && code === ''}>
            {demander.isSuccess ? 'Créer la clé' : 'Recevoir le code'}
          </Button>
        </div>
      </form>
    </Modal>
  );
}

function Copier({ texte, quoi, role }: { texte: string; quoi: string; role: Role }) {
  const [etat, setEtat] = useState<'' | 'Copié.' | 'Copie impossible : sélectionnez le texte.'>('');
  const copier = async () => {
    try {
      await navigator.clipboard.writeText(texte);
      setEtat('Copié.');
    } catch {
      setEtat('Copie impossible : sélectionnez le texte.');
    }
  };
  return (
    <span className="inline-flex items-center gap-2">
      <Button variant="secondary" className={BOUTON_TACTILE} aria-label={`Copier ${quoi} (${NOM[role]})`} onClick={() => void copier()}>Copier {quoi}</Button>
      <span role="status" className="text-xs text-slate-600">{etat}</span>
    </span>
  );
}

function Contenu({ etat, domaineId }: { etat: ClesDkim; domaineId: string }) {
  const droits = useDroitsBoites();
  const [ouverte, setOuverte] = useState<Role | null>(null);
  const cle = (r: Role) => etat.cles.find((c) => c.role === r);
  const uneCreee = etat.cles.some((c) => c.enregistrement);
  return (
    <div className="mt-3 space-y-4">
      {!etat.disponible ? <p className="text-sm text-slate-700">{etat.message}</p> : null}
      {ROLES.map((role) => {
        const c = cle(role);
        const e = c?.enregistrement;
        if (!e && !etat.disponible) return null;
        return (
          <div key={role} className="rounded-lg p-3 ring-1 ring-slate-200">
            <h3 className="text-sm font-semibold text-slate-900">{role === 'principal' ? 'Clé principale' : 'Clé de secours'} {e ? <StatusPill tone="success">Créée</StatusPill> : null}</h3>
            {role === 'secours' ? <p className="mt-1 text-xs text-slate-600">À publier aussi : elle permet de changer de clé sans coupure.</p> : null}
            {e ? (
              <dl className="mt-2 space-y-2 text-sm">
                <div><dt className="text-xs text-slate-500">Sélecteur</dt><dd><code className="font-semibold text-slate-900">{c.selecteur}</code></dd></div>
                <div><dt className="text-xs text-slate-500">Type</dt><dd className="font-semibold text-slate-900">{e.type}</dd></div>
                <div><dt className="text-xs text-slate-500">Nom</dt><dd className="space-y-1"><code className="block break-all rounded bg-slate-50 px-2 py-1 text-xs text-slate-700">{e.nom}</code><Copier texte={e.nom} quoi="le nom" role={role} /></dd></div>
                <div><dt className="text-xs text-slate-500">Valeur</dt><dd className="space-y-1"><code className="block break-all rounded bg-slate-50 px-2 py-1 text-xs text-slate-700">{e.valeur}</code><Copier texte={e.valeur} quoi="la valeur" role={role} /></dd></div>
              </dl>
            ) : (
              <div className="mt-2 space-y-2">
                {c ? <p className="text-sm text-amber-800">La dernière demande n’a pas abouti. Refaites-la : si la clé a été créée, elle sera retrouvée.</p> : null}
                {droits.reactiver ? <Button variant="secondary" className={BOUTON_TACTILE} onClick={() => setOuverte(role)}>Créer la {NOM[role]}</Button> : null}
                {droits.charges && !droits.reactiver ? <p className="text-xs text-slate-600">Seul le propriétaire de l’espace peut créer une clé.</p> : null}
              </div>
            )}
          </div>
        );
      })}
      {uneCreee ? (
        <div className="text-sm text-slate-700">
          <p className="font-semibold">Et ensuite, dans cet ordre :</p>
          <ol className="list-decimal space-y-1 pl-5">
            <li>Créez ces enregistrements chez l’hébergeur du domaine.</li>
            <li>Faites mettre les deux clés en service par le responsable du serveur d’envoi.</li>
            <li>Page « Feu vert » : marquez fait le point « Clés DKIM ».</li>
            <li>Lancez un nouvel essai à blanc, puis redonnez le feu vert. Un essai fait avant ne compte pas.</li>
          </ol>
        </div>
      ) : null}
      {ouverte ? <Creation domaineId={domaineId} role={ouverte} fermer={() => setOuverte(null)} /> : null}
    </div>
  );
}

export function SignatureDkim({ domaineId }: { domaineId: string }) {
  const requete = useQuery({ queryKey: ['envoi', 'domaines', domaineId, 'dkim'], queryFn: async () => (await api.get<ClesDkim>(`/envoi/domaines/${domaineId}/dkim`)).data });
  return (
    <section aria-labelledby="dkim-titre" className="rounded-xl bg-white p-4 ring-1 ring-slate-200">
      <h2 id="dkim-titre" className="text-lg font-bold text-slate-900">Signature des e-mails (DKIM)</h2>
      <p className="mt-1 text-sm text-slate-600">Elle prouve aux messageries que vos e-mails viennent bien de vous. La partie secrète de la clé ne quitte jamais le serveur d’envoi : ici, seulement ce qui est à copier chez l’hébergeur de votre domaine.</p>
      {requete.isError ? <div className="mt-3"><MessageErreur>La signature n’a pas pu être lue. Rechargez la page.</MessageErreur></div> : null}
      {requete.data ? <Contenu etat={requete.data} domaineId={domaineId} /> : null}
    </section>
  );
}
