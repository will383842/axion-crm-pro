/**
 * EM-13 — « Accès au serveur d'envoi » en deux temps : (1) les cinq valeurs, puis « Recevoir un code » ; (2) le code.
 * Les secrets vivent dans l'état LOCAL de l'étape 1 seulement : vidés dès que la demande est partie, jamais relus (l'API ne les rend pas),
 * ni cache de requêtes, ni stockage du navigateur, ni adresse.
 */
import { useId, useState, type FormEvent } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { isAxiosError } from 'axios';
import { Server } from 'lucide-react';
import { Button, Modal, StatusPill, useFermetureRetenue, type StatusTone } from '@/components/ui';
import { api, GESTE_PERDU, reponsePerdue } from '@/lib/api';
import { CLES, useAccesServeur, type AccesServeurs } from '@/features/envoi/conformite/composants/api';
import { Annonce, Bloc, CLASSE_BOUTON_MOBILE, Etat } from '@/features/envoi/conformite/composants/commun';
import { dateEtHeure } from '@/features/envoi/conformite/composants/format';
import { BOUTON_TACTILE, ChampTexte, MessageErreur } from '@/features/envoi/infrastructure/composants/Formulaire';
import { useDroitsBoites } from '@/features/envoi/infrastructure/composants/permissions';

type Serveur = AccesServeurs['serveurs'][number];
type Geste = 'pose' | 'retire';

const ETATS: Record<Serveur['acces'], { libelle: string; ton: StatusTone; detail: string }> = {
  enregistre: { libelle: 'Enregistré', ton: 'success', detail: 'L’accès est enregistré dans le CRM.' },
  illisible: { libelle: 'À refaire', ton: 'danger', detail: 'L’accès enregistré ne peut plus être lu : sa clé de chiffrement manque ou a changé. Rien ne part.' },
  environnement: { libelle: 'Réglé hors du CRM', ton: 'info', detail: 'L’accès vient des réglages du serveur du CRM.' },
  aucun: { libelle: 'À faire', ton: 'warning', detail: 'Aucun accès : rien ne peut partir par ce serveur.' },
};
const DEFAUT = 'L’accès n’a pas pu être changé. Rien n’a été modifié. Réessayez dans un instant.';

/** Le message du serveur, sauf en panne imprévue (5xx autre que 503). */
function messageAcces(e: unknown): string {
  if (!isAxiosError(e)) return DEFAUT;
  const statut = e.response?.status ?? 0;
  if (statut === 403) return 'Seul le propriétaire de l’espace peut changer cet accès.';
  const { error, message } = (e.response?.data ?? {}) as { error?: unknown; message?: unknown };
  return [409, 422, 429, 503].includes(statut) && typeof error === 'string' && typeof message === 'string' ? message : DEFAUT;
}

function ChampPem({ label, aide, value, changer }: { label: string; aide: string; value: string; changer: (v: string) => void }) {
  const id = useId();
  return (
    <div className="flex flex-col gap-1">
      <label htmlFor={id} className="text-xs font-medium text-slate-700">{label}</label>
      <textarea id={id} rows={3} value={value} onChange={(e) => changer(e.target.value)} aria-describedby={`${id}-aide`} autoComplete="off" spellCheck={false}
        className="w-full rounded-lg px-3 py-2 font-mono text-base md:text-xs text-slate-900 ring-1 ring-slate-300 focus:outline-none focus:ring-2 focus:ring-produit" />
      <p id={`${id}-aide`} className="text-sm text-slate-500">{aide}</p>
    </div>
  );
}

const VIDE = { url: '', secret: '', ac: '', certificat: '', cle_privee: '' };

