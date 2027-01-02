/**
 * FICHE 360° — la timeline unifiée d'une personne.
 *
 * La timeline est un INDEX des touchpoints, jamais une copie de leur contenu
 * (plan §2.6) : chaque ligne référence sa source, le détail reste dans le
 * système qui l'a produit.
 *
 * L'encart « existe aussi dans l'autre univers » affiche un BOOLÉEN et rien
 * d'autre quand l'univers n'est pas accessible (plan §2.4.3). Ce n'est pas une
 * demi-mesure : sans lui, un opérateur business créerait une seconde fiche pour
 * quelqu'un qui en a déjà une — l'étanchéité produirait des doublons au lieu de
 * protéger.
 */
import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Link, useNavigate, useParams } from '@tanstack/react-router';
import { toast } from 'sonner';
import { Button, Card, CardTitle, EmptyState, FicheModifieeAilleurs, Modal, PageHeader, QueryErrorState, RelecturePerdue, StatusPill, type StatusTone, SiDroit, useAvantDePerdre, useFermetureRetenue } from '@/components/ui';
import { avecAnnule } from '@/lib/annule';
import { api, GESTE_PERDU, qualifierErreur, reponsePerdue } from '@/lib/api';
import { enteteVersion, estConflitDeVersion } from '@/lib/version';
import {
  ETAT_ENVOI_LIBELLES,
  RAISON_ECRIRE_LIBELLES,
  dateFr,
  erreursDeChamps,
  libelleFonction,
  libelleProvenance,
  messageServeur,
  type EnvoiFiche,
  type EtatEnvoi,
  type FicheDetail,
} from '@/features/contacts/ajout-rapide/types';
import { permissionsDe, PERMISSION_GERER_ESPACE, PERMISSION_MODIFIER_ENTREPRISES } from '@/features/origines/droits';
import { CanauxFiche } from './fiche/CanauxFiche';
import { ChronologieFiche } from './fiche/ChronologieFiche';
import { EtatProspectionBadge } from './fiche/EtatProspectionBadge';
import { NoteFiche } from './fiche/NoteFiche';
import { ProvenancesTiers } from './fiche/ProvenancesTiers';
import { ConsoleGate, ConsoleListSkeleton } from './ConsoleGate';
import { LIFECYCLE_LABELS, type TimelineResponse, type TimelineSubject } from './types';

type EntrepriseFiche = NonNullable<TimelineSubject['company']>;
/** Ce que la fiche ajoute à la réponse d'historique (absent : l'écran reste celui d'avant). */
type ReponseFiche = TimelineResponse & { fiche?: FicheDetail };

const TON_ENVOI: Record<EtatEnvoi, StatusTone> = { en_file: 'info', parti: 'success', refuse: 'danger', repondu: 'success', annule: 'neutral' };

export function PersonTimelinePage() {
  return (
    <ConsoleGate>
      <PersonTimelineContent />
    </ConsoleGate>
  );
}

