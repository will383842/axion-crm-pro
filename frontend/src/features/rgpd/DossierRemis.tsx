/** U4 : le lien du dossier d'une demande d'accès. Le serveur ne le rend qu'une fois ; le CRM ne l'envoie jamais lui-même. */
import { useRef, useState } from 'react';
import { Copy } from 'lucide-react';
import { Button, Input, Modal } from '@/components/ui';
import { api } from '@/lib/api';

export interface LienRemis {
  adresse: string;
  lien: string;
  expireLe: string;
  /** Ce que le dossier ne contient pas, faute de savoir à qui c'est. */
  retenus: { fiches: number; elements: number };
  /** Rien trouvé pour cette adresse, en dehors de ses demandes. */
  vide: boolean;
}

/** Les demandes auxquelles on répond par un dossier. */
export const avecDossier = (type: string): boolean => type === 'access' || type === 'portability';

/** Le lien rendu par le serveur, ou null si sa réponse n'en porte pas. */
export function lienRemis(adresse: string, resultat: unknown): LienRemis | null {
  const { token, expires_at: expireLe, a_verifier: retenus, vide } = (resultat ?? {}) as { vide?: unknown; token?: unknown; expires_at?: unknown; a_verifier?: LienRemis['retenus'] };
  if (typeof token !== 'string' || typeof expireLe !== 'string') return null;
  return { adresse, expireLe, vide: vide === true, retenus: retenus ?? { fiches: 0, elements: 0 }, lien: new URL(`${api.defaults.baseURL ?? ''}/rgpd/export/${token}`, window.location.origin).href };
}

export const leJour = (iso: string): string => new Date(iso).toLocaleString('fr-FR', { dateStyle: 'long', timeStyle: 'short' });

export function DossierRemis({ remis, onClose }: { remis: LienRemis | null; onClose: () => void }) {
  const champ = useRef<HTMLInputElement>(null);
  const [etat, setEtat] = useState<string | null>(null);
  if (remis === null) return null;

  const copier = async () => {
    try {
      await navigator.clipboard.writeText(remis.lien);
      setEtat('Lien copié.');
    } catch {
      champ.current?.focus();
      champ.current?.select();
      setEtat('Copie impossible : le lien est sélectionné, copiez-le avec Ctrl + C.');
    }
  };
  const { fiches, elements } = remis.retenus;
  const fermer = () => { setEtat(null); onClose(); };

  return (
    <Modal open onClose={fermer} closeOnOverlay={false} title={remis.vide ? 'Aucune donnée trouvée' : 'Le dossier est prêt'} footer={<Button variant="secondary" onClick={fermer}>J’ai gardé le lien, fermer</Button>}>
      <div className="space-y-3 text-sm text-slate-700 dark:text-slate-200">
        {remis.vide ? (
          <p className="font-medium">Le CRM ne connaît rien de cette adresse, en dehors de sa demande. Vérifiez qu’elle est bien écrite. Le dossier, vide, le dit à la personne : c’est une réponse à lui donner aussi.</p>
        ) : null}
        <p>
          Donnez ce lien à <strong className="break-all">{remis.adresse}</strong>, et à personne d’autre : il suffit à lire tout le dossier. Le CRM n’envoie rien, c’est à vous de le transmettre.
        </p>
        {fiches + elements > 0 ? (
          <p className="font-medium text-amber-900 dark:text-amber-200">
            Dossier incomplet, et il le dit : {fiches} fiche{fiches > 1 ? 's' : ''} et {elements} autre{elements > 1 ? 's' : ''} élément{elements > 1 ? 's' : ''} retenus, faute de savoir s’ils sont à cette personne.
          </p>
        ) : null}
        {remis.vide ? null : <p>Relisez-le avant de le donner : dans un texte libre, le nom ou le téléphone d’une autre personne peut rester.</p>}
        <div className="flex flex-col gap-2 sm:flex-row sm:items-end">
          <label className="block min-w-0 flex-1">
            <span className="mb-1 block font-medium">Lien du dossier</span>
            <Input ref={champ} readOnly value={remis.lien} onFocus={(e) => e.target.select()} />
          </label>
          <Button variant="primary" iconLeft={<Copy className="h-3.5 w-3.5" />} onClick={() => void copier()}>Copier</Button>
        </div>
        <p role="status">{etat}</p>
        <p>Il marche pendant 7 jours, jusqu’au {leJour(remis.expireLe)}.</p>
        <p className="rounded-lg bg-amber-50 px-3 py-2 text-amber-900 ring-1 ring-amber-200">
          Ce lien ne sera plus affiché. S’il est perdu ou expiré, « Refaire le lien », dans la liste, en donne un nouveau.
        </p>
      </div>
    </Modal>
  );
}
