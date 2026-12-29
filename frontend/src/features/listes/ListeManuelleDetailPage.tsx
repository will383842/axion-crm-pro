/**
 * UNE LISTE MANUELLE (2026-09-30) — renommer, voir ses fiches, en retirer,
 * importer un fichier, la mettre à la corbeille.
 *
 *  - Retirer une fiche de la liste ne SUPPRIME PAS la fiche (ni la ligne
 *    d'appartenance, qui garde qui l'a retirée et quand).
 *  - Importer : on ANALYSE d'abord (rien n'est écrit), le bilan dit combien de
 *    lignes se rapprochent d'une fiche du CRM et combien sont rejetées, par
 *    motif et par numéro de ligne ; puis on importe. Une adresse absente du
 *    CRM n'entre jamais.
 *  - La corbeille, jamais la suppression — et refusée tant qu'une audience se
 *    sert de la liste.
 */
import { useState } from 'react';
import { Link, useNavigate, useParams } from '@tanstack/react-router';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import { Building, Download, FileUp, Pencil, Trash2, User } from 'lucide-react';
import { Button, Card, Confirmation, EmptyState, FicheModifieeAilleurs, Input, PageHeader, QueryErrorState, Spinner, SiDroit, useAvantDePerdre } from '@/components/ui';
import { CARACTERES_ILLISIBLES, aDesIllisibles, lireTexte } from '@/features/contacts/import/lireFichier';
import { api } from '@/lib/api';
import { libelleFonction } from '@/features/contacts/ajout-rapide/types';
import { useMesPermissions } from '@/lib/permissions';
import { enteteVersion, estConflitDeVersion } from '@/lib/version';
import { useCleDeGeste } from '@/hooks/useCleDeGeste';
import { useEtatListe, usePageBornee } from '@/hooks/useEtatListe';
import {
  MOTIFS_REJET,
  chargerTousLesMembres,
  compte,
  exporterMembres,
  messageServeur,
  retirerDeLaListe,
  type BilanImport,
  type ListeManuelle,
  type MembreListe,
} from './listes';

const PAR_PAGE = 50;