function PersonTimelineContent() {
  const { personKey } = useParams({ from: '/layout/console/personnes/$personKey' });

  const timeline = useQuery<ReponseFiche>({
    queryKey: ['crm', 'person-timeline', personKey],
    queryFn: async () => (await api.get<ReponseFiche>(`/crm/persons/${personKey}/timeline`)).data,
  });
  // Le serveur reste l'autorité : l'écran cache seulement les gestes que le droit ne permet pas.
  const moi = useQuery({
    queryKey: ['auth', 'me'],
    queryFn: async () => (await api.get<{ roles?: string[]; permissions?: string[] }>('/auth/me')).data,
    retry: false,
    staleTime: 5 * 60 * 1000,
  });
  const droits = permissionsDe(moi.data);

  if (timeline.isLoading) {
    return (
      <div>
        <ConsoleListSkeleton rows={6} />
      </div>
    );
  }

  const data = timeline.data;
  // P0-3 — une panne n'est pas une fiche introuvable : seul un 404 l'est.
  if (data === undefined && timeline.error !== null && qualifierErreur(timeline.error).nature !== 'introuvable') {
    return (
      <div>
        <QueryErrorState error={timeline.error} contexte="l’historique de cette personne" onRetry={() => void timeline.refetch()} />
      </div>
    );
  }
  if (data === undefined) {
    return (
      <div>
        <EmptyState title="Fiche introuvable" description="Cette personne n’existe dans aucune base à laquelle vous avez accès." />
      </div>
    );
  }

  const fiche = data.fiche;
  const efface = fiche?.efface === true;
  // Écartée ou effacée : aucun geste, pas même « Restaurer » (il n'y a pas de retour arrière).
  const fermee = efface || (fiche?.ecart ?? null) !== null;
  const sujets = sujetsAffiches(data.subjects, fiche);
  const entreprise = sujets.find((s) => s.type === 'contact' && s.id === fiche?.contact_id)?.company ?? null;
  const identity = sujets[0];
  const displayName =
    identity === undefined
      ? efface ? 'Personne effacée' : 'Personne'
      : [identity.first_name, identity.last_name].filter(Boolean).join(' ') || 'Personne';

  return (
    <div>
      <PageHeader
        surTitre="CRM Pro"
        title={displayName}
        subtitle="Tout ce qui concerne cette personne."
        actions={
          fiche === undefined || fermee ? undefined : (
            <>
              {fiche.efface !== undefined && droits.has(PERMISSION_MODIFIER_ENTREPRISES) ? <NoteFiche personKey={personKey} /> : null}
              <SiDroit droit="modifier"><ActionsFiche fiche={fiche} entreprise={entreprise} personKey={personKey} relire={async () => { const r = await timeline.refetch(); return r.isError ? undefined : r.data?.fiche; }} /></SiDroit>
            </>
          )
        }
      />
      {timeline.isError ? <RelecturePerdue onRetry={() => void timeline.refetch()} /> : null}
      {fiche !== undefined && fermee ? <BandeauFermee fiche={fiche} /> : null}
      {fiche !== undefined && !fermee && fiche.retire_le !== null ? <BandeauCorbeille fiche={fiche} personKey={personKey} /> : null}

      <div className="grid grid-cols-1 gap-4 lg:grid-cols-[320px_minmax(0,1fr)]">
        <div className="flex flex-col gap-4">
          <Card>
            <CardTitle>Identité</CardTitle>
            {fiche?.etat_prospection !== undefined && <EtatProspectionBadge etat={fiche.etat_prospection} />}
            {sujets.length === 0 ? (
              <p className="mt-2 text-sm text-slate-500 dark:text-slate-400">
                {efface ? 'L’identité de cette personne a été effacée à sa demande.' : 'Aucune fiche dans les bases auxquelles vous avez accès.'}
              </p>
            ) : (
              <ul className="mt-2 flex flex-col gap-3 text-xs text-slate-600 dark:text-slate-300">
                {sujets.map((subject) => (
                  <li key={`${subject.universe}-${subject.type}-${subject.id}`}>
                    <div className="font-medium text-slate-900 dark:text-white">
                      {[subject.first_name, subject.last_name].filter(Boolean).join(' ')}
                    </div>
                    <div>{subject.email ?? '—'}</div>
                    {data.fiche !== undefined && subject.type === 'contact' && (
                      <>
                        {data.fiche.fonction !== '' && <div>{libelleFonction(data.fiche.fonction)}</div>}
                        <div>Provenance : {libelleProvenance(data.fiche.provenance)}</div>
                        {data.fiche.rappel_le !== null && (
                          <div className="font-medium text-slate-900">
                            Rappel prévu le {dateFr(data.fiche.rappel_le)}
                            {data.fiche.rappel_note ? ` : ${data.fiche.rappel_note}` : ''}
                          </div>
                        )}
                      </>
                    )}
                    {/* L'entreprise de la fiche a son propre bloc : elle n'est pas répétée ici. */}
                    {subject.company !== undefined && subject.company !== null && subject.company !== entreprise && (
                      <div className="text-slate-500">{subject.company.denomination ?? subject.company.siren}</div>
                    )}
                  </li>
                ))}
              </ul>
            )}
          </Card>

          {fiche !== undefined && !efface && <BlocEntreprise fiche={fiche} entreprise={entreprise} />}
          {fiche?.canaux !== undefined && !efface && (
            <CanauxFiche personKey={personKey} canauxFiche={fiche.canaux} peutEcarter={!fermee && droits.has(PERMISSION_GERER_ESPACE)} consigne={!fermee && !moi.isPending && !droits.has(PERMISSION_GERER_ESPACE)} />
          )}

          <Card>
            <CardTitle>Base</CardTitle>
            <ul className="mt-2 flex flex-col gap-2 text-xs">
              <UniverseLine
                label="Clients et prospects"
                accessible={data.universes.business.accessible}
                exists={data.universes.business.exists}
              />
              <UniverseLine
                label="Candidats"
                accessible={data.universes.vivier.accessible}
                exists={data.universes.vivier.exists}
              />
            </ul>
          </Card>

          {data.fiche !== undefined && <PeutOnEcrire fiche={data.fiche} />}
          {/* Le serveur ne sert pas une fiche effacée ou à la corbeille. */}
          {fiche !== undefined && !efface && fiche.retire_le === null && moi.data?.roles?.includes('owner') === true && <ProvenancesTiers contactId={fiche.contact_id} />}
        </div>

        <div className="flex flex-col gap-4">
        {data.fiche !== undefined ? (
          <ChronologieFiche personKey={personKey} contactId={data.fiche.contact_id} />
        ) : (
          <section aria-label="Historique">
            <Card>
              <CardTitle>Historique</CardTitle>
              {/* D25-011 — `data.data` n'est pas validé à l'exécution : `?.` évite l'écran blanc. */}
              {(data.data?.length ?? 0) === 0 ? (
                <p className="mt-2 text-sm text-slate-500 dark:text-slate-400">Aucun échange enregistré.</p>
              ) : (
                <ol className="mt-3 flex flex-col gap-3">
                  {data.data.map((entry) => (
                    <li key={`${entry.universe}-${entry.id}`} className="border-l-2 border-slate-200 pl-3 dark:border-slate-700">
                      <div className="text-xs text-slate-500">{entry.occurred_at ?? '—'}</div>
                      <div className="text-sm text-slate-900 dark:text-white">{avecAnnule(entry.title ?? entry.kind ?? '', entry)}</div>
                      <div className="text-xs text-slate-500">
                        {entry.universe === 'vivier' ? 'Candidats' : 'Clients et prospects'}
                        {entry.external_ref !== null && <> · {entry.external_ref}</>}
                      </div>
                    </li>
                  ))}
                </ol>
              )}
            </Card>
          </section>
        )}
        {data.fiche !== undefined && <EtatDesMessages fiche={data.fiche} />}
        </div>
      </div>
    </div>
  );
}

