/**
 * EM-12 — « Adresses IP et domaines d'envoi » : inscrire une adresse IP, la mettre hors service, relier un domaine à une adresse IP,
 * choisir par où il part. Deux temps comme l'accès au serveur : (1) ce que le changement entraîne, puis « Recevoir un code » ; (2) le code.
 * Le changement est renvoyé avec le code, qui ne vaut que pour lui. Lecture en base seulement : aucun appel au serveur d'envoi.
 */
import { useState, type FormEvent } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { isAxiosError } from 'axios';
import { Network } from 'lucide-react';
import { Button, Modal, StatusPill, useFermetureRetenue, type StatusTone } from '@/components/ui';
import { api, GESTE_PERDU, reponsePerdue } from '@/lib/api';
import { CLES, useIpDomaines, type ChangementIpDomaine, type IpDomaines } from '@/features/envoi/conformite/composants/api';
import { Annonce, Bloc, CLASSE_BOUTON_MOBILE, Etat, messageDErreur } from '@/features/envoi/conformite/composants/commun';
import { BOUTON_TACTILE, ChampChoix, ChampTexte, MessageErreur } from '@/features/envoi/infrastructure/composants/Formulaire';
import { useDroitsBoites } from '@/features/envoi/infrastructure/composants/permissions';

type Domaine = IpDomaines['domaines'][number];
type Ip = IpDomaines['ips'][number];
type Usage = Ip['flux'];
type Ouvert =
  | { geste: 'adaptateur'; domaine: Domaine; adaptateur: 'faux' | 'kumo' }
  | { geste: 'lien'; domaine: Domaine }
  | { geste: 'ip_ajoutee' }
  | { geste: 'ip_retiree'; ip: string };

const USAGES: Record<Usage, string> = { prospection: 'Prospection', lettre: 'Lettre d’information', reseau: 'Réseau d’apporteurs' };
const PARCOURS: Record<Domaine['adaptateur'], { libelle: string; ton: StatusTone }> = {
  faux: { libelle: 'En essai', ton: 'neutral' },
  kumo: { libelle: 'Serveur d’envoi', ton: 'info' },
  smtp: { libelle: 'Réglé hors du CRM', ton: 'warning' },
};
const DEFAUT = 'Le changement n’a pas pu être fait. Rien n’a été modifié. Réessayez dans un instant.';

function detailIp(d: Domaine): string {
  if (d.blocage === 'sans_ip') return 'Aucune adresse IP : ce domaine n’envoie rien.';
  if (d.blocage === 'ip_hors_service') return `Son adresse IP ${d.ip} est hors service : ce domaine n’envoie rien. Reliez-le à une autre.`;
  return `Relié à l’adresse IP ${d.ip}.`;
}

/** Ce que l'écran demande, en une phrase, avant le code. */
function titre(o: Ouvert): string {
  if (o.geste === 'adaptateur') return o.adaptateur === 'kumo' ? `Faire partir ${o.domaine.nom} par le serveur d’envoi` : `Remettre ${o.domaine.nom} en essai`;
  if (o.geste === 'lien') return `Relier ${o.domaine.nom} à une adresse IP`;
  return o.geste === 'ip_ajoutee' ? 'Ajouter une adresse IP d’envoi' : `Mettre ${o.ip} hors service`;
}

