/**
 * FICHE D'UNE PERSONNE (LETTRE ET GUIDE) — lot L4-C.
 *
 * Identité, abonnement à la lettre (copie du consentement : la PREUVE reste
 * sur le site), tâches et timeline. Deux gestes :
 *   - poser une TÂCHE ou une relance (avec échéance), puis la terminer ;
 *   - RATTACHER à une entreprise : la personne devient un contact du hub, par
 *     le même dédoublonnage que l'ingestion. Un nom est exigé — on n'en
 *     fabrique jamais depuis une adresse.
 */
import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Link, useParams } from '@tanstack/react-router';
import { toast } from 'sonner';
import { Button, Card, CardTitle, EmptyState, Input, PageHeader, QueryErrorState, StatusPill, SiDroit, useAvantDePerdre } from '@/components/ui';
import { avecAnnule } from '@/lib/annule';
import { api, messageApiLisible } from '@/lib/api';
import { BadgeOpposee } from './BadgeOpposee';
import { ContenusAccordsCard } from './ContenusAccordsCard';
import { HistoriqueOrigines } from '@/features/origines/HistoriqueOrigines';
import { ChoixEntreprise, type EntrepriseChoisie } from './ChoixEntreprise';
import { ConsoleGate, ConsoleListSkeleton } from './ConsoleGate';
import {
  BASE_LEGALE_LABELS,
  NATURE_EMAIL_LABELS,
  SOURCE_PERSONNE_LABELS,
  STATUT_LETTRE_LABELS,
  type PersonneFiche,
} from './types';

function formatDate(value: string | null | undefined): string {
  if (value === null || value === undefined) return '—';
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? '—' : date.toLocaleDateString('fr-FR');
}

/** Pourquoi on ne prospecte pas cette personne : la règle est au serveur (`prospection_autorisee`), l'écran la met en mots. */
function raisonSansProspection({ email, email_nature, statut_lettre }: PersonneFiche['personne']): string {
  if (email === null || email === '') return 'Aucune adresse connue : aucune prospection.';
  if (statut_lettre === 'desabonne') return 'Cette personne s’est désabonnée de la newsletter : aucune prospection.';
  if (email_nature === 'perso') return 'Adresse personnelle sans consentement : aucune prospection.';
  if (email_nature === 'pro') return 'Cette personne a fait une demande, sans s’abonner à la newsletter : on lui répond, aucune prospection.';
  return 'On ne sait pas si cette adresse est professionnelle ou personnelle : aucune prospection.';
}

export function PersonneDetailPage() {
  return (
    <ConsoleGate>
      <PersonneDetailContent />
    </ConsoleGate>
  );
}