function UniverseLine({
  label,
  accessible,
  exists,
}: {
  label: string;
  accessible: boolean;
  exists: boolean;
}) {
  return (
    <li className="flex items-center justify-between gap-2">
      <span className="text-slate-600 dark:text-slate-300">{label}</span>
      {!exists ? (
        <StatusPill tone="neutral">Aucune fiche</StatusPill>
      ) : accessible ? (
        <StatusPill tone="success">Fiche présente</StatusPill>
      ) : (
        // Un booléen, et rien d'autre : ni nom, ni étape, ni activité.
        <StatusPill tone="info">Existe dans l’autre base</StatusPill>
      )}
    </li>
  );
}

// ── DM1-CON : ce que la fiche ajoute ────────────────────────────────────────

/** Une personne écartée ou à la corbeille n'est plus dans `subjects` : son identité vient alors de la fiche. */
function sujetsAffiches(sujets: TimelineSubject[], fiche: FicheDetail | undefined): TimelineSubject[] {
  if (fiche === undefined || fiche.efface === true || sujets.some((s) => s.type === 'contact')) return sujets;
  return [{ universe: 'business', type: 'contact', id: fiche.contact_id, first_name: fiche.first_name, last_name: fiche.last_name, email: fiche.email || null }, ...sujets];
}