function Fenetre({ ouvert, ips, fermer, reussi }: { ouvert: Ouvert; ips: Ip[]; fermer: () => void; reussi: () => void }) {
  const client = useQueryClient();
  const possibles = ouvert.geste === 'lien' ? ips.filter((i) => i.en_service && i.flux === ouvert.domaine.flux && i.ip !== ouvert.domaine.ip) : [];
  const [ip, setIp] = useState(possibles[0]?.ip ?? '');
  const [usage, setUsage] = useState<Usage>('prospection');
  const [demande, setDemande] = useState<{ id: string; changement: ChangementIpDomaine } | null>(null);
  const [code, setCode] = useState('');
  const [occupe, setOccupe] = useState(false);
  const [erreur, setErreur] = useState<string | null>(null);
  const retenue = useFermetureRetenue(occupe, fermer);

  const changement = (): ChangementIpDomaine => {
    if (ouvert.geste === 'adaptateur') return { geste: 'adaptateur', domaine: ouvert.domaine.nom, adaptateur: ouvert.adaptateur };
    if (ouvert.geste === 'lien') return { geste: 'lien', domaine: ouvert.domaine.nom, ip };
    return ouvert.geste === 'ip_ajoutee' ? { geste: 'ip_ajoutee', ip: ip.trim(), flux: usage } : { geste: 'ip_retiree', ip: ouvert.ip };
  };
  const pret = demande !== null ? /^[0-9]{6}$/.test(code) : (ouvert.geste !== 'lien' && ouvert.geste !== 'ip_ajoutee') || ip.trim() !== '';

  const envoyer = async (e: FormEvent) => {
    e.preventDefault();
    if (occupe || !pret) return;
    setOccupe(true);
    setErreur(null);
    try {
      if (demande === null) {
        const c = changement();
        const r = await api.post<{ demande_id: string }>('/envoi/reglages/ip-domaines/code', c);
        setDemande({ id: r.data.demande_id, changement: c });
      } else {
        const r = await api.post<IpDomaines>(`/envoi/reglages/ip-domaines/${demande.id}/confirmer`, { ...demande.changement, code });
        client.setQueryData(CLES.ipDomaines, r.data);
        void client.invalidateQueries({ queryKey: ['envoi'] });
        reussi();
      }
    } catch (err) {
      if (reponsePerdue(err)) {
        setErreur(`${GESTE_PERDU} Fermez cette fenêtre et regardez l’état affiché.`);
        void client.invalidateQueries({ queryKey: ['envoi'] });
      } else {
        setErreur(isAxiosError(err) && err.response?.status === 403 ? 'Seul le propriétaire de l’espace peut faire ce changement.' : messageDErreur(err, DEFAUT));
      }
      setCode('');
    } finally {
      setOccupe(false);
    }
  };

  return (
    <Modal open onClose={retenue.fermer} title={titre(ouvert)}
      description="Ce changement retire le feu vert : plus aucun envoi réel ne partira. Il faudra refaire un essai à blanc, puis donner de nouveau le feu vert.">
      <form className="space-y-3" autoComplete="off" onSubmit={(e) => { void envoyer(e); }}>
        <fieldset disabled={occupe} className="min-w-0 space-y-3">
          {demande !== null ? (
            <ChampTexte label="Code reçu par courriel" value={code} onChange={(e) => setCode(e.target.value.replace(/\D/g, '').slice(0, 6))} inputMode="numeric" autoComplete="one-time-code" aide="Envoyé au propriétaire de l’espace. Valable 10 minutes, cinq essais au plus." />
          ) : (
            <>
              {ouvert.geste === 'lien' ? (
                possibles.length === 0
                  ? <p className="text-sm text-slate-700">Aucune autre adresse IP en service pour cet usage : ajoutez-en une d’abord.</p>
                  : <ChampChoix label="Adresse IP" value={ip} onChange={(e) => setIp(e.target.value)}>{possibles.map((i) => <option key={i.ip} value={i.ip}>{i.ip}</option>)}</ChampChoix>
              ) : null}
              {ouvert.geste === 'ip_ajoutee' ? (
                <>
                  <ChampTexte label="Adresse IP" value={ip} onChange={(e) => setIp(e.target.value)} inputMode="decimal" autoComplete="off" aide="Quatre nombres séparés par des points. L’administrateur doit aussi l’inscrire sur le serveur d’envoi et la faire surveiller dans les listes noires." />
                  <ChampChoix label="Usage" value={usage} onChange={(e) => setUsage(e.target.value as Usage)}>
                    {(Object.keys(USAGES) as Usage[]).map((u) => <option key={u} value={u}>{USAGES[u]}</option>)}
                  </ChampChoix>
                </>
              ) : null}
              {ouvert.geste === 'ip_retiree' ? <p className="text-sm text-slate-700">Cette adresse IP ne servira plus. Elle reste dans la liste et ne pourra pas être remise en service.</p> : null}
              {ouvert.geste === 'adaptateur' && ouvert.adaptateur === 'faux' ? <p className="text-sm text-slate-700">En essai, les messages de ce domaine ne partent pas vraiment.</p> : null}
              {ouvert.geste === 'adaptateur' && ouvert.adaptateur === 'kumo' && ouvert.domaine.blocage !== null ? <p className="text-sm text-amber-800">{detailIp(ouvert.domaine)}</p> : null}
              <p className="text-sm text-slate-600">Rien ne change avant le code envoyé au propriétaire de l’espace.</p>
            </>
          )}
        </fieldset>
        {erreur ? <MessageErreur>{erreur}</MessageErreur> : null}
        {retenue.avis}
        <div className="flex justify-end gap-2">
          <Button type="button" variant="secondary" className={BOUTON_TACTILE} onClick={retenue.fermer}>Annuler</Button>
          <Button type="submit" variant="primary" className={BOUTON_TACTILE} loading={occupe} disabled={!pret}>{demande === null ? 'Recevoir un code' : 'Confirmer le changement'}</Button>
        </div>
      </form>
    </Modal>
  );
}