function PersonneDetailContent() {
  const { personneId } = useParams({ from: '/layout/console/lettre-et-guide/$personneId' });
  const queryClient = useQueryClient();

  const fiche = useQuery<PersonneFiche>({
    queryKey: ['crm', 'personne', personneId],
    queryFn: async () => (await api.get<PersonneFiche>(`/crm/personnes/${personneId}`)).data,
  });

  const rafraichir = () => {
    void queryClient.invalidateQueries({ queryKey: ['crm', 'personne', personneId] });
    void queryClient.invalidateQueries({ queryKey: ['crm', 'personnes'] });
  };

  const [titre, setTitre] = useState('');
  const [echeance, setEcheance] = useState('');
  const poserTache = useMutation({
    mutationFn: async () =>
      (
        await api.post<{ deja_consignee: boolean }>(`/crm/personnes/${personneId}/taches`, {
          title: titre.trim(),
          ...(echeance !== '' ? { due_at: echeance } : {}),
        })
      ).data,
    onSuccess: (data) => {
      toast.success(data.deja_consignee ? 'Tâche déjà posée.' : 'Tâche posée.');
      setTitre('');
      setEcheance('');
      rafraichir();
    },
    onError: () => toast.error('Tâche impossible : droit de modification requis.'),
  });

  const terminer = useMutation({
    mutationFn: async (activityId: number) =>
      (await api.post<{ done: boolean }>(`/crm/personnes/${personneId}/taches/${activityId}/terminer`)).data,
    onSuccess: () => {
      toast.success('Tâche terminée.');
      rafraichir();
    },
    onError: () => toast.error('Tâche introuvable ou déjà terminée.'),
  });

  const [entrepriseChoisie, setEntrepriseChoisie] = useState<EntrepriseChoisie | null>(null);
  const [erreurEntreprise, setErreurEntreprise] = useState<string | null>(null);
  const [prenom, setPrenom] = useState('');
  const [nom, setNom] = useState('');
  const rattacher = useMutation({
    mutationFn: async (companyId: number) =>
      (
        await api.post<{ contact_created: boolean }>(`/crm/personnes/${personneId}/rattacher`, {
          company_id: companyId,
          ...(prenom.trim() !== '' ? { first_name: prenom.trim() } : {}),
          ...(nom.trim() !== '' ? { last_name: nom.trim() } : {}),
        })
      ).data,
    onSuccess: (data) => {
      setPrenom('');
      setNom('');
      toast.success(data.contact_created ? 'Rattachée — fiche contact créée.' : 'Rattachée à une fiche contact existante.');
      rafraichir();
    },
    onError: (err) =>
      toast.error(
        messageApiLisible(err) ??
          'Rattachement impossible : choisissez l’entreprise dans la liste et indiquez le nom de famille.',
      ),
  });

  useAvantDePerdre([titre, echeance, prenom, nom].some((v) => v.trim() !== ''));

  if (fiche.isLoading) {
    return (
      <div>
        <ConsoleListSkeleton rows={6} />
      </div>
    );
  }

  if (fiche.data === undefined) {
    return (
      <div>
        {fiche.error !== null ? (
          <QueryErrorState error={fiche.error} contexte="la fiche de la personne" onRetry={() => void fiche.refetch()} />
        ) : (
          <EmptyState title="Fiche introuvable" description="Cette personne n’existe pas dans votre univers." />
        )}
      </div>
    );
  }

  const { personne, abonnement, entreprise, taches, timeline, contenus_accords } = fiche.data;
  const nomAffiche = [personne.first_name, personne.last_name].filter(Boolean).join(' ') || personne.email || 'Personne';
  const nomConnu = (personne.last_name ?? '') !== '';
  const nomManquant = !nomConnu && nom.trim() === '';
  const baseLegale = (code: string | null | undefined) => (code ? (BASE_LEGALE_LABELS[code] ?? code) : '—');

  return (
    <div>
      <PageHeader
        title={nomAffiche}
        subtitle={`${SOURCE_PERSONNE_LABELS[personne.premiere_source] ?? personne.premiere_source} · arrivée le ${formatDate(personne.premiere_source_at)}`}
      />

      {!personne.prospection_autorisee && (
        <div
          role="note"
          className="mb-4 rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-900 ring-1 ring-amber-200 dark:bg-amber-950 dark:text-amber-100 dark:ring-amber-800"
        >
          {raisonSansProspection(personne)}
        </div>
      )}

      <div className="grid grid-cols-1 gap-4 [overflow-wrap:anywhere] lg:grid-cols-[340px_1fr]">
        <div className="flex min-w-0 flex-col gap-4">
          <Card>
            <CardTitle>Identité</CardTitle>
            <div className="mt-2 flex flex-col gap-1 text-xs text-slate-600 dark:text-slate-300">
              <div>
                {personne.email ?? '—'} <BadgeOpposee opposition={personne.opposition} />
              </div>
              <div className="text-slate-500">{NATURE_EMAIL_LABELS[personne.email_nature]}</div>
              <div className="text-slate-500">Base légale : {baseLegale(personne.legal_basis)}</div>
              <div className="text-slate-500">Conservée : aucune suppression automatique</div>
              <Link
                to="/console/personnes/$personKey"
                params={{ personKey: personne.person_key }}
                className="mt-1 underline decoration-dotted underline-offset-2 hover:text-brand-600"
              >
                Tout l’historique de cette personne
              </Link>
            </div>
          </Card>

          <Card>
            <CardTitle>Newsletter</CardTitle>
            <div className="mt-2 flex flex-col gap-1 text-xs text-slate-600 dark:text-slate-300">
              <StatusPill tone={abonnement?.statut === 'abonne' ? 'success' : 'neutral'}>
                {STATUT_LETTRE_LABELS[abonnement?.statut ?? 'aucun']}
              </StatusPill>
              {abonnement !== null && (
                <>
                  <div>Base légale : {baseLegale(abonnement.legal_basis)}</div>
                  <div>Consentement : {abonnement.consent_version ?? '—'} · {formatDate(abonnement.consent_at)}</div>
                  <div>Placement : {abonnement.source_slug ?? '—'}</div>
                  {abonnement.desabonne_at !== null && <div>Désabonné le {formatDate(abonnement.desabonne_at)}</div>}
                </>
              )}
              <p className="mt-1 text-sm text-slate-500">
                Copie du consentement : la preuve (texte, horodatage, double confirmation) reste sur le site.
              </p>
            </div>
          </Card>

          <ContenusAccordsCard bloc={contenus_accords} />

          <Card>
            <CardTitle>Entreprise</CardTitle>
            {entreprise !== null ? (
              <p className="mt-2 text-xs text-slate-600 dark:text-slate-300">
                {entreprise.denomination ?? '—'} · SIREN {entreprise.siren ?? '—'}
              </p>
            ) : !personne.prospection_autorisee ? (
              <p className="mt-2 text-sm text-slate-500 dark:text-slate-400">
                Non rattachée. Le rattachement est fermé : il ferait entrer la personne dans le hub et les segments, qui
                servent à la prospection.
              </p>
            ) : (
              <SiDroit droit="modifier" sinon={<p className="mt-2 text-sm text-slate-500">Non rattachée.</p>}>
              <div className="mt-2 flex flex-col gap-2">
                <p className="text-sm text-slate-500 dark:text-slate-400">
                  Non rattachée. Une fois rattachée, elle rejoint le hub de contacts et les segments.
                </p>
                <ChoixEntreprise
                  valeur={entrepriseChoisie}
                  onChange={(choix) => {
                    setEntrepriseChoisie(choix);
                    if (choix !== null) setErreurEntreprise(null);
                  }}
                  erreur={erreurEntreprise}
                  disabled={rattacher.isPending}
                />
                {!nomConnu && (
                  <>
                    <Input value={prenom} onChange={(e) => setPrenom(e.target.value)} placeholder="Prénom (facultatif)" aria-label="Prénom" />
                    <Input value={nom} onChange={(e) => setNom(e.target.value)} placeholder="Nom de famille (requis)" aria-label="Nom de famille" />
                  </>
                )}
                <Button
                  variant="primary"
                  size="sm"
                  disabled={rattacher.isPending || nomManquant}
                  onClick={() => {
                    if (entrepriseChoisie === null) {
                      setErreurEntreprise('Choisissez une entreprise dans la liste.');
                      return;
                    }
                    rattacher.mutate(entrepriseChoisie.id);
                  }}
                >
                  Rattacher à cette entreprise
                </Button>
              </div>
              </SiDroit>
            )}
          </Card>
        </div>

        <div className="flex min-w-0 flex-col gap-4">
          <Card>
            <CardTitle>Tâches et relances</CardTitle>
            <SiDroit droit="modifier">
            <div className="mt-2 flex flex-wrap items-end gap-2">
              <Input
                value={titre}
                onChange={(e) => setTitre(e.target.value)}
                placeholder="ex. Retrouver l’entreprise (SIREN)"
                aria-label="Titre de la tâche"
                className="min-w-64 flex-1"
              />
              <Input type="date" value={echeance} onChange={(e) => setEcheance(e.target.value)} aria-label="Échéance" className="w-40" />
              <Button variant="primary" size="sm" disabled={poserTache.isPending || titre.trim().length < 3} onClick={() => poserTache.mutate()}>
                Poser
              </Button>
            </div>
            </SiDroit>
            {taches.length === 0 ? (
              <p className="mt-2 text-sm text-slate-500 dark:text-slate-400">Aucune tâche.</p>
            ) : (
              <ul className="mt-3 flex flex-col gap-2">
                {taches.map((t) => (
                  <li key={t.id} className="flex items-center justify-between gap-2 text-xs">
                    <span className={t.done_at !== null ? 'text-slate-500 line-through' : 'text-slate-800 dark:text-slate-100'}>
                      {t.title} {t.due_at !== null && <>· échéance {formatDate(t.due_at)}</>}
                    </span>
                    {t.done_at === null && (
                      <Button droit="modifier" variant="secondary" size="sm" disabled={terminer.isPending} onClick={() => terminer.mutate(t.id)}>
                        Terminer
                      </Button>
                    )}
                  </li>
                ))}
              </ul>
            )}
          </Card>

          <HistoriqueOrigines personneId={personneId} bloc={contenus_accords} integre />

          <Card>
            <CardTitle>Historique</CardTitle>
            {timeline.length === 0 ? (
              <p className="mt-2 text-sm text-slate-500 dark:text-slate-400">Aucun échange enregistré.</p>
            ) : (
              <ol className="mt-3 flex flex-col gap-3">
                {timeline.map((entry) => (
                  <li key={entry.id} className="border-l-2 border-slate-200 pl-3 dark:border-slate-700">
                    <div className="text-xs text-slate-500">{formatDate(entry.occurred_at)}</div>
                    <div className="text-sm text-slate-900 dark:text-white">{avecAnnule(entry.title ?? entry.kind ?? '', entry)}</div>
                  </li>
                ))}
              </ol>
            )}
          </Card>
        </div>
      </div>
    </div>
  );
}