export function ListeManuelleDetailPage() {
  const params: { listeId?: string } = useParams({ strict: false });
  const id = Number(params.listeId);
  const lisible = Number.isFinite(id) && id > 0;
  const qc = useQueryClient();
  const navigate = useNavigate();
  const { page, allerPage: setPage } = useEtatListe({});
  const [cochees, setCochees] = useState<Set<number>>(new Set());
  const [edition, setEdition] = useState<{ nom: string; description: string; version: string | undefined } | null>(null);

  const liste = useQuery({
    queryKey: ['liste-manuelle', id],
    queryFn: async () => (await api.get<{ data: ListeManuelle }>(`/listes-manuelles/${id}`)).data.data,
    enabled: lisible,
  });
  const membres = useQuery({
    queryKey: ['liste-manuelle', id, 'membres', page],
    queryFn: async () =>
      (
        await api.get<{ data: MembreListe[]; meta: { total: number; gestes_ciblage?: boolean } }>(`/listes-manuelles/${id}/membres`, {
          params: { page, per_page: PAR_PAGE },
        })
      ).data,
    enabled: lisible,
  });

  usePageBornee(page, membres.data === undefined ? undefined : Math.ceil(membres.data.meta.total / PAR_PAGE), setPage);

  // DM1-CIB — l'export (liste, sélection) ne paraît que si le serveur l'annonce
  // (`meta.gestes_ciblage`) ; le vrai serveur ne l'envoie pas : page d'avant.
  const exportVisible = membres.data?.meta.gestes_ciblage === true;

  const cochable = !useMesPermissions().refuse('modifier') || exportVisible;

  const rafraichir = () => {
    void qc.invalidateQueries({ queryKey: ['liste-manuelle', id] });
    void qc.invalidateQueries({ queryKey: ['listes-manuelles'] });
  };

  const saisie = useAvantDePerdre(edition !== null && liste.data !== undefined && (edition.nom !== liste.data.nom || edition.description !== (liste.data.description ?? '')));

  const [aConfirmer, setAConfirmer] = useState<'corbeille' | 'retrait' | null>(null);
  const renommage = useMutation({
    mutationFn: async (valeurs: { nom: string; description: string; version: string | undefined }) =>
      (await api.put<unknown>(`/listes-manuelles/${id}`, { nom: valeurs.nom.trim(), description: valeurs.description.trim() || null }, enteteVersion(valeurs.version))).data,
    onSuccess: () => {
      toast.success('Liste enregistrée.');
      setEdition(null);
      rafraichir();
    },
    onError: (e) => { if (!estConflitDeVersion(e)) toast.error(messageServeur(e) ?? 'Enregistrement impossible.'); },
  });
  const recharger = async () => {
    const relue = await liste.refetch();
    if (relue.isError || relue.data === undefined) return;
    setEdition({ nom: relue.data.nom, description: relue.data.description ?? '', version: relue.data.version });
    renommage.reset();
  };

  const retrait = useMutation({
    mutationFn: async () => {
      const lignes = (membres.data?.data ?? []).filter((m) => cochees.has(m.id));
      return retirerDeLaListe(id, {
        company_ids: lignes.filter((m) => m.company_id !== null).map((m) => m.company_id as number),
        contact_ids: lignes.filter((m) => m.contact_id !== null).map((m) => m.contact_id as number),
      });
    },
    onSuccess: (b) => {
      toast.success(`${compte(b.retires, 'fiche retirée', 'fiches retirées')} de la liste — les fiches elles-mêmes sont intactes.`);
      // Toute la dernière page retirée : revenir à la précédente, sinon l'écran affirmait « Aucune fiche dans cette liste ».
      if (page > 1 && page * PAR_PAGE >= (membres.data?.meta.total ?? 0) && cochees.size >= (membres.data?.data.length ?? 0)) setPage(page - 1);
      setCochees(new Set());
      rafraichir();
    },
    onError: (e) => toast.error(messageServeur(e) ?? 'Retrait impossible.'),
  });

  // DM1-CIB — export de la liste entière (tous les membres, page après page).
  const exportListe = useMutation({
    mutationFn: async () => {
      const { membres: tous, total: compte } = await chargerTousLesMembres(id);
      return exporterMembres(`liste-${id}.csv`, tous, compte);
    },
    onSuccess: (bilan) => toast.success(bilan),
    onError: (e) => toast.error(messageServeur(e) ?? (e instanceof Error && !('response' in e) ? e.message : 'Export impossible.')),
  });

  // Corbeille refusée : les segments qui se servent de la liste, nommés par le serveur.
  const [segmentsEnCause, setSegmentsEnCause] = useState<{ message: string; audiences: { id: number; nom: string }[] } | null>(null);
  const corbeille = useMutation({
    onMutate: () => setSegmentsEnCause(null),
    mutationFn: async () => (await api.delete<unknown>(`/listes-manuelles/${id}`)).data,
    onSuccess: () => {
      toast.success('Liste mise à la corbeille (elle peut en sortir).');
      saisie.oublier();
      void qc.invalidateQueries({ queryKey: ['listes-manuelles'] });
      void navigate({ to: '/listes' });
    },
    onError: (e) => {
      const audiences = (e as { response?: { data?: { audiences?: { id: number; nom: string }[] } } }).response?.data?.audiences;
      const message = messageServeur(e) ?? 'Mise à la corbeille impossible.';
      if (audiences !== undefined && audiences.length > 0) setSegmentsEnCause({ message, audiences });
      else toast.error(message);
    },
  });

  if (!lisible) {
    return (
      <div>
        <EmptyState title="Adresse de liste invalide" description="Le lien est probablement tronqué." />
      </div>
    );
  }
  if (liste.isLoading) {
    return (
      <div className="flex h-[60vh] items-center justify-center">
        <Spinner />
      </div>
    );
  }
  if (liste.error !== null || liste.data === undefined) {
    return (
      <div>
        <QueryErrorState error={liste.error} contexte="cette liste" onRetry={() => void liste.refetch()} />
      </div>
    );
  }

  const l = liste.data;
  const lignes = membres.data?.data ?? [];
  const total = membres.data?.meta.total ?? 0;
  const pages = Math.max(1, Math.ceil(total / PAR_PAGE));

  // La sélection ne porte que sur la page affichée : gardée d'une page à l'autre, elle annonçait des fiches jamais retirées.
  const allerPage = (cible: number) => {
    setPage(cible);
    setCochees(new Set());
  };

  const basculer = (membreId: number) => {
    setCochees((actuelles) => {
      const suivantes = new Set(actuelles);
      if (suivantes.has(membreId)) suivantes.delete(membreId);
      else suivantes.add(membreId);
      return suivantes;
    });
  };

  return (
    <div>
      <PageHeader
        breadcrumbs={[{ label: 'Listes', to: '/listes' }, { label: l.nom }]}
        title={l.nom}
        subtitle={`${compte(l.organisations, 'entreprise', 'entreprises')} · ${compte(l.personnes, 'personne', 'personnes')}`}
        actions={
          <>
            <Button
              droit="modifier"
              variant="secondary"
              size="md"
              iconLeft={<Pencil className="h-4 w-4" />}
              onClick={() => { renommage.reset(); setEdition({ nom: l.nom, description: l.description ?? '', version: l.version }); }}
            >
              Renommer
            </Button>
            {exportVisible ? (
              <Button
                variant="secondary"
                size="md"
                iconLeft={<Download className="h-4 w-4" />}
                loading={exportListe.isPending}
                onClick={() => exportListe.mutate()}
              >
                Exporter la liste
              </Button>
            ) : null}
            <Button
              droit="supprimer"
              variant="destructive"
              size="md"
              iconLeft={<Trash2 className="h-4 w-4" />}
              loading={corbeille.isPending}
              onClick={() => setAConfirmer('corbeille')}
            >
              Corbeille
            </Button>
          </>
        }
      />

      {segmentsEnCause !== null ? (
        <div role="alert" className="mb-4 rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-900">
          <p>{segmentsEnCause.message}</p>
          <ul className="mt-1 list-disc pl-5">
            {segmentsEnCause.audiences.map((a) => (
              <li key={a.id}>
                <Link to="/audiences/$audienceId" params={{ audienceId: String(a.id) }} className="font-medium underline">{a.nom}</Link>
              </li>
            ))}
          </ul>
        </div>
      ) : null}

      {aConfirmer === 'corbeille' ? (
        <Confirmation
          titre="Mettre cette liste à la corbeille ?"
          libelle="Mettre à la corbeille"
          enCours={corbeille.isPending}
          horsLigne={corbeille.isPaused}
          onFermer={() => setAConfirmer(null)}
          onConfirmer={() => corbeille.mutate(undefined, { onSettled: () => setAConfirmer(null) })}
        >
          <p>« {l.nom} » ({compte(l.organisations, 'entreprise', 'entreprises')}, {compte(l.personnes, 'personne', 'personnes')}). Ses fiches ne sont pas touchées, et elle pourra en sortir.</p>
        </Confirmation>
      ) : aConfirmer === 'retrait' ? (
        <Confirmation
          titre={`Retirer ${compte(cochees.size, 'fiche', 'fiches')} de la liste ?`}
          libelle="Retirer"
          enCours={retrait.isPending}
          horsLigne={retrait.isPaused}
          onFermer={() => setAConfirmer(null)}
          onConfirmer={() => retrait.mutate(undefined, { onSettled: () => setAConfirmer(null) })}
        >
          <p>De « {l.nom} ». Les fiches elles-mêmes ne sont pas supprimées.</p>
        </Confirmation>
      ) : null}

      {edition !== null ? (
        <Card padding="md" className="mb-6">
          <form
            className="flex flex-wrap items-end gap-3"
            onSubmit={(e) => {
              e.preventDefault();
              if (edition.nom.trim() !== '') renommage.mutate(edition);
            }}
          >
            <label className="flex flex-col gap-1 text-xs font-semibold text-slate-600 dark:text-slate-300">
              Nom
              <Input value={edition.nom} maxLength={160} onChange={(e) => setEdition({ ...edition, nom: e.target.value })} className="w-72" />
            </label>
            <label className="flex flex-col gap-1 text-xs font-semibold text-slate-600 dark:text-slate-300">
              Description
              <Input
                value={edition.description}
                maxLength={1000}
                onChange={(e) => setEdition({ ...edition, description: e.target.value })}
                className="w-80"
              />
            </label>
            <Button type="submit" size="md" disabled={edition.nom.trim() === '' || renommage.isPending} loading={renommage.isPending}>
              Enregistrer
            </Button>
            <Button type="button" size="md" variant="ghost" onClick={saisie.garder(() => setEdition(null))}>
              Annuler
            </Button>
          </form>
          {estConflitDeVersion(renommage.error) ? <div className="mt-3"><FicheModifieeAilleurs enCours={liste.isFetching} onRecharger={() => void recharger()} /></div> : null}
        </Card>
      ) : null}

      <SiDroit droit="modifier">
        <ImportFichier listeId={id} onImporte={rafraichir} />
      </SiDroit>

      <Card padding="none" className="overflow-hidden">
        {cochees.size > 0 ? (
          <div className="flex flex-wrap items-center gap-2 border-b border-slate-200 bg-brand-50/60 px-4 py-2 text-sm dark:border-slate-800 dark:bg-slate-800/60">
            <span className="font-medium text-slate-700 dark:text-slate-200">{compte(cochees.size, 'fiche cochée', 'fiches cochées')}</span>
            <Button
              droit="modifier"
              size="sm"
              variant="secondary"
              loading={retrait.isPending}
              onClick={() => setAConfirmer('retrait')}
            >
              Retirer de la liste
            </Button>
            {exportVisible ? (
              <Button
                size="sm"
                variant="secondary"
                onClick={() => {
                  try {
                    toast.success(exporterMembres(`liste-${id}-selection.csv`, lignes.filter((m) => cochees.has(m.id))));
                  } catch (e) {
                    toast.error(e instanceof Error ? e.message : 'Export impossible.');
                  }
                }}
              >
                Exporter la sélection
              </Button>
            ) : null}
            <Button size="sm" variant="ghost" onClick={() => setCochees(new Set())}>
              Annuler la sélection
            </Button>
          </div>
        ) : null}
        {membres.isLoading ? (
          <div className="flex h-32 items-center justify-center">
            <Spinner />
          </div>
        ) : membres.error !== null ? (
          <QueryErrorState error={membres.error} contexte="les fiches de cette liste" onRetry={() => void membres.refetch()} />
        ) : lignes.length === 0 ? (
          <div className="p-6 text-center text-sm text-slate-500 dark:text-slate-400">
            Aucune fiche dans cette liste. Cochez des fiches dans{' '}
            <Link to="/companies" className="text-indigo-700 underline">Entreprises</Link> ou importez un fichier.
          </div>
        ) : (
          <div role="group" aria-label="Tableau des fiches de la liste" tabIndex={0} className="overflow-x-auto">
          <table className="w-full min-w-[640px] text-sm">
            <thead className="bg-slate-50 text-left text-xs font-semibold uppercase tracking-wider text-slate-500 dark:bg-slate-800/60 dark:text-slate-400">
              <tr>
                <th className="w-10 px-4 py-2.5">
                  <input
                    type="checkbox"
                    disabled={!cochable}
                    aria-label="Cocher toute la page"
                    checked={lignes.every((m) => cochees.has(m.id))}
                    onChange={(e) => setCochees(e.target.checked ? new Set(lignes.map((m) => m.id)) : new Set())}
                  />
                </th>
                <th className="px-4 py-2.5">Fiche</th>
                <th className="px-4 py-2.5">Organisation</th>
                <th className="px-4 py-2.5">Adresse</th>
                <th className="px-4 py-2.5">Ajoutée</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
              {lignes.map((m) => (
                <tr key={m.id} data-testid={`membre-${m.id}`}>
                  <td className="px-4 py-2.5">
                    <input
                      type="checkbox"
                      disabled={!cochable}
                      aria-label={`Cocher ${m.type === 'personne' ? `${m.first_name ?? ''} ${m.last_name ?? ''}` : (m.denomination ?? 'la fiche')}`}
                      checked={cochees.has(m.id)}
                      onChange={() => basculer(m.id)}
                    />
                  </td>
                  <td className="px-4 py-2.5">
                    <span className="inline-flex items-center gap-1.5">
                      {m.type === 'personne' ? <User className="h-3.5 w-3.5 text-slate-500" /> : <Building className="h-3.5 w-3.5 text-slate-500" />}
                      {m.type === 'personne' ? `${m.first_name ?? ''} ${m.last_name ?? ''}`.trim() : 'Organisation'}
                      {m.role !== null && m.role !== '' ? <span className="text-xs text-slate-500">· {libelleFonction(m.role)}</span> : null}
                    </span>
                  </td>
                  <td className="px-4 py-2.5">
                    {m.organisation_id !== null ? (
                      <Link
                        to="/companies/$companyId"
                        params={{ companyId: String(m.organisation_id) }}
                        className="text-indigo-700 hover:underline dark:text-indigo-300"
                      >
                        {m.denomination ?? `Fiche ${m.organisation_id}`}
                      </Link>
                    ) : (
                      '—'
                    )}
                  </td>
                  <td className="px-4 py-2.5 font-mono text-xs">{(m.type === 'personne' ? m.email : m.email_generic) ?? '—'}</td>
                  <td className="px-4 py-2.5 text-xs text-slate-500">
                    {m.origine === 'import' ? 'importée' : 'cochée'} le {new Date(m.ajoute_le).toLocaleDateString('fr-FR')}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
          </div>
        )}
        {pages > 1 ? (
          <div className="flex items-center justify-between border-t border-slate-100 px-4 py-2 text-xs dark:border-slate-800">
            <span>
              Page {page} / {pages} — {compte(total, 'fiche', 'fiches')}
            </span>
            <span className="flex gap-2">
              <Button size="sm" variant="ghost" disabled={page <= 1} onClick={() => allerPage(page - 1)}>
                Précédente
              </Button>
              <Button size="sm" variant="ghost" disabled={page >= pages} onClick={() => allerPage(page + 1)}>
                Suivante
              </Button>
            </span>
          </div>
        ) : null}
      </Card>
    </div>
  );
}

/**
 * Importer un fichier : ANALYSER (à blanc, rien n'est écrit), lire le bilan,
 * puis IMPORTER. Le bilan ne montre que des numéros de ligne, jamais les
 * valeurs du fichier.
 */
function ImportFichier({ listeId, onImporte }: { listeId: number; onImporte: () => void }) {
  const [fichier, setFichier] = useState<File | null>(null);
  const [bilan, setBilan] = useState<BilanImport | null>(null);
  const [illisibles, setIllisibles] = useState(false);

  const geste = useCleDeGeste();
  const envoi = useMutation({
    mutationFn: async (aBlanc: boolean) => {
      if (fichier === null) throw new Error('Aucun fichier choisi.');
      // Le fichier est lu ICI et envoyé en texte (`contenu`) : même contrôle
      // serveur (5 Mo, 20 000 lignes), et aucune dépendance au multipart.
      const contenu = await lireTexte(fichier);
      setIllisibles(aDesIllisibles(contenu));
      const corps = { contenu, a_blanc: aBlanc };
      return (await api.post<{ data: BilanImport }>(`/listes-manuelles/${listeId}/import`, corps, aBlanc ? undefined : geste.pour(corps))).data.data;
    },
    onSuccess: (b) => {
      setBilan(b);
      if (!b.a_blanc) {
        geste.terminer(); // le bouton se grise : réimporter ce fichier plus tard sera un nouveau geste
        toast.success(`${compte(b.rapprochees, 'ligne reconnue', 'lignes reconnues')}, ${compte(b.rejetees.introuvable + b.rejetees.format_inconnu, 'rejetée', 'rejetées')}.`);
        onImporte();
      }
    },
    onError: (e) => toast.error(messageServeur(e) ?? 'Import impossible.'),
  });

  const importable = fichier !== null && bilan !== null && bilan.a_blanc && bilan.rapprochees > 0;
  const importEnCours = envoi.isPending;

  return (
    <Card padding="md" className="mb-6">
      <div className="mb-2 flex items-center gap-2 text-sm font-semibold text-slate-900 dark:text-white">
        <FileUp className="h-4 w-4 text-slate-500" /> Importer un fichier
      </div>
      <p className="mb-3 text-sm md:text-xs text-slate-500 dark:text-slate-400">
        Un fichier CSV, une fiche par ligne : son numéro SIREN, son identifiant dans le CRM ou son adresse e-mail. Une ligne qui ne
        correspond à aucune fiche du CRM est rejetée : rien n’est jamais créé.
      </p>
      <div className="flex flex-wrap items-center gap-2">
        <input
          type="file"
          accept=".csv,.jsonl,.txt,text/csv,application/json"
          aria-label="Fichier à importer"
          onChange={(e) => {
            setFichier(e.target.files?.[0] ?? null);
            setBilan(null);
            setIllisibles(false);
          }}
          className="text-xs"
        />
        <Button size="sm" variant="secondary" disabled={fichier === null || envoi.isPending} onClick={() => envoi.mutate(true)}>
          Analyser (rien n’est écrit)
        </Button>
        <Button
          size="sm"
          disabled={importEnCours || !importable}
          loading={envoi.isPending}
          onClick={() => envoi.mutate(false)}
        >
          Importer {bilan !== null && bilan.a_blanc ? compte(bilan.rapprochees, 'ligne', 'lignes') : ''}
        </Button>
      </div>
      {illisibles ? <p role="status" className="mt-3 rounded-lg bg-amber-50 p-3 text-sm md:text-xs text-amber-900">{CARACTERES_ILLISIBLES}</p> : null}
      {bilan !== null ? (
        <div role="status" data-testid="bilan-import" className="mt-3 rounded-lg bg-slate-50 p-3 text-xs text-slate-700 dark:bg-slate-800/40 dark:text-slate-200">
          <div className="font-semibold">{bilan.a_blanc ? 'Analyse (rien n’a été écrit)' : 'Import terminé'}</div>
          <ul className="mt-1 space-y-0.5">
            <li>{compte(bilan.lignes_lues, 'ligne lue', 'lignes lues')}, {compte(bilan.rapprochees, 'reconnue', 'reconnues')} dans le CRM</li>
            <li>
              {compte(bilan.organisations_retrouvees, 'entreprise retrouvée', 'entreprises retrouvées')}, {compte(bilan.personnes_retrouvees, 'personne retrouvée', 'personnes retrouvées')}
            </li>
            <li>
              Rejetées : {bilan.rejetees.introuvable} {MOTIFS_REJET['introuvable']}, {bilan.rejetees.format_inconnu}{' '}
              {MOTIFS_REJET['format_inconnu']}
            </li>
            {(bilan.presse_refusees ?? 0) > 0 ? (
              <li>
                {compte(bilan.presse_refusees ?? 0, 'fiche de presse refusée', 'fiches de presse refusées')} : les médias et les journalistes n’entrent dans
                aucune liste : ils ne partent que par le segment presse
              </li>
            ) : null}
            {bilan.doublons_dans_le_fichier > 0 ? <li>{compte(bilan.doublons_dans_le_fichier, 'ligne en double', 'lignes en double')} dans le fichier, comptées une fois</li> : null}
            {bilan.ajout !== undefined ? (
              <li>
                Ajoutées : {bilan.ajout.ajoutes + bilan.ajout.reactives}, déjà présentes : {bilan.ajout.deja_presents}
              </li>
            ) : null}
          </ul>
          {bilan.exemples_rejets.length > 0 ? (
            <div className="mt-2">
              Lignes rejetées :{' '}
              {bilan.exemples_rejets.map((r) => `n° ${r.ligne} (${MOTIFS_REJET[r.motif] ?? r.motif})`).join(', ')}
            </div>
          ) : null}
        </div>
      ) : null}
    </Card>
  );
}