export function IpEtDomaines() {
  const requete = useIpDomaines();
  const droits = useDroitsBoites();
  const [ouvert, setOuvert] = useState<Ouvert | null>(null);
  const [message, setMessage] = useState<string | null>(null);
  const ouvrir = (o: Ouvert) => { setMessage(null); setOuvert(o); };
  return (
    <Bloc titre="Adresses IP et domaines d’envoi" icone={<Network className="h-5 w-5" />}
      droite={droits.reactiver ? <Button variant="secondary" className={CLASSE_BOUTON_MOBILE} onClick={() => ouvrir({ geste: 'ip_ajoutee' })}>Ajouter une adresse IP</Button> : null}>
      <Etat requete={requete} contexte="les adresses IP et les domaines d’envoi" lignes={2}>
        {(a) => (
          <div className="space-y-4 text-sm">
            <section aria-label="Domaines d’envoi">
              <h3 className="font-semibold text-slate-900">Domaines</h3>
              {a.domaines.length === 0 ? <p className="text-slate-600">Aucun domaine d’envoi dans cet espace.</p> : null}
              <ul className="divide-y divide-slate-100">
                {a.domaines.map((d) => (
                  <li key={d.nom} className="flex flex-wrap items-center gap-3 py-2">
                    <span className="min-w-0 basis-full sm:flex-1 sm:basis-64">
                      <span className="block break-all font-medium text-slate-900">{d.nom}</span>
                      <span className={d.blocage === null ? 'block text-sm text-slate-500' : 'block text-sm text-amber-800'}>{detailIp(d)}</span>
                    </span>
                    <StatusPill tone={PARCOURS[d.adaptateur].ton}>{PARCOURS[d.adaptateur].libelle}</StatusPill>
                    {droits.reactiver ? (
                      <>
                        <Button variant="secondary" className={CLASSE_BOUTON_MOBILE} aria-label={`Changer l’adresse IP de ${d.nom}`} onClick={() => ouvrir({ geste: 'lien', domaine: d })}>Changer l’adresse IP</Button>
                        {d.adaptateur !== 'kumo' ? <Button variant="ghost" className={CLASSE_BOUTON_MOBILE} aria-label={`Faire partir ${d.nom} par le serveur d’envoi`} onClick={() => ouvrir({ geste: 'adaptateur', domaine: d, adaptateur: 'kumo' })}>Utiliser le serveur d’envoi</Button> : null}
                        {d.adaptateur !== 'faux' ? <Button variant="ghost" className={CLASSE_BOUTON_MOBILE} aria-label={`Remettre ${d.nom} en essai`} onClick={() => ouvrir({ geste: 'adaptateur', domaine: d, adaptateur: 'faux' })}>Remettre en essai</Button> : null}
                      </>
                    ) : null}
                  </li>
                ))}
              </ul>
            </section>
            <section aria-label="Adresses IP">
              <h3 className="font-semibold text-slate-900">Adresses IP</h3>
              {a.ips.length === 0 ? <p className="text-slate-600">Aucune adresse IP inscrite.</p> : null}
              <ul className="divide-y divide-slate-100">
                {a.ips.map((i) => (
                  <li key={i.ip} className="flex flex-wrap items-center gap-3 py-2">
                    <span className="min-w-0 basis-full sm:flex-1 sm:basis-0">
                      <span className="block font-medium text-slate-900">{i.ip}</span>
                      <span className="block text-sm text-slate-500">{USAGES[i.flux]}. {i.domaines.length > 0 ? `Sert à ${i.domaines.join(', ')}.` : 'Ne sert à aucun domaine.'}</span>
                    </span>
                    <StatusPill tone={i.en_service ? 'success' : 'neutral'}>{i.en_service ? 'En service' : 'Hors service'}</StatusPill>
                    {droits.reactiver && i.en_service && i.domaines.length === 0 ? <Button variant="ghost" className={CLASSE_BOUTON_MOBILE} aria-label={`Mettre ${i.ip} hors service`} onClick={() => ouvrir({ geste: 'ip_retiree', ip: i.ip })}>Mettre hors service</Button> : null}
                  </li>
                ))}
              </ul>
            </section>
          </div>
        )}
      </Etat>
      <Annonce message={message} />
      {ouvert ? <Fenetre ouvert={ouvert} ips={requete.data?.ips ?? []} fermer={() => setOuvert(null)} reussi={() => { setOuvert(null); setMessage('Changement fait. Le feu vert est retiré : refaites un essai à blanc, puis donnez-le de nouveau.'); }} /> : null}
    </Bloc>
  );
}
