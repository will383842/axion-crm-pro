/**
 * PR-11 (C6) — « Accès de relève » d'une boîte : le propriétaire saisit l'accès IMAP (hôte de la liste fermée, identifiant,
 * mot de passe). ÉCRITURE SEULE : le mot de passe vit dans l'état local, jamais pré-rempli, jamais relu, ni cache de requêtes,
 * ni stockage du navigateur, ni console ; vidé après chaque envoi, réussi ou non.
 */
import { useState, type FormEvent } from 'react';
import { isAxiosError } from 'axios';
import { Button, Modal, useFermetureRetenue } from '@/components/ui';
import { api, GESTE_PERDU, reponsePerdue } from '@/lib/api';
import { BOUTON_TACTILE, ChampChoix, ChampTexte, MessageErreur, MessageSucces } from './Formulaire';

export const HOTES_IMAP = ['imap.gmail.com', 'imap.mail.yahoo.com', 'imap.orange.fr', 'outlook.office365.com'] as const;
export const MESSAGE_ACCES_POSE = 'Accès de relève enregistré. Le mot de passe n’est plus affiché.';

function message(erreur: unknown): string {
  if (reponsePerdue(erreur)) return `${GESTE_PERDU} Saisissez de nouveau le mot de passe et enregistrez : recommencer est sans risque.`;
  const statut = isAxiosError(erreur) ? erreur.response?.status : undefined;
  if (statut === 403) return 'Seul le propriétaire de l’espace peut saisir cet accès.';
  if (statut === 404) return 'Cette boîte n’existe pas dans cet espace.';
  if (statut === 422) return 'Accès refusé : vérifiez le serveur, l’identifiant (une adresse) et le mot de passe.';
  if (statut === 429) return 'Trop de tentatives : patientez une minute.';
  return 'L’accès n’a pas pu être enregistré. Réessayez dans un instant.';
}

function Formulaire({ boiteId, fermer }: { boiteId: string; fermer: () => void }) {
  const [hote, setHote] = useState<(typeof HOTES_IMAP)[number]>(HOTES_IMAP[0]);
  const [identifiant, setIdentifiant] = useState('');
  const [secret, setSecret] = useState('');
  const [occupe, setOccupe] = useState(false);
  const [erreur, setErreur] = useState<string | null>(null);
  const [pose, setPose] = useState(false);

  const retenue = useFermetureRetenue(occupe, fermer);

  const envoyer = async (e: FormEvent) => {
    e.preventDefault();
    if (occupe || identifiant.trim() === '' || secret === '') return;
    setOccupe(true);
    setErreur(null);
    setPose(false);
    try {
      await api.put(`/envoi/boites/${boiteId}/acces-imap`, { hote, port: 993, identifiant: identifiant.trim(), secret });
      setPose(true);
    } catch (err) {
      setErreur(message(err));
    } finally {
      setSecret('');
      setOccupe(false);
    }
  };

  return (
    <Modal open onClose={retenue.fermer} title="Accès de relève" description="Sert à lire les réponses de cette boîte. Le secret s’enregistre sans jamais être relu ni affiché.">
    <form className="space-y-3" onSubmit={(e) => { void envoyer(e); }} autoComplete="off">
      <fieldset disabled={occupe} className="min-w-0 space-y-3">
      <ChampChoix label="Serveur de relève" value={hote} onChange={(e) => setHote(e.target.value as (typeof HOTES_IMAP)[number])}>
        {HOTES_IMAP.map((h) => <option key={h} value={h}>{h}</option>)}
      </ChampChoix>
      <ChampTexte label="Identifiant de relève" type="email" value={identifiant} onChange={(e) => setIdentifiant(e.target.value)} autoComplete="off" />
      <ChampTexte label="Mot de passe de relève" type="password" value={secret} onChange={(e) => setSecret(e.target.value)} autoComplete="new-password" />
      </fieldset>
      {pose && !erreur ? <MessageSucces>{MESSAGE_ACCES_POSE}</MessageSucces> : null}
      {erreur ? <MessageErreur>{erreur}</MessageErreur> : null}
      {retenue.avis}
      <div className="flex justify-end gap-2">
        <Button type="button" variant="secondary" className={BOUTON_TACTILE} onClick={retenue.fermer}>Fermer</Button>
        <Button type="submit" variant="primary" className={BOUTON_TACTILE} loading={occupe} disabled={identifiant.trim() === '' || secret === ''}>Enregistrer l’accès</Button>
      </div>
    </form>
    </Modal>
  );
}

/** Bouton seul tant que le modal est fermé : la fiche n'affiche aucun champ de secret au repos. */
export function AccesReleveBoite({ boiteId }: { boiteId: string }) {
  const [ouvert, setOuvert] = useState(false);
  return (
    <div className="mt-6">
      <Button variant="secondary" className={BOUTON_TACTILE} onClick={() => setOuvert(true)}>Saisir l’accès de relève</Button>
      {ouvert ? <Formulaire boiteId={boiteId} fermer={() => setOuvert(false)} /> : null}
    </div>
  );
}
