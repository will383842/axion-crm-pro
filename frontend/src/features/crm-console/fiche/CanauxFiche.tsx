/**
 * Lot 3 F9 — coordonnées et opposition par canal, et mise à l'écart de l'e-mail ou du téléphone.
 * Granularité réelle du registre : appel et SMS ensemble, un seul bouton. Aucun retour arrière n'existe.
 */
import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import { Button, Card, CardTitle, Modal, StatusPill, type StatusTone, useConfirmeParRelecture, useFermetureRetenue } from '@/components/ui';
import { api, GESTE_PERDU, reponsePerdue } from '@/lib/api';
import { messageServeur, type CanalFiche } from '@/features/contacts/ajout-rapide/types';

type Cible = NonNullable<CanalFiche['ecartable']>;
interface ReponseCanaux {
  canaux: CanalFiche[];
  generique: { valeur: string; dernier_recours: true } | null;
}

const CANAUX: Record<CanalFiche['canal'], string> = { email: 'E-mail', appel: 'Appel', sms: 'SMS', lettre: 'Lettre', reseau: 'Lettre du réseau' };
const ETATS: Record<CanalFiche['etat'], { libelle: string; ton: StatusTone }> = {
  ouvert: { libelle: 'Ouvert', ton: 'success' },
  oppose: { libelle: 'Opposé', ton: 'danger' },
  inconnu: { libelle: 'Inconnu, traité comme opposé', ton: 'warning' },
};
const MOTIFS: Record<string, string> = { stop: 'désinscription', art21: 'droit d’opposition', liste_refus: 'liste de refus', registre: 'registre d’opposition' };
const GESTES: Record<Cible, { bouton: string; portee: string }> = {
  email: { bouton: 'Mettre l’e-mail à l’écart', portee: 'Plus aucun e-mail ne partira vers cette personne, et il ne faudra plus l’appeler.' },
  telephone: { bouton: 'Mettre le téléphone à l’écart (appel et SMS)', portee: 'Les appels et les SMS sont fermés ensemble.' },
};

/** Le geste est-il déjà inscrit ? Un STOP ferme l'appel sans inscrire de refus au téléphone : le geste, qui protège aussi le numéro, reste alors offert. */
const inscrit = (c: CanalFiche) => c.etat === 'oppose' && (c.ecartable !== 'telephone' || c.motifs.includes('registre'));

/** `consigne` : ce compte n'a pas le droit d'écarter (à distinguer d'une fiche déjà fermée) ; on lui dit quoi faire d'un refus entendu. */
export function CanauxFiche({ personKey, canauxFiche, peutEcarter, consigne = false }: { personKey: string; canauxFiche: CanalFiche[]; peutEcarter: boolean; consigne?: boolean }) {
  const client = useQueryClient();
  const [cible, setCible] = useState<Cible | null>(null);
  // La route dédiée ajoute l'adresse générique ; en cas d'échec, les canaux de la fiche restent affichés.
  const lecture = useQuery({
    queryKey: ['crm', 'canaux', personKey],
    queryFn: async () => (await api.get<ReponseCanaux>(`/crm/persons/${personKey}/canaux`)).data,
  });
  const canaux = lecture.data?.canaux ?? canauxFiche;
  const generique = lecture.data?.generique ?? null;
  const ecarter = useMutation({
    mutationFn: async (c: Cible) => { await api.post(`/crm/persons/${personKey}/canaux/${c}/ecarter`); },
    onSuccess: () => {
      toast.success('Mise à l’écart enregistrée');
      setCible(null);
    },
    onSettled: () => void client.invalidateQueries({ queryKey: ['crm'] }),
  });
  const fermer = () => {
    setCible(null);
    ecarter.reset();
  };
  const retenue = useFermetureRetenue(ecarter.isPending, fermer, ecarter.isPaused);
  const vises = canaux.filter((c) => (cible === 'telephone' ? c.canal === 'appel' || c.canal === 'sms' : c.canal === cible));
  useConfirmeParRelecture(ecarter, vises.length > 0 && vises.every(inscrit), () => { toast.success('Mise à l’écart enregistrée'); fermer(); });
  const refusables = (Object.keys(GESTES) as Cible[]).filter((c) => canaux.some((k) => k.ecartable === c && !inscrit(k)));
  const cibles = peutEcarter ? refusables : [];

  return (
    <section aria-label="Coordonnées et oppositions">
      <Card>
        <CardTitle>Coordonnées et oppositions</CardTitle>
        <ul className="mt-2 flex flex-col gap-2 text-xs text-slate-600 dark:text-slate-300">
          {canaux.map((c) => (
            <li key={c.canal} className="flex items-start justify-between gap-2">
              <div className="min-w-0">
                <div className="font-medium text-slate-900 dark:text-white">{CANAUX[c.canal]}</div>
                <div className="break-all">{c.valeur ?? '—'}</div>
                {c.canal === 'appel' && c.valeur !== null && c.etat !== 'ouvert' ? <div className="font-medium text-rose-800 dark:text-rose-200">Ne pas appeler</div> : null}
                {c.motifs.length > 0 ? <div className="text-slate-500">Motif : {c.motifs.map((m) => MOTIFS[m] ?? 'autre').join(', ')}</div> : null}
              </div>
              <StatusPill tone={ETATS[c.etat].ton}>{ETATS[c.etat].libelle}</StatusPill>
            </li>
          ))}
        </ul>
        {generique !== null ? (
          <p className="mt-3 break-words text-sm text-slate-500">
            Adresse générique de l’entreprise : {generique.valeur} (dernier recours, avec désinscription)
          </p>
        ) : null}
        {cibles.length > 0 ? (
          <div className="mt-3 flex flex-col items-start gap-2">
            {cibles.map((c) => (
              <Button key={c} variant="secondary" size="sm" onClick={() => setCible(c)}>{GESTES[c].bouton}</Button>
            ))}
          </div>
        ) : refusables.length > 0 && consigne ? (
          <p className="mt-3 text-sm text-slate-700 dark:text-slate-200">
            Votre compte ne peut pas enregistrer un refus. Si cette personne vient de dire « ne m’appelez plus » ou « ne m’écrivez plus », transmettez-le tout de suite au propriétaire.
          </p>
        ) : null}
      </Card>
      <Modal
        open={cible !== null}
        onClose={retenue.fermer}
        title={cible === null ? '' : `${GESTES[cible].bouton} ?`}
        description={cible === null ? '' : `${GESTES[cible].portee} Ce geste est sans retour arrière. Rien n’est supprimé.`}
        footer={
          <>
            <Button variant="secondary" onClick={retenue.fermer}>Annuler</Button>
            <Button variant="destructive" loading={ecarter.isPending} onClick={() => { if (cible !== null) ecarter.mutate(cible); }}>
              Confirmer la mise à l’écart
            </Button>
          </>
        }
      >
        {ecarter.isError ? (
          <p role="alert" className="rounded-lg bg-rose-50 p-3 text-sm text-rose-800 ring-1 ring-rose-200">
            {reponsePerdue(ecarter.error) ? `${GESTE_PERDU} Confirmez de nouveau : le demander deux fois est sans risque.` : messageServeur(ecarter.error) ?? 'La mise à l’écart n’a pas pu se faire.'}
          </p>
        ) : null}
        {retenue.avis}
      </Modal>
    </section>
  );
}
