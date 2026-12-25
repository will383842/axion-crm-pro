/**
 * D1 — confirmer l'annulation d'une fusion. À l'ouverture, le serveur joue l'annulation À BLANC (`a_blanc`, rien n'est écrit) : la fenêtre dit
 * donc ce qui reviendra vraiment et ce qui ne reviendra pas. S'il refuse, elle dit pourquoi et ne propose pas de confirmer.
 */
import { useMutation, useQuery } from "@tanstack/react-query";
import { Button } from "@/components/ui/Button";
import { Modal } from "@/components/ui/Modal";
import { useFermetureRetenue } from "@/components/ui/useFermetureRetenue";
import { api } from "@/lib/api";

export type FusionRecente = { id: number; garde: string | null; absorbee: string | null; faite_le?: string };

type Bilan = {
  remis: number;
  non_retrouves: number;
  champs_remis: number;
  champs_modifies_depuis: number;
  taches_suivies: number;
  refus_suivis: number;
  /** Autres fiches de l'espace qui portent une adresse que l'annulation ferme. */
  adresses_partagees: number;
  /** Personnes retirées à la main de la fiche gardée, dont l'homonyme revient. */
  personnes_retirees: number;
};

const s = (n: number) => (n > 1 ? "s" : "");

function Liste({ titre, lignes }: { titre: string; lignes: Array<string | false> }) {
  return (
    <>
      <h3 className="mt-3 text-sm font-semibold text-slate-900 dark:text-white">{titre}</h3>
      <ul aria-label={titre} className="mt-1 list-disc space-y-1 pl-5 text-sm text-slate-700 dark:text-slate-200">
        {lignes.filter((l) => l !== false).map((l) => (
          <li key={l}>{l}</li>
        ))}
      </ul>
    </>
  );
}

export function DialogueAnnulerFusion({ fusion, messageErreur, onFermer, onAnnulee }: {
  fusion: FusionRecente;
  messageErreur: (err: unknown, defaut: string) => string;
  onFermer: () => void;
  /** Attendu avant de fermer : la liste est alors à jour. */
  onAnnulee: () => Promise<void>;
}) {
  const route = `/doublons/fusions/${fusion.id}/annuler`;
  const apercu = useQuery({
    queryKey: ["doublons-annulation", fusion.id],
    queryFn: async () => (await api.post<{ bilan: Bilan }>(route, { a_blanc: true })).data.bilan,
    retry: false,
    gcTime: 0,
    refetchOnWindowFocus: false,
  });
  const annuler = useMutation({ mutationFn: () => api.post<{ ok: boolean }>(route, {}), onSuccess: onAnnulee });
  const retenue = useFermetureRetenue(annuler.isPending, onFermer, annuler.isPaused);

  const garde = fusion.garde ?? "la fiche gardée";
  const absorbee = fusion.absorbee ?? "la fiche absorbée";
  const erreur = annuler.error ?? apercu.error;
  const b = erreur === null ? apercu.data : undefined;

  return (
    <Modal
      open
      onClose={retenue.fermer}
      title={`Annuler la fusion n° ${fusion.id} ?`}
      footer={
        <div className="flex flex-wrap justify-end gap-2">
          <Button variant="secondary" className="max-md:h-11" onClick={retenue.fermer}>
            {b ? "Garder la fusion" : "Fermer"}
          </Button>
          {b && (
            <Button droit="supprimer" className="max-md:h-11" loading={annuler.isPending} onClick={() => annuler.mutate()}>
              Annuler la fusion
            </Button>
          )}
        </div>
      }
    >
      <div className="max-h-[60vh] overflow-y-auto break-words" tabIndex={0} role="group" aria-label="Ce que change l’annulation">
        {erreur !== null && (
          <p role="alert" className="text-sm text-rose-700 dark:text-rose-300">
            {messageErreur(erreur, annuler.error ? "La fusion n'a pas été annulée." : "Impossible de vérifier ce qui reviendrait. Rien n'a été changé : fermez et réessayez.")}
          </p>
        )}
        {erreur === null && !b && (
          <p role="status" className="text-sm text-slate-600 dark:text-slate-300">
            Vérification de ce qui peut revenir…
          </p>
        )}
        {b && (
          <>
            <Liste
              titre="Ce qui revient"
              lignes={[
                `« ${absorbee} » sort de la corbeille.`,
                b.remis > 0 && `${b.remis} élément${s(b.remis)} rattaché${s(b.remis)} par la fusion (personnes, étiquettes, affaires, échanges…) : de retour sur « ${absorbee} ».`,
                b.champs_remis > 0 && `${b.champs_remis} information${s(b.champs_remis)} recopiée${s(b.champs_remis)} par la fusion : retirée${s(b.champs_remis)} de « ${garde} », gardée${s(b.champs_remis)} sur « ${absorbee} ».`,
                b.taches_suivies > 0 && `${b.taches_suivies} tâche${s(b.taches_suivies)} ${b.taches_suivies > 1 ? "suivent" : "suit"} la personne concernée.`,
                b.personnes_retirees > 0 && `${b.personnes_retirees} personne${s(b.personnes_retirees)} que vous aviez retirée${s(b.personnes_retirees)} à la main de « ${garde} » ${b.personnes_retirees > 1 ? "seront de nouveau visibles" : "sera de nouveau visible"} sur « ${absorbee} ». Retirez-${b.personnes_retirees > 1 ? "les" : "la"} aussi de cette fiche si besoin.`,
              ]}
            />
            <Liste
              titre="Ce qui ne revient pas"
              lignes={[
                `Ce qui a été ajouté depuis la fusion reste sur « ${garde} ».`,
                b.non_retrouves > 0 && `${b.non_retrouves} élément${s(b.non_retrouves)} déplacé${s(b.non_retrouves)} ou retiré${s(b.non_retrouves)} depuis ${b.non_retrouves > 1 ? "restent où ils sont" : "reste où il est"}.`,
                b.champs_modifies_depuis > 0 && `${b.champs_modifies_depuis} information${s(b.champs_modifies_depuis)} corrigée${s(b.champs_modifies_depuis)} depuis ${b.champs_modifies_depuis > 1 ? "sont gardées" : "est gardée"} sur « ${garde} ».`,
                "Les refus de contact et les adresses en erreur restent en place.",
                b.refus_suivis > 0 && `${b.refus_suivis} personne${s(b.refus_suivis)} ${b.refus_suivis > 1 ? "ont" : "a"} refusé un contact pendant la fusion : le même refus est posé sur ${b.refus_suivis > 1 ? "leurs fiches qui reviennent" : "sa fiche qui revient"}, même si son adresse ou son numéro diffère.`,
              ]}
            />
            {b.adresses_partagees > 0 && (
              <p className="mt-3 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900 ring-1 ring-amber-200">
                {`L’ancienne adresse de cette personne sera fermée pour tous ceux qui la portent, dans tous les espaces. Ici, ${b.adresses_partagees} autre${s(b.adresses_partagees)} fiche${s(b.adresses_partagees)} la porte${b.adresses_partagees > 1 ? "nt" : ""} (personnes, journalistes ou organisations).`}
              </p>
            )}
          </>
        )}
        {retenue.avis}
      </div>
    </Modal>
  );
}