function BandeauFermee({ fiche }: { fiche: FicheDetail }) {
  const efface = fiche.efface === true;
  return (
    <div role="status" aria-label={efface ? 'Personne effacée' : 'Personne mise à l’écart'} className="mb-4 rounded-xl bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-amber-200">
      {efface ? 'Personne effacée : aucune action n’est possible.' : `Mis à l’écart le ${dateFr(fiche.ecart?.le)}. Aucune action n’est possible ; rien n’est supprimé.`}
    </div>
  );
}

function BlocEntreprise({ fiche, entreprise }: { fiche: FicheDetail; entreprise: EntrepriseFiche | null }) {
  const nom = entreprise?.denomination ?? (fiche.organisation || entreprise?.siren || '—');
  return (
    <section aria-label="Entreprise">
      <Card>
        <CardTitle>Entreprise</CardTitle>
        <div className="mt-2 flex flex-col gap-1 text-xs text-slate-600 dark:text-slate-300">
          {entreprise === null ? (
            <span>{nom}</span>
          ) : (
            <Link to="/companies/$companyId" params={{ companyId: String(entreprise.id) }} className="text-brand-700 underline">{nom}</Link>
          )}
          {entreprise?.siren ? <span>SIREN : {entreprise.siren}</span> : null}
          <span>Étape : {LIFECYCLE_LABELS[fiche.etape] ?? fiche.etape}</span>
        </div>
      </Card>
    </section>
  );
}

function PeutOnEcrire({ fiche }: { fiche: FicheDetail }) {
  const { verdict, raison } = fiche.droit_ecrire;
  const mot = verdict === 'oui' ? 'Oui' : verdict === 'non' ? 'Non' : 'Avec prudence';
  const ton: StatusTone = verdict === 'oui' ? 'success' : verdict === 'non' ? 'danger' : 'warning';
  return (
    <section aria-label="Peut-on lui écrire ?">
      <Card>
        <div className="flex items-center justify-between gap-2">
          <CardTitle>Peut-on lui écrire ?</CardTitle>
          <StatusPill tone={ton}>{verdict === 'oui' ? 'Joignable' : verdict === 'non' ? 'Ne pas écrire' : 'À surveiller'}</StatusPill>
        </div>
        <p className="mt-2 text-sm font-semibold text-slate-900">{mot}</p>
        <p className="text-sm text-slate-600">{RAISON_ECRIRE_LIBELLES[raison] ?? raison}</p>
      </Card>
    </section>
  );
}

/** Une ligne du tableau, quelle que soit la forme reçue (serveur ou démo). */
function ligneEnvoi(e: EnvoiFiche) {
  if ('message' in e) return { cle: e.id, message: e.message, raison: e.raison, le: e.le };
  return {
    cle: `${e.inscription_id}-${e.etape}`,
    message: `${e.campagne ?? 'Campagne sans nom'} · message ${Math.max(1, e.etape)}`,
    raison: e.dernier_recours ? 'Adresse générique de l’entreprise, en dernier recours' : '',
    le: e.date,
  };
}

