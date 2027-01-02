/** « J'ai pris contact aujourd'hui » : note la date et l'auteur, s'annule, ne contacte personne. Contrat : `openapi/crm/contact-pris.yaml`. */
import { useEffect, useId, useRef, useState, type MouseEvent } from 'react';
import { isAxiosError } from 'axios';
import { Button } from '@/components/ui';
import { useUneFois } from '@/hooks/useUneFois';
import { api, GESTE_PERDU, reponsePerdue } from '@/lib/api';
import { useMesPermissions } from '@/lib/permissions';
import type { ContactPris } from './types';

export interface PropsContactPris {
  sujet: 'entreprise' | 'media' | 'journaliste' | 'evenement' | 'candidat'; id: number; contactId?: number | undefined;
  initial: ContactPris | null; onChange?: ((pris: ContactPris | null) => void) | undefined;
}

const JOUR = new Intl.DateTimeFormat('fr-FR', { day: '2-digit', month: '2-digit', year: 'numeric', timeZone: 'Europe/Paris' });
const HEURE = new Intl.DateTimeFormat('fr-FR', { hour: '2-digit', minute: '2-digit', timeZone: 'Europe/Paris' });

/** Un contact d'un autre jour n'empêche pas d'en noter un aujourd'hui. */
const duJour = (p: ContactPris) => JOUR.format(new Date(p.le)) === JOUR.format(new Date());

function phrase(p: ContactPris, deja = false): string {
  const le = new Date(p.le);
  const qui = p.par_moi ? 'vous' : p.par ?? 'un collègue';
  if (!duJour(p)) return `Dernier contact noté le ${JOUR.format(le)} par ${qui}.`;
  return `${deja ? 'Déjà noté' : 'Contact noté'} aujourd’hui à ${HEURE.format(le)} par ${qui}.`;
}

/** Les refus dont la phrase du serveur est montrée telle quelle. */
const REFUS_DITS = new Set([
  'introuvable',
  'contact_hors_fiche',
  'opposition_illisible',
  'mise_a_jour_en_cours',
]);
const REFUS_OPPOSITION = 'opposition';
const SANS_DROIT = 'Votre compte ne peut pas noter ni annuler un contact.';
const REPONSE_PERDUE = `${GESTE_PERDU} Réessayez : un contact n’est jamais compté deux fois.`;

function refus(erreur: unknown, panne: string): string {
  const reponse = isAxiosError<{ error?: string; message?: string }>(erreur) ? erreur.response : undefined;
  if (reponse?.status === 403) return SANS_DROIT;
  if (reponsePerdue(erreur)) return REPONSE_PERDUE;
  const { error, message } = reponse?.data ?? {};
  if (error === REFUS_OPPOSITION) return 'Cette fiche a refusé d’être contactée. Rien n’a été noté.';
  return error !== undefined && REFUS_DITS.has(error) && message !== undefined ? message : panne;
}

function Bouton({ sujet, id, contactId, initial, onChange }: PropsContactPris) {
  const [pris, setPris] = useState(initial);
  const [recu, setRecu] = useState(initial);
  const [dit, setDit] = useState<string | null>(null);
  const [erreur, setErreur] = useState<string | null>(null);
  const [enCours, setEnCours] = useState(false);
  const [faits, setFaits] = useState(0);
  const etat = useRef<HTMLParagraphElement>(null);
  const idEtat = useId();
  const unGeste = useUneFois();
  const permis = !useMesPermissions().refuse('modifier');

  // La liste relue fait foi (un collègue a pu noter entre-temps), sauf quand elle ne fait que répéter le geste d'ici.
  if (recu?.id !== initial?.id) {
    setRecu(initial);
    if (pris?.id !== initial?.id) { setPris(initial); setDit(null); setErreur(null); }
  }

  // Le bouton cliqué disparaît : le focus va à la phrase qui dit le résultat, jamais à un autre bouton.
  useEffect(() => { if (faits > 0) etat.current?.focus(); }, [faits]);

  const lancer = (e: MouseEvent, geste: () => Promise<{ pris: ContactPris | null; dit: string }>, panne: string) => {
    // Le second clic d'un double clic tomberait sur le bouton apparu à la place du premier.
    if (e.detail > 1) return;
    unGeste.lancer(() => {
      setErreur(null);
      setDit(null);
      setEnCours(true);
      geste().then(
        (r) => { setPris(r.pris); setDit(r.dit); setFaits((n) => n + 1); onChange?.(r.pris); },
        (x: unknown) => { setErreur(refus(x, panne)); },
      ).finally(() => { setEnCours(false); unGeste.liberer(); });
    });
  };

  const noter = async () => {
    const { data } = await api.post<{ data: ContactPris; deja_note: boolean }>('/crm/contacts-pris', {
      sujet, id, ...(contactId === undefined ? {} : { contact_id: contactId }),
    });
    return { pris: data.data, dit: phrase(data.data, data.deja_note) };
  };
  const annuler = (ligne: number) => async () => {
    const { data } = await api.post<{ data: ContactPris | null }>(`/crm/contacts-pris/${ligne}/annuler`);
    return { pris: data.data, dit: data.data ? `Note annulée. ${phrase(data.data)}` : 'Note annulée.' };
  };

  const noteAujourdhui = pris !== null && duJour(pris);

  return (
    <div className="flex flex-wrap items-center gap-2">
      <p ref={etat} id={idEtat} role="status" tabIndex={-1} className="w-full text-sm font-semibold text-slate-900 empty:hidden">
        {dit ?? (pris ? phrase(pris) : null)}
      </p>
      {permis && !noteAujourdhui ? (
        <Button size="lg" aria-busy={enCours} onClick={(e) => { lancer(e, noter, 'La note n’a pas été enregistrée. Réessayez : un contact n’est jamais compté deux fois.'); }}>
          J’ai pris contact aujourd’hui
        </Button>
      ) : null}
      {permis && noteAujourdhui ? (
        <Button variant="secondary" size="lg" aria-busy={enCours} aria-describedby={idEtat} onClick={(e) => { lancer(e, annuler(pris.id), 'L’annulation n’a pas pu être faite. Réessayez.'); }}>
          Annuler
        </Button>
      ) : null}
      {erreur ? <p role="alert" className="w-full rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900">{erreur}</p> : null}
    </div>
  );
}

/** Une fiche, un état : changer de fiche repart de zéro. */
export function BoutonContactPris(p: PropsContactPris) {
  return <Bouton key={`${p.sujet}:${p.id}:${p.contactId ?? ''}`} {...p} />;
}