function Formulaire({ source, geste, fermer, reussi }: { source: string; geste: Geste; fermer: () => void; reussi: (message: string) => void }) {
  const client = useQueryClient();
  const [valeurs, setValeurs] = useState(VIDE);
  const [demande, setDemande] = useState<string | null>(null);
  const [code, setCode] = useState('');
  const [occupe, setOccupe] = useState(false);
  const [erreur, setErreur] = useState<string | null>(null);
  const retenue = useFermetureRetenue(occupe, fermer);
  const changer = (champ: keyof typeof VIDE) => (v: string) => setValeurs((a) => ({ ...a, [champ]: v }));
  const pret = demande === null ? geste === 'retire' || Object.values(valeurs).every((v) => v.trim() !== '') : /^[0-9]{6}$/.test(code);

  const envoyer = async (e: FormEvent) => {
    e.preventDefault();
    if (occupe || !pret) return;
    setOccupe(true);
    setErreur(null);
    try {
      if (demande === null) {
        const r = await api.post<{ demande_id: string }>('/envoi/reglages/serveur-acces/code', { source, geste, ...(geste === 'pose' ? valeurs : {}) });
        setValeurs(VIDE);
        setDemande(r.data.demande_id);
      } else {
        const r = await api.post<AccesServeurs>(`/envoi/reglages/serveur-acces/${demande}/confirmer`, { code });
        client.setQueryData(CLES.accesServeur, r.data);
        void client.invalidateQueries({ queryKey: ['envoi'] });
        reussi(geste === 'pose' ? 'Accès enregistré. Le feu vert est retiré : donnez-le de nouveau après un essai.' : 'Accès retiré. Le feu vert est retiré.');
      }
    } catch (err) {
      setErreur(reponsePerdue(err) ? `${GESTE_PERDU} Fermez cette fenêtre et regardez l’état affiché.` : messageAcces(err));
      if (reponsePerdue(err)) void client.invalidateQueries({ queryKey: ['envoi'] });
      setCode('');
    } finally {
      setOccupe(false);
    }
  };

  return (
    <Modal open onClose={retenue.fermer} title={geste === 'pose' ? 'Enregistrer l’accès au serveur' : 'Retirer l’accès au serveur'}
      description="Un code part au propriétaire de l’espace. Rien ne change avant ce code. Tout changement retire le feu vert.">
      <form className="space-y-3" autoComplete="off" onSubmit={(e) => { void envoyer(e); }}>
        <fieldset disabled={occupe} className="min-w-0 space-y-3">
          {demande !== null ? (
            <ChampTexte label="Code reçu par courriel" value={code} onChange={(e) => setCode(e.target.value.replace(/\D/g, '').slice(0, 6))} inputMode="numeric" autoComplete="one-time-code" aide="Valable 10 minutes, cinq essais au plus." />
          ) : geste === 'pose' ? (
            <>
              <ChampTexte label="Adresse du serveur" value={valeurs.url} onChange={(e) => changer('url')(e.target.value)} placeholder="https://…" autoComplete="off" aide="Commence par https, sans rien après le nom." />
              <ChampTexte label="Secret partagé" type="password" value={valeurs.secret} onChange={(e) => changer('secret')(e.target.value)} autoComplete="new-password" aide="Le même que sur le serveur d’envoi. Il ne sera jamais réaffiché." />
              <ChampPem label="Autorité de certification" value={valeurs.ac} changer={changer('ac')} aide="Collez le contenu du fichier ac.pem." />
              <ChampPem label="Certificat du CRM" value={valeurs.certificat} changer={changer('certificat')} aide="Collez le contenu du fichier client.pem." />
              <ChampPem label="Clé privée du CRM" value={valeurs.cle_privee} changer={changer('cle_privee')} aide="Collez le contenu du fichier client.key. Elle ne sera jamais réaffichée." />
            </>
          ) : (
            <p className="text-sm text-slate-700">Le CRM oubliera cet accès. S’il existe un accès réglé hors du CRM, il servira de nouveau.</p>
          )}
        </fieldset>
        {erreur ? <MessageErreur>{erreur}</MessageErreur> : null}
        {retenue.avis}
        <div className="flex justify-end gap-2">
          <Button type="button" variant="secondary" className={BOUTON_TACTILE} onClick={retenue.fermer}>Annuler</Button>
          <Button type="submit" variant="primary" className={BOUTON_TACTILE} loading={occupe} disabled={!pret}>
            {demande === null ? 'Recevoir un code' : geste === 'pose' ? 'Enregistrer l’accès' : 'Retirer l’accès'}
          </Button>
        </div>
      </form>
    </Modal>
  );
}

export function AccesServeur() {
  const requete = useAccesServeur();
  const droits = useDroitsBoites();
  const [ouvert, setOuvert] = useState<{ source: string; geste: Geste } | null>(null);
  const [message, setMessage] = useState<string | null>(null);
  const ouvrir = (source: string, geste: Geste) => { setMessage(null); setOuvert({ source, geste }); };
  return (
    <Bloc titre="Accès au serveur d’envoi" icone={<Server className="h-5 w-5" />}>
      <Etat requete={requete} contexte="l’accès au serveur d’envoi" lignes={1}>
        {(a) => (
          <div className="space-y-3 text-sm">
            {!a.cle_posee ? <p className="text-slate-600">Enregistrement impossible pour le moment : la clé de chiffrement des accès n’est pas posée sur le serveur du CRM. L’administrateur doit la poser.</p> : null}
            {a.serveurs.length === 0 ? <p className="text-slate-600">Aucun serveur n’est inscrit dans cet espace. L’administrateur l’inscrit d’abord.</p> : null}
            <ul className="divide-y divide-slate-100">
              {a.serveurs.map((s) => (
                <li key={s.source} className="flex flex-wrap items-center gap-3 py-2">
                  <span className="min-w-0 basis-full sm:flex-1 sm:basis-0">
                    <span className="block font-medium text-slate-900">{s.source}{s.actif ? '' : ' (arrêté)'}</span>
                    <span className="block text-sm text-slate-500">{ETATS[s.acces].detail}{s.enregistre_le ? ` Le ${dateEtHeure(s.enregistre_le)}.` : ''}</span>
                  </span>
                  <StatusPill tone={ETATS[s.acces].ton}>{ETATS[s.acces].libelle}</StatusPill>
                  {droits.reactiver && a.cle_posee ? <Button variant="secondary" className={CLASSE_BOUTON_MOBILE} onClick={() => ouvrir(s.source, 'pose')}>{s.acces === 'enregistre' ? 'Changer' : 'Enregistrer un accès'}</Button> : null}
                  {droits.reactiver && (s.acces === 'enregistre' || s.acces === 'illisible') ? <Button variant="ghost" className={CLASSE_BOUTON_MOBILE} onClick={() => ouvrir(s.source, 'retire')}>Retirer</Button> : null}
                </li>
              ))}
            </ul>
          </div>
        )}
      </Etat>
      <Annonce message={message} />
      {ouvert ? <Formulaire source={ouvert.source} geste={ouvert.geste} fermer={() => setOuvert(null)} reussi={(m) => { setOuvert(null); setMessage(m); }} /> : null}
    </Bloc>
  );
}