function EtatDesMessages({ fiche }: { fiche: FicheDetail }) {
  return (
    <section aria-label="État de ses messages (Envoi)">
      <Card>
        <CardTitle>État de ses messages (Envoi)</CardTitle>
        {fiche.envois.length === 0 ? (
          <p className="mt-2 text-sm text-slate-500">Aucun message envoyé à cette personne.</p>
        ) : (
          <div role="group" aria-label="Tableau des messages" tabIndex={0} className="mt-2 overflow-x-auto">
            <table className="w-full text-left text-sm">
              <caption className="sr-only">Messages envoyés à cette personne</caption>
              <thead className="text-xs text-slate-500">
                <tr>
                  <th scope="col" className="py-1 pr-3 font-medium">Message</th>
                  <th scope="col" className="py-1 pr-3 font-medium">État</th>
                  <th scope="col" className="py-1 pr-3 font-medium">Raison</th>
                  <th scope="col" className="py-1 font-medium">Date</th>
                </tr>
              </thead>
              <tbody>
                {fiche.envois.map((e) => ({ etat: e.etat, ...ligneEnvoi(e) })).map((e) => (
                  <tr key={e.cle} className="border-t border-slate-100 align-top">
                    <td className="py-2 pr-3 text-slate-900">{e.message}</td>
                    <td className="py-2 pr-3">
                      <StatusPill tone={TON_ENVOI[e.etat]}>{ETAT_ENVOI_LIBELLES[e.etat]}</StatusPill>
                    </td>
                    <td className="py-2 pr-3 text-xs text-slate-600">{e.raison}</td>
                    <td className="py-2 text-xs text-slate-600">{dateFr(e.le)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Card>
    </section>
  );
}

function BandeauCorbeille({ fiche, personKey }: { fiche: FicheDetail; personKey: string }) {
  const client = useQueryClient();
  const restaurer = useMutation({
    mutationFn: async () => { await api.post(`/crm/contacts/${fiche.contact_id}/restaurer`); },
    onSuccess: () => {
      toast.success('Fiche restaurée');
      void client.invalidateQueries({ queryKey: ['crm'] });
      void client.invalidateQueries({ queryKey: ['crm', 'person-timeline', personKey] });
    },
    onError: (e) => toast.error(messageServeur(e) ?? 'La restauration n’a pas pu se faire.'),
  });
  return (
    <div role="status" aria-label="Fiche dans la corbeille" className="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-xl bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-amber-200">
      <span>Cette fiche est dans la corbeille depuis le {dateFr(fiche.retire_le)}. Elle n’apparaît plus dans les listes, mais rien n’est supprimé.</span>
      <Button droit="supprimer" variant="secondary" size="sm" className="h-11 md:h-8" loading={restaurer.isPending} onClick={() => restaurer.mutate()}>
        Restaurer
      </Button>
    </div>
  );
}

type Fenetre = 'modifier' | 'retirer' | 'appel' | 'rappel' | null;

const CLS_CONTROLE =
  'h-11 w-full rounded-lg bg-white px-3 text-sm max-md:text-base text-slate-900 ring-1 ring-slate-300 focus:outline-none focus:ring-2 focus:ring-produit md:h-9';

function ActionsFiche({ fiche, entreprise, personKey, relire }: { fiche: FicheDetail; entreprise: EntrepriseFiche | null; personKey: string; relire: () => Promise<FicheDetail | undefined> }) {
  const client = useQueryClient();
  const navigate = useNavigate();
  const [fenetre, setFenetre] = useState<Fenetre>(null);
  const [erreurs, setErreurs] = useState<string[]>([]);
  const fermer = () => {
    setFenetre(null);
    setErreurs([]);
  };
  const rafraichir = () => {
    void client.invalidateQueries({ queryKey: ['crm'] });
    void client.invalidateQueries({ queryKey: ['crm', 'person-timeline', personKey] });
  };
  const enEchec = (e: unknown, repli: string) => {
    if (reponsePerdue(e)) { setErreurs([`${GESTE_PERDU} Regardez la fiche avant de recommencer.`]); rafraichir(); return; }
    const liste = erreursDeChamps(e);
    setErreurs(liste.length > 0 ? liste : [messageServeur(e) ?? repli]);
  };

  // Modifier
  const [prenom, setPrenom] = useState(fiche.first_name);
  const [nom, setNom] = useState(fiche.last_name);
  const [email, setEmail] = useState(fiche.email);
  // L'adresse telle qu'elle a REMPLI le champ, et si elle était masquée : un masque non retapé n'est pas envoyé.
  const [emailLu, setEmailLu] = useState({ valeur: fiche.email, masque: fiche.email_masque === true });
  // Le mot affiché, pas le code d'import : il ne part que s'il a été changé.
  const [fonction, setFonction] = useState(libelleFonction(fiche.fonction));
  const [numero, setNumero] = useState(fiche.telephone ?? '');
  const [numeroLu, setNumeroLu] = useState(fiche.telephone ?? '');
  const [fonctionLue, setFonctionLue] = useState(libelleFonction(fiche.fonction));
  // La version de ce qui a REMPLI le formulaire : une relecture pendant la saisie ne la change pas.
  const [version, setVersion] = useState(fiche.version);
  // Appel et rappel
  const [compteRendu, setCompteRendu] = useState('');
  const [dateRappel, setDateRappel] = useState('');
  const [noteRappel, setNoteRappel] = useState('');

  const remplir = (f: FicheDetail) => {
    setPrenom(f.first_name);
    setNom(f.last_name);
    setEmail(f.email);
    setEmailLu({ valeur: f.email, masque: f.email_masque === true });
    setFonction(libelleFonction(f.fonction));
    setFonctionLue(libelleFonction(f.fonction));
    setNumero(f.telephone ?? '');
    setNumeroLu(f.telephone ?? '');
    setVersion(f.version);
  };
  const ouvrir = (f: Exclude<Fenetre, null>) => {
    remplir(fiche);
    modifier.reset();
    setCompteRendu('');
    setDateRappel('');
    setNoteRappel('');
    setErreurs([]);
    setFenetre(f);
  };

  const modifier = useMutation({
    mutationFn: async () =>
      (await api.patch<{ data?: { person_key?: string | null }; etat_telephone?: string }>(`/crm/contacts/${fiche.contact_id}`, { first_name: prenom, last_name: nom, ...(emailLu.masque && email === emailLu.valeur ? {} : { email }), ...(fonction === fonctionLue ? {} : { fonction }), ...(numero === numeroLu ? {} : { phone: numero }) }, enteteVersion(version))).data,
    onSuccess: (rendu) => {
      if (rendu.etat_telephone === 'oppose') toast.warning('Fiche enregistrée. Ce numéro ne doit pas être appelé.');
      else toast.success('Fiche enregistrée');
      // t8 : la clé suit l'adresse e-mail ; rester sur l'ancienne afficherait « Aucune fiche ».
      const cle = rendu.data?.person_key;
      saisie.oublier();
      if (cle && cle !== personKey) void navigate({ to: '/console/personnes/$personKey', params: { personKey: cle }, replace: true });
      rafraichir();
      fermer();
    },
    onError: (e) => { if (!estConflitDeVersion(e)) enEchec(e, 'La modification n’a pas pu se faire.'); },
  });
  const recharger = useMutation({
    mutationFn: relire,
    onSuccess: (relue) => {
      if (relue === undefined) { setErreurs(['La fiche n’a pas pu être relue. Votre saisie est toujours là : réessayez.']); return; }
      setErreurs([]);
      remplir(relue);
      modifier.reset();
    },
  });
  const retirer = useMutation({
    mutationFn: async () => { await api.post(`/crm/contacts/${fiche.contact_id}/retirer`); },
    onSuccess: () => {
      toast.success('Fiche placée dans la corbeille');
      rafraichir();
      fermer();
    },
    onError: (e) => enEchec(e, 'Le retrait n’a pas pu se faire.'),
  });
  const appel = useMutation({
    mutationFn: async () => { await api.post(`/crm/persons/${personKey}/appels`, { compte_rendu: compteRendu }); },
    onSuccess: () => {
      toast.success('Appel noté');
      rafraichir();
      fermer();
    },
    onError: (e) => enEchec(e, 'L’appel n’a pas pu être noté.'),
  });
  const rappel = useMutation({
    mutationFn: async () => { await api.post(`/crm/persons/${personKey}/rappel`, { le: dateRappel, note: noteRappel }); },
    onSuccess: () => {
      toast.success('Rappel planifié');
      rafraichir();
      fermer();
    },
    onError: (e) => enEchec(e, 'Le rappel n’a pas pu être planifié.'),
  });

  // Une seule fenêtre à la fois : la réponse de l'une ne ferme pas l'autre, et son échec ne s'y affiche pas.
  // t11 : ce qui a été tapé dans la fenêtre ouverte, et pas encore enregistré.
  const saisie = useAvantDePerdre(
    fenetre === 'appel' ? compteRendu.trim() !== ''
      : fenetre === 'rappel' ? dateRappel !== '' || noteRappel.trim() !== ''
        : fenetre === 'modifier' && (prenom !== fiche.first_name || nom !== fiche.last_name || email !== fiche.email || fonction !== libelleFonction(fiche.fonction) || numero !== (fiche.telephone ?? '')),
  );
  const retenue = useFermetureRetenue(modifier.isPending || retirer.isPending || appel.isPending || rappel.isPending, saisie.garder(fermer), modifier.isPaused || retirer.isPaused || appel.isPaused || rappel.isPaused);

  // V4-15 : le serveur refuse ces deux gestes (409) sauf si le téléphone est « ouvert » ; on ne les propose alors pas. Ancienne API : le canal.
  const telephone = fiche.etat_telephone ?? (fiche.canaux?.some((c) => c.canal === 'appel' && c.etat === 'oppose') ? 'oppose' : 'ouvert');
  const refuseAppel = telephone !== 'ouvert' || fiche.retire_le !== null;
  const raisonTelephone =
    telephone === 'ouvert' ? 'Fiche à la corbeille : restaurez-la pour noter un appel.' : telephone !== 'oppose' ? 'Oppositions au téléphone illisibles : aucun appel pour le moment.'
      : fiche.motif_telephone === 'numero' ? 'Ce numéro ne doit pas être appelé.'
      : fiche.motif_telephone === 'opposition' ? 'Cette personne, ou son entreprise, ne veut plus être contactée : ne pas appeler.' : 'Cette personne refuse d’être appelée.';

  const alerte =
    erreurs.length > 0 ? (
      <div role="alert" className="rounded-lg bg-rose-50 p-3 text-sm text-rose-800 ring-1 ring-rose-200">
        {erreurs.join(' ')}
      </div>
    ) : retenue.avis;
  const pied = (action: () => void, enCours: boolean, libelle: string, tonDestructif = false) => (
    <>
      <Button variant="secondary" onClick={retenue.fermer}>
        Annuler
      </Button>
      <Button variant={tonDestructif ? 'destructive' : 'primary'} loading={enCours} onClick={() => { setErreurs([]); action(); }}>
        {libelle}
      </Button>
    </>
  );

  return (
    <>
      <Button variant="secondary" onClick={() => ouvrir('modifier')}>
        Modifier
      </Button>
      {refuseAppel ? <span className="self-center text-sm text-rose-800">{raisonTelephone}</span> : (
        <Button variant="secondary" onClick={() => ouvrir('rappel')}>
          Planifier un rappel
        </Button>
      )}
      <Button droit="supprimer" variant="secondary" disabled={fiche.retire_le !== null} onClick={() => ouvrir('retirer')}>
        Retirer
      </Button>
      {refuseAppel ? null : (
        <Button variant="primary" onClick={() => ouvrir('appel')}>
          Noter un appel
        </Button>
      )}

      <Modal open={fenetre === 'modifier'} onClose={retenue.fermer} title="Modifier la fiche" footer={pied(() => modifier.mutate(), modifier.isPending, 'Enregistrer')}>
        <div className="grid gap-3 sm:grid-cols-2">
          <ChampFiche label="Prénom" valeur={prenom} onChange={setPrenom} />
          <ChampFiche label="Nom" valeur={nom} onChange={setNom} />
          <ChampFiche label="E-mail" valeur={email} onChange={setEmail} type="email" />
          {emailLu.masque ? (
            <p className="text-sm text-slate-600 sm:col-span-2">Adresse masquée : laissée telle quelle, elle reste inchangée ; pour la corriger, saisissez-la en entier.</p>
          ) : null}
          {fiche.telephone === undefined ? null : <ChampFiche label="Téléphone" valeur={numero} onChange={setNumero} type="tel" />}
          {fiche.telephone_masque === true ? <p className="text-sm text-slate-600 sm:col-span-2">Numéro masqué : laissé tel quel, il reste inchangé ; pour le corriger, saisissez-le en entier.</p> : null}
          <ChampFiche label="Fonction" valeur={fonction} onChange={setFonction} />
          {entreprise !== null ? (
            <p className="text-sm text-slate-600 sm:col-span-2">
              L’étape ({LIFECYCLE_LABELS[fiche.etape] ?? fiche.etape}) se change sur la fiche de l’entreprise :{' '}
              <Link to="/companies/$companyId" params={{ companyId: String(entreprise.id) }} className="text-brand-700 underline">{entreprise.denomination ?? entreprise.siren ?? 'ouvrir la fiche'}</Link>
            </p>
          ) : null}
          <div className="space-y-2 sm:col-span-2">
            {estConflitDeVersion(modifier.error) ? <FicheModifieeAilleurs enCours={recharger.isPending} onRecharger={() => recharger.mutate()} /> : null}
            {alerte}
          </div>
        </div>
      </Modal>

      <Modal
        open={fenetre === 'retirer'}
        onClose={retenue.fermer}
        title="Retirer cette fiche ?"
        description="La fiche va dans la corbeille. Elle n’est pas supprimée : vous pourrez la restaurer à tout moment, avec son historique."
        footer={pied(() => retirer.mutate(), retirer.isPending, 'Retirer de la base', true)}
      >
        {alerte}
      </Modal>

      <Modal open={fenetre === 'appel'} onClose={retenue.fermer} title="Noter un appel" footer={pied(() => appel.mutate(), appel.isPending, 'Enregistrer')}>
        <label className="flex flex-col gap-1 text-sm font-medium text-slate-700">
          Compte rendu
          <textarea className="min-h-24 w-full rounded-lg bg-white p-3 text-sm max-md:text-base text-slate-900 ring-1 ring-slate-300 focus:outline-none focus:ring-2 focus:ring-produit" value={compteRendu} onChange={(e) => setCompteRendu(e.target.value)} />
        </label>
        <div className="mt-3">{alerte}</div>
      </Modal>

      <Modal open={fenetre === 'rappel'} onClose={retenue.fermer} title="Planifier un rappel" footer={pied(() => rappel.mutate(), rappel.isPending, 'Enregistrer')}>
        <div className="flex flex-col gap-3">
          <ChampFiche label="Date du rappel" valeur={dateRappel} onChange={setDateRappel} type="date" />
          <ChampFiche label="Note (facultatif)" valeur={noteRappel} onChange={setNoteRappel} />
          {alerte}
        </div>
      </Modal>
    </>
  );
}

function ChampFiche({ label, valeur, onChange, type = 'text' }: { label: string; valeur: string; onChange: (v: string) => void; type?: string }) {
  return (
    <label className="flex flex-col gap-1 text-sm font-medium text-slate-700">
      {label}
      <input type={type} className={CLS_CONTROLE} value={valeur} onChange={(e) => onChange(e.target.value)} />
    </label>
  );
}
