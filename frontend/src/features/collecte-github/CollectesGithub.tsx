/**
 * V4-18 — « Collectes lancées sur GitHub » dans l'écran Collecte. Propriétaire seul (le serveur décide).
 * Module séparé des collectes qui tournent sur le serveur. Lancement : fenêtre de confirmation, puis code de
 * double authentification demandé par `api` (confirmation forte). Éteint ou sans jeton : boutons gris, motif affiché.
 */
import { useState } from 'react';
import { useMutation, useQuery } from '@tanstack/react-query';
import { Button, Card, Modal, QueryErrorState, Skeleton } from '@/components/ui';
import { useEstOwner } from '@/features/propositions/useEstOwner';
import { api, messageApiLisible, qualifierErreur } from '@/lib/api';
import type { CollecteGithubFiche, CollectesGithubReponse, ParametreGithub, RunGithub } from './types';

const CHAMP = 'w-full rounded-lg border border-slate-200 bg-white px-2 py-1 text-base md:text-sm dark:border-slate-700 dark:bg-slate-900';

const NOMS: Record<string, string> = { true: 'Oui', false: 'Non', 'dry-run': 'Essai (rien n’est écrit)', apply: 'Écrire pour de vrai' };

export function dureeLisible(minutes: number): string {
  return minutes < 60 ? `${minutes} min` : `${Math.round(minutes / 60)} h`;
}

function etatDuRun(run: RunGithub | undefined): string {
  if (!run) return 'Aucun passage lu';
  const date = run.cree_le ? new Date(run.cree_le).toLocaleString('fr-FR') : 'date inconnue';
  const etats: Record<string, string> = { success: 'réussi', failure: 'échec', cancelled: 'annulé', timed_out: 'durée dépassée', startup_failure: 'échec au démarrage', skipped: 'non exécuté' };
  const etat = run.statut !== 'completed' ? 'en cours' : (etats[run.conclusion ?? ''] ?? 'terminé sans résultat connu');
  return `${etat} (${date})`;
}

function Saisie({ nom, p, valeur, changer }: { nom: string; p: ParametreGithub; valeur: string; changer: (v: string) => void }) {
  const options = p.type === 'booleen' ? ['false', 'true'] : p.choix;
  return (
    <label className="block text-xs text-slate-600 dark:text-slate-300">
      {p.libelle}
      {options ? (
        <select name={nom} className={CHAMP} value={valeur} onChange={(e) => changer(e.target.value)}>
          {options.map((o) => (
            <option key={o} value={o}>
              {NOMS[o] ?? o}
            </option>
          ))}
        </select>
      ) : (
        <input name={nom} className={CHAMP} inputMode={p.type === 'entier' ? 'numeric' : 'text'} value={valeur} onChange={(e) => changer(e.target.value)} />
      )}
    </label>
  );
}

function messageDe(erreur: unknown): string {
  const corps = (erreur as { response?: { data?: { message?: string; erreurs?: Record<string, string> } } }).response?.data;
  const detail = Object.entries(corps?.erreurs ?? {}).map(([nom, motif]) => `${nom} : ${motif}`);
  return [corps?.message ?? 'Le lancement a échoué.', ...detail].join(' ');
}

function Fiche({ fiche, disponible, relire }: { fiche: CollecteGithubFiche; disponible: boolean; relire: () => void }) {
  const [saisie, setSaisie] = useState<Record<string, string>>({});
  const [ouverte, setOuverte] = useState(false);
  const valeur = (nom: string): string => saisie[nom] ?? fiche.parametres[nom]?.defaut ?? '';
  const lancement = useMutation({
    mutationFn: async () => {
      // Un champ VIDÉ est envoyé vide, et le serveur le refuse : jamais remplacé en silence par son défaut (« tout »).
      const parametres = Object.fromEntries(
        Object.entries(fiche.parametres).filter(([n, p]) => valeur(n) !== '' || Boolean(p.defaut)).map(([n]) => [n, valeur(n)]),
      );
      await api.post(`/collecte/github/${fiche.cle}/lancer`, { parametres });
    },
    onSettled: () => {
      setOuverte(false);
      relire();
    },
  });
  const enCours = fiche.runs.some((r) => r.statut !== 'completed');
  const cout = fiche.cout_estime ?? 'aucun service payant';
  const indisponible = !disponible || enCours || fiche.erreur !== null;
  const bloque = indisponible || lancement.isPending;

  return (
    <Card data-testid={`collecte-github-${fiche.cle}`}>
      <div className="space-y-2 p-4">
        <h3 className="font-semibold text-slate-900 dark:text-slate-100">{fiche.libelle}</h3>
        <p className="text-sm text-slate-600 dark:text-slate-300">{fiche.description}</p>
        <p className="text-sm md:text-xs text-slate-500">
          Durée maximale : {dureeLisible(fiche.duree_max_minutes)} · Coût estimé : {cout}
        </p>
        <p className="text-sm">Dernier passage : {fiche.erreur ? fiche.erreur.message : etatDuRun(fiche.runs[0])}</p>
        {Object.entries(fiche.parametres).map(([nom, p]) => (
          <Saisie key={nom} nom={nom} p={p} valeur={valeur(nom)} changer={(v) => setSaisie((s) => ({ ...s, [nom]: v }))} />
        ))}
        {lancement.isError ? (
          <p role="alert" className="text-sm text-rose-700 dark:text-rose-300">
            {messageDe(lancement.error)}
          </p>
        ) : null}
        {lancement.isSuccess ? (
          <p role="status" className="text-sm text-emerald-700 dark:text-emerald-300">
            Demande envoyée. Le passage apparaît chez GitHub après quelques secondes.
          </p>
        ) : null}
        <Button size="sm" aria-label={`Lancer : ${fiche.libelle}`} disabled={bloque} onClick={() => setOuverte(true)}>
          Lancer
        </Button>
      </div>
      <Modal
        open={ouverte}
        onClose={() => setOuverte(false)}
        title="Lancer sur la production ?"
        description={`« ${fiche.libelle} » — durée maximale ${dureeLisible(fiche.duree_max_minutes)}, coût estimé : ${cout}.`}
        footer={
          <>
            <Button variant="secondary" onClick={() => setOuverte(false)}>
              Annuler
            </Button>
            <Button variant="destructive" loading={lancement.isPending} onClick={() => lancement.mutate()}>
              Confirmer le lancement
            </Button>
          </>
        }
      >
        <ul className="text-sm text-slate-600 dark:text-slate-300">
          {Object.entries(fiche.parametres).map(([nom, p]) => (
            <li key={nom} className="break-all">
              {p.libelle} : {valeur(nom) === '' ? '—' : (NOMS[valeur(nom)] ?? valeur(nom))}
            </li>
          ))}
        </ul>
      </Modal>
    </Card>
  );
}

function Liste() {
  const requete = useQuery({
    queryKey: ['collecte-github'],
    queryFn: async () => (await api.get<CollectesGithubReponse>('/collecte/github')).data,
  });
  const reponse = requete.data;
  // Propriétaire d'un autre espace : le serveur refuse avec sa raison. On la dit, sans « il vous manque un rôle ».
  const refus = requete.error && !reponse && qualifierErreur(requete.error).status === 403 ? requete.error : null;

  if (refus) {
    return (
      <section data-testid="collectes-github" className="mt-8 space-y-3">
        <h2 className="text-lg font-semibold text-slate-900 dark:text-slate-100">Collectes lancées sur GitHub</h2>
        <p className="text-sm text-slate-600 dark:text-slate-300">Pas disponibles ici. {messageApiLisible(refus) ?? 'Le serveur les refuse dans cet espace.'}</p>
      </section>
    );
  }

  return (
    <section data-testid="collectes-github" className="mt-8 space-y-3">
      <div className="flex items-center justify-between gap-2">
        <h2 className="text-lg font-semibold text-slate-900 dark:text-slate-100">Collectes lancées sur GitHub</h2>
        <Button size="sm" variant="secondary" onClick={() => void requete.refetch()}>
          Actualiser les états
        </Button>
      </div>
      {requete.error && !reponse ? (
        <QueryErrorState error={requete.error} contexte="les collectes GitHub" onRetry={() => void requete.refetch()} />
      ) : !reponse || !Array.isArray(reponse.data) ? (
        <Skeleton className="h-32" />
      ) : (
        <>
          {reponse.explication ? <p className="text-sm text-amber-700 dark:text-amber-300">{reponse.explication}</p> : null}
          <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
            {reponse.data.map((fiche) => (
              <Fiche key={fiche.cle} fiche={fiche} disponible={reponse.disponible} relire={() => void requete.refetch()} />
            ))}
          </div>
        </>
      )}
    </section>
  );
}

export function CollectesGithub() {
  return useEstOwner() ? <Liste /> : null;
}
