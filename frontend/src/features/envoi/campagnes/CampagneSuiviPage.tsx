/**
 * DM2-CAM — suivi d'une campagne : progression, ce qui se passe maintenant,
 * résultats par message et par boîte, état de chaque destinataire, test A/B.
 *
 * Les réponses sont l'indicateur principal. Aucun clic n'est suivi : les
 * ouvertures ne sont pas mesurées et la carte dit « non suivi », jamais 0.
 */
import { useState, type ReactNode } from 'react';
import { Link, useParams } from '@tanstack/react-router';
import { Card, EmptyState, KpiCard, PageHeader, QueryErrorState, RelecturePerdue, Skeleton, StatusPill, Tabs, TableScroll } from '@/components/ui';
import { reponsePerdue } from '@/lib/api';
import { useCampagne, useLiensCampagne, type FicheCampagne } from './api';
import { BandeauEnvoiFerme } from './composants/BandeauEnvoiFerme';
import { BarreProgression } from './composants/BarreProgression';
import { CompteursRepli, type RepliCompteurs } from './composants/CompteursRepli';
import { GestesCampagne } from './composants/GestesCampagne';
import { AnnulerValidation } from './composants/AnnulerValidation';
import { BandeauLiens, LiensRetenus } from './composants/LiensRetenus';
import { TableauDestinataires } from './composants/TableauDestinataires';
import { TableauDeBord } from './composants/TableauDeBord';
import { JournalCampagne } from './composants/JournalCampagne';
import { dateRelative, estEnAttente, jourEtMois, messagesEnvoyes, nombre, pourcentage, STATUT_LIBELLE, STATUT_FORME, STATUT_TON, texteDomaine } from './composants/libelles';

type Onglet = 'progression' | 'destinataires' | 'ab' | 'message' | 'boite' | 'liens' | 'journal';

const jourCourt = new Intl.DateTimeFormat('fr-FR', { timeZone: 'Europe/Paris', weekday: 'short' });

function Tuile({ id, children }: { id: string; children: ReactNode }) {
  return <div data-testid={id}>{children}</div>;
}

type Issues = FicheCampagne['compteurs']['issues'];

/** Ordre de la barre = priorité de la partition côté serveur ; le libellé se lit sans la couleur. */
const ISSUES: Array<{ cle: keyof Issues; libelle: string; classe: string }> = [
  { cle: 'opposition', libelle: 'Oppositions', classe: 'bg-slate-700' },
  { cle: 'rebond_dur', libelle: 'Rebonds durs', classe: 'bg-rose-600' },
  { cle: 'reponse', libelle: 'Réponses', classe: 'bg-emerald-600' },
  { cle: 'rebond_mou', libelle: 'Rebonds mous', classe: 'bg-amber-500' },
  { cle: 'arretee_autre', libelle: 'Arrêtés', classe: 'bg-slate-400' },
  { cle: 'terminee', libelle: 'Terminés', classe: 'bg-violet-400' },
  { cle: 'active', libelle: 'En cours', classe: 'bg-produit' },
];

/** Pourcentages entiers dont la somme vaut exactement 100 (plus fort reste) ; l'API ne donne que des effectifs. */
function partsEntieres(valeurs: number[]): number[] {
  const somme = valeurs.reduce((a, b) => a + b, 0);
  if (somme === 0) return valeurs.map(() => 0);
  const brut = valeurs.map((v) => (v / somme) * 100);
  const bas = brut.map(Math.floor);
  const ordre = brut.map((b, i) => ({ i, reste: b - Math.floor(b) })).sort((a, b) => b.reste - a.reste || a.i - b.i);
  const manque = 100 - bas.reduce((a, b) => a + b, 0);
  for (let k = 0; k < manque; k++) bas[ordre[k]!.i]! += 1;
  return bas;
}

function BarreIssues({ issues }: { issues: Issues }) {
  const valeurs = ISSUES.map((i) => issues[i.cle]);
  const somme = valeurs.reduce((a, b) => a + b, 0);
  if (somme === 0) return <p className="mt-3 text-sm text-slate-600">Aucune personne inscrite pour l’instant.</p>;
  const parts = partsEntieres(valeurs);
  return (
    <div data-testid="barre-issues" className="mt-3">
      <div className="flex gap-px h-3 w-full overflow-hidden rounded-full bg-slate-100" aria-hidden>
        {ISSUES.map((i, k) => (valeurs[k]! > 0 ? <span key={i.cle} className={i.classe} style={{ width: `${(valeurs[k]! / somme) * 100}%` }} /> : null))}
      </div>
      <ul className="mt-3 grid grid-cols-1 gap-x-4 gap-y-1 text-sm text-slate-700 sm:grid-cols-2 lg:grid-cols-4">
        {ISSUES.map((i, k) => (
          <li key={i.cle} className="flex items-center gap-2">
            <span className={`inline-block size-2.5 shrink-0 rounded-full ${i.classe}`} aria-hidden />
            <span>
              {i.libelle} : <span className="font-semibold tabular-nums text-slate-900">{nombre(valeurs[k]!)}</span> ({parts[k]} %)
            </span>
          </li>
        ))}
      </ul>
      <p className="mt-2 text-xs text-slate-500">Total : 100 %</p>
    </div>
  );
}

function CartesCompteurs({ compteurs: k }: { compteurs: FicheCampagne['compteurs'] }) {
  return (
    <section aria-labelledby="titre-compteurs" className="space-y-3">
      <h2 id="titre-compteurs" className="text-lg font-bold text-slate-900">Compteurs réels</h2>
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
        <Tuile id="carte-inscrits"><KpiCard label="Inscrits" value={nombre(k.inscrits)} sublabel="personnes dans la séquence" /></Tuile>
        <Tuile id="carte-envoyes"><KpiCard label="Envoyés" value={nombre(k.envoyes)} sublabel={`${nombre(k.touches)} ${k.touches > 1 ? 'personnes touchées' : 'personne touchée'}`} /></Tuile>
        <Tuile id="carte-ouverts"><KpiCard label="Ouverts" value={k.ouverts === null ? 'Non suivi' : nombre(k.ouverts)} sublabel="pas mesuré par l’application" tone="slate" /></Tuile>
        <Tuile id="carte-reponses"><KpiCard label="Réponses" value={nombre(k.reponses)} sublabel="personnes ayant répondu" tone="emerald" /></Tuile>
        <Tuile id="carte-rebonds"><KpiCard label="Rebonds" value={nombre(k.rebonds_durs + k.rebonds_mous)} sublabel={`${nombre(k.rebonds_durs)} ${k.rebonds_durs > 1 ? 'durs' : 'dur'} · ${nombre(k.rebonds_mous)} ${k.rebonds_mous > 1 ? 'mous' : 'mou'}`} tone="rose" /></Tuile>
        <Tuile id="carte-oppositions"><KpiCard label="Oppositions" value={nombre(k.oppositions)} sublabel="désinscriptions et refus de contact" tone="slate" /></Tuile>
        <Tuile id="carte-arretes"><KpiCard label="Arrêtés" value={nombre(k.issues.arretee_autre)} sublabel="suite arrêtée, hors opposition" tone="slate" /></Tuile>
      </div>
      <Card className="p-4">
        <h3 className="text-sm font-semibold text-slate-900">Où en sont les personnes inscrites</h3>
        <BarreIssues issues={k.issues} />
      </Card>
    </section>
  );
}

/** Le serveur n'a pas pu calculer ce tableau à temps : on le dit, on n'affiche jamais zéro à la place. */
function NonLus({ quoi }: { quoi: string }) {
  return <p role="status" className="mt-3 text-sm text-amber-900">{quoi} : non lus. Le calcul a pris trop de temps ; rechargez la page dans un instant.</p>;
}

function Progression({ fiche }: { fiche: FicheCampagne }) {
  const { campagne: c, compteurs, par_jour: parJour, derniers_evenements: evenements, maintenant } = fiche;
  const touchees = c.touches > 1 ? 'personnes touchées' : 'personne touchée';
  const maxJour = Math.max(1, ...parJour.map((j) => j.envoyes));
  // Le serveur rend des parts de 0 à 1 ; rien de parti = « — » ; une limite à 0 veut dire « non fournie ».
  const taux = (valeur: number, sur: number) => (sur === 0 ? '—' : pourcentage(valeur * 100));
  return (
    <div className="space-y-6">
      <TableauDeBord fiche={fiche} />
      <CartesCompteurs compteurs={compteurs} />
      <CompteursRepli repli={(compteurs as { repli?: RepliCompteurs | null }).repli} />
      <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
        <Tuile id="tuile-envoyes">
          <KpiCard label="Envoyés" value={nombre(c.envoyes)} sublabel={`${nombre(c.touches)} ${touchees} sur ${nombre(c.total)} · ${pourcentage(c.total === 0 ? 0 : (c.touches / c.total) * 100, 0)}`} />
        </Tuile>
        <Tuile id="tuile-reponses">
          <KpiCard label="Réponses" value={nombre(c.reponses)} sublabel={`${nombre(c.reponses_interessees)} ${c.reponses_interessees > 1 ? 'intéressées' : 'intéressée'}`} tone="emerald" />
        </Tuile>
        <Tuile id="tuile-refus">
          <KpiCard label="Refusés à l’envoi" value={nombre(compteurs.refuses)} sublabel={`${taux(compteurs.taux_refus, compteurs.envoyes + compteurs.refuses)}${compteurs.limite_refus > 0 ? ` · limite ${pourcentage(compteurs.limite_refus * 100, 0)}` : ''}`} tone={compteurs.limite_refus > 0 && compteurs.taux_refus > compteurs.limite_refus ? 'rose' : 'slate'} />
        </Tuile>
        <Tuile id="tuile-desinscriptions">
          <KpiCard label="Désinscriptions" value={nombre(compteurs.desinscriptions)} sublabel={taux(compteurs.taux_desinscription, compteurs.touches)} tone="slate" />
        </Tuile>
      </div>

      <Card className="p-4">
        <h2 className="text-lg font-bold text-slate-900">Progression</h2>
        <div className="mt-3">
          <BarreProgression touches={c.touches} total={c.total} nom={c.nom} />
        </div>
        <h3 className="mt-6 text-sm font-semibold text-slate-900">Envoyés par jour</h3>
        {fiche.tableaux_lus === false ? <NonLus quoi="Envoyés par jour" /> : null}
        <ul className="mt-3 flex h-28 items-end gap-2" aria-label="Messages envoyés ces sept derniers jours">
          {parJour.map((j) => (
            <li key={j.jour} className="flex h-full min-w-0 flex-1 flex-col items-center justify-end gap-1">
              <span className="text-xs tabular-nums text-slate-600">{j.envoyes}</span>
              <span className="w-full max-w-10 rounded-t bg-produit" style={{ height: `${Math.max(2, (j.envoyes / maxJour) * 100)}%` }} aria-hidden />
              <span className="text-xs text-slate-500">{jourCourt.format(new Date(`${j.jour}T12:00:00.000Z`))}</span>
            </li>
          ))}
        </ul>
      </Card>

      <Card className="p-4">
        <h2 className="text-lg font-bold text-slate-900">Ce qui se passe</h2>
        <ul className="mt-3 space-y-2 text-sm text-slate-700">
          {c.statut === 'programmee' ? (
            <li><span className="font-medium text-slate-900">Programmée, à lancer :</span> rien ne part tant que vous n’avez pas cliqué « Lancer » (un code de double authentification est demandé).</li>
          ) : null}
          {c.statut === 'en_pause' ? <li>La campagne est en pause : rien ne part tant que vous ne la reprenez pas.</li> : null}
          {(c.statut === 'en_cours' || c.statut === 'programmee') && c.prochain_envoi_le !== null ? (
            <li>
              <span className="font-medium text-slate-900">Prochain départ :</span> {dateRelative(c.prochain_envoi_le, maintenant)}
              {fiche.fin_prevue_le !== null ? ` · fin prévue le ${jourEtMois(fiche.fin_prevue_le)}` : ''}
            </li>
          ) : null}
          {compteurs.arretes_entreprise > 0 ? (
            <li>
              Campagne arrêtée pour {compteurs.arretes_entreprise} {compteurs.arretes_entreprise > 1 ? 'entreprises' : 'entreprise'} : un contact a répondu, les relances s’arrêtent pour toute l’entreprise.
            </li>
          ) : null}
          {compteurs.en_pause_absence > 0 ? (
            <li>
              {compteurs.en_pause_absence} {compteurs.en_pause_absence > 1 ? 'personnes sont absentes du bureau' : 'personne est absente du bureau'} : la suite est en pause, reprise au retour.
            </li>
          ) : null}
          {evenements.map((e) => (
            <li key={String(e.id)} className="flex flex-wrap items-baseline gap-x-2">
              <span className="text-xs tabular-nums text-slate-500">{dateRelative(e.survenu_le, maintenant)}</span>
              <span>
                <span className="font-medium text-slate-900">{e.adresse}</span> : {libelleEvenement(e)}
              </span>
            </li>
          ))}
        </ul>
      </Card>
    </div>
  );
}

function libelleEvenement(e: FicheCampagne['derniers_evenements'][number]): string {
  switch (e.type) {
    case 'reponse': return 'a répondu, ses relances sont annulées';
    case 'rebond_dur': return `refusé (${e.libelle ?? 'adresse refusée'})`;
    case 'rebond_mou': return `refus temporaire (${e.libelle ?? 'nouvel essai prévu'})`;
    case 'plainte': return 'a signalé le message comme indésirable';
    case 'desinscription': return 'désinscription';
    default: return e.libelle ?? 'message remis';
  }
}

function TestAB({ fiche }: { fiche: FicheCampagne }) {
  const ab = fiche.ab;
  if (ab === null) return <EmptyState title="Pas de test A/B" description="Cette campagne n’a qu’une seule version de l’objet." />;
  const heures = ab.choix_automatique_le === null ? null : Math.max(1, Math.round((new Date(ab.choix_automatique_le).getTime() - new Date(fiche.maintenant).getTime()) / 3_600_000));
  return (
    <div className="space-y-4">
      <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
        {ab.versions.map((v) => (
          <Card key={v.version} className="p-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <h2 className="text-lg font-bold text-slate-900">
                Version {v.version} · « {v.objet} »
              </h2>
              {v.en_tete ? <StatusPill tone="success">En tête</StatusPill> : null}
            </div>
            <dl className="mt-4 grid grid-cols-3 gap-3 text-sm">
              <div>
                <dt className="text-xs text-slate-500">Envoyés</dt>
                <dd className="text-lg font-semibold tabular-nums text-slate-900">{nombre(v.envoyes)}</dd>
              </div>
              <div>
                <dt className="text-xs text-slate-500">Réponses</dt>
                <dd className="text-lg font-semibold tabular-nums text-slate-900">{nombre(v.reponses)}</dd>
              </div>
              <div>
                <dt className="text-xs text-slate-500">Taux de réponse</dt>
                <dd className="text-lg font-semibold tabular-nums text-slate-900">{pourcentage(v.taux_reponse)}</dd>
              </div>
            </dl>
          </Card>
        ))}
      </div>
      <p className="text-sm text-slate-600">
        {ab.gagnant !== null
          ? `Gagnant : version ${ab.gagnant} (critère : réponses).`
          : `Gagnant choisi seul dans ${heures ?? 0} h (critère : réponses).`}
      </p>
    </div>
  );
}

const GRILLE_MESSAGE = '180px 90px 90px 90px 110px';

function ParMessage({ fiche }: { fiche: FicheCampagne }) {
  const total = fiche.sequence.length;
  if (fiche.tableaux_lus === false) return <NonLus quoi="Résultats par message" />;
  return (
    <TableScroll template={GRILLE_MESSAGE} className="rounded-xl bg-white shadow-sm ring-1 ring-slate-200">
      <table className="w-full text-left text-sm">
        <caption className="sr-only">Résultats par message de la séquence</caption>
        <thead className="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
          <tr>
            <th scope="col" className="px-4 py-2 font-semibold">Message</th>
            <th scope="col" className="px-4 py-2 text-right font-semibold">Envoyés</th>
            <th scope="col" className="px-4 py-2 text-right font-semibold">Réponses</th>
            <th scope="col" className="px-4 py-2 text-right font-semibold">Rebonds</th>
            <th scope="col" className="px-4 py-2 text-right font-semibold">Refusés à l’envoi</th>
          </tr>
        </thead>
        <tbody className="divide-y divide-slate-100">
          {fiche.sequence.map((s) => (
            <tr key={s.etape}>
              <th scope="row" className="px-4 py-3 font-medium text-slate-900">
                Jour {s.delai_jours === 0 ? '0' : `+${s.delai_jours}`} · {s.etape === 1 ? 'Premier message' : s.etape === total ? 'Dernier mot' : 'Relance'}
              </th>
              <td className="px-4 py-3 text-right tabular-nums">{nombre(s.envoyes)}</td>
              <td className="px-4 py-3 text-right tabular-nums">{s.envoyes === 0 ? '—' : nombre(s.reponses)}</td>
              <td className="px-4 py-3 text-right tabular-nums">{s.envoyes === 0 ? '—' : nombre(s.rebonds)}</td>
              <td className="px-4 py-3 text-right tabular-nums">{nombre(s.refus)}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </TableScroll>
  );
}

function ParBoite({ fiche }: { fiche: FicheCampagne }) {
  if (fiche.tableaux_lus === false) return <NonLus quoi="Résultats par boîte" />;
  if (fiche.par_boite.length === 0) return <EmptyState title="Aucune boîte choisie" description="L’envoi prendra une boîte active du premier domaine prêt. Les chiffres apparaîtront ici dès le premier départ." />;
  return (
    <Card className="overflow-x-auto">
      <table className="w-full text-left text-sm">
        <caption className="sr-only">Résultats par boîte d’envoi</caption>
        <thead className="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
          <tr>
            <th scope="col" className="px-4 py-2 font-semibold">Boîte</th>
            <th scope="col" className="px-4 py-2 text-right font-semibold">Envoyés</th>
            <th scope="col" className="px-4 py-2 text-right font-semibold">Réponses</th>
            <th scope="col" className="px-4 py-2 text-right font-semibold">Rebonds</th>
            <th scope="col" className="px-4 py-2 text-right font-semibold">Plaintes</th>
            <th scope="col" className="px-4 py-2 text-right font-semibold">Refusés à l’envoi</th>
          </tr>
        </thead>
        <tbody className="divide-y divide-slate-100">
          {fiche.par_boite.map((b) => (
            <tr key={String(b.boite_id)}>
              <th scope="row" className="break-all px-4 py-3 font-medium text-slate-900">{b.adresse}</th>
              <td className="px-4 py-3 text-right tabular-nums">{nombre(b.envoyes)}</td>
              <td className="px-4 py-3 text-right tabular-nums">{nombre(b.reponses)}</td>
              <td className="px-4 py-3 text-right tabular-nums">{nombre(b.rebonds)}</td>
              <td className="px-4 py-3 text-right tabular-nums">{nombre(b.plaintes)}</td>
              <td className="px-4 py-3 text-right tabular-nums">{nombre(b.refus)}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </Card>
  );
}

/** Motifs de blocage de la préparation (liste fermée côté serveur) ; un motif inconnu garde une phrase sans code technique. */
const MOTIF_PREPARATION: Record<string, string> = {
  reglage_non_applique: 'les réglages de la campagne n’ont pas encore été appliqués',
  cible_introuvable: 'la cible de la campagne est introuvable',
  cible_non_supportee: 'ce type de cible n’est pas pris en charge',
  population_non_ouverte: 'ce type de contacts n’est pas encore ouvert',
  filtre_origine_inactif: 'le filtre par réseau d’origine n’est pas actif',
  jours_non_applicables: 'les jours d’envoi choisis ne sont pas encore appliqués',
  objet_b_non_applicable: 'le test A/B de l’objet n’est pas encore appliqué',
  etapes_invalides: 'les étapes de la séquence ne sont pas valides',
  sequence_incoherente: 'la séquence de la campagne est incohérente',
  espace_non_emetteur: 'cet espace n’est pas encore autorisé à émettre',
  boites_introuvables: 'une boîte choisie est introuvable ou en pause',
  boites_plusieurs_domaines: 'les boîtes choisies sont sur plusieurs domaines',
  boites_domaine_non_prospection: 'le domaine des boîtes choisies n’est pas un domaine de prospection',
  boites_domaine_reserve: 'le domaine des boîtes choisies est réservé aux clients',
};

const ID_RAISON_BLOCAGE = 'raison-blocage';

/** B8-B : le message du serveur, tel quel (aucun recalcul ici), au-dessus de la préparation. */
function BandeauBlocage({ blocage }: { blocage: NonNullable<FicheCampagne['campagne']['blocage']> }) {
  return (
    <p id={ID_RAISON_BLOCAGE} data-testid="bandeau-blocage" role="status" className="mb-4 rounded-lg bg-rose-50 px-4 py-2 text-sm text-rose-900">
      <strong className="font-semibold">{estEnAttente(blocage.code) ? 'Retenue :' : 'Bloquée :'}</strong> {blocage.message}
    </p>
  );
}

/** Raisons déjà dites au-dessus qui arrêtent la préparation : la suite n'est alors pas promise. */
const RAISONS_SANS_SUITE = new Set(['reglage_non_applique', 'preparation_bloquee', 'segment_incomplet']);

/** Le public choisi a été supprimé : après le lancement, les personnes déjà prêtes continuent ; avant, la campagne ne se lance pas. */
function CibleSupprimee({ statut }: { statut: FicheCampagne['campagne']['statut'] }) {
  if (statut !== 'programmee' && statut !== 'en_cours' && statut !== 'en_pause') return null;
  return (
    <p data-testid="bandeau-preparation" role="status" className="mb-4 rounded-lg bg-amber-50 px-4 py-2 text-sm text-amber-900">
      {statut === 'programmee'
        ? 'Le public de cette campagne a été supprimé : elle ne peut pas être lancée. Arrêtez-la, puis créez-en une autre.'
        : 'Le public de cette campagne a été supprimé : plus personne n’est ajouté. Les personnes déjà prêtes reçoivent la suite normalement.'}
    </p>
  );
}

/** Préparation de la liste : où elle en est (programmée ou lancée), ou pourquoi elle est bloquée (programmée). */
function BandeauPreparation({ fiche }: { fiche: FicheCampagne }) {
  const p = fiche.preparation;
  const { statut } = fiche.campagne;
  if (p?.cible_supprimee === true) return <CibleSupprimee statut={statut} />;
  // En pause, la préparation n'avance pas : rien n'est annoncé.
  if (p === null || (statut !== 'programmee' && statut !== 'en_cours') || p.etat === 'terminee') return null;
  if (p.etat === 'bloquee') {
    if (statut !== 'programmee') return null;
    const motif = p.motif === null ? undefined : MOTIF_PREPARATION[p.motif];
    return (
      <p data-testid="bandeau-preparation" role="status" className="mb-4 rounded-lg bg-rose-50 px-4 py-2 text-sm text-rose-800">
        Préparation bloquée{motif !== undefined ? ` : ${motif}` : ''}. La campagne ne peut pas être lancée : arrêtez-la ou dupliquez-la.
      </p>
    );
  }
  if (statut === 'en_cours' && (p.inscrits === 0 || RAISONS_SANS_SUITE.has(fiche.campagne.blocage?.code ?? ''))) return null;
  return (
    <p data-testid="bandeau-preparation" role="status" className="mb-4 rounded-lg bg-amber-50 px-4 py-2 text-sm text-amber-900">
      {p.inscrits > 0
        ? `${nombre(p.inscrits)} ${p.inscrits > 1 ? 'personnes prêtes' : 'personne prête'}. Les suivantes seront ajoutées chaque jour, au rythme autorisé.`
        : `Préparation en cours : aucune personne prête pour le moment sur ${nombre(p.membres)}.`}
    </p>
  );
}

/** Personnes écartées à la préparation parce qu'elles ont déjà reçu le premier message. */
function BandeauDejaRecu({ fiche }: { fiche: FicheCampagne }) {
  const n = fiche.preparation?.deja_recu ?? 0;
  if (n === 0) return null;
  return (
    <p data-testid="bandeau-deja-recu" role="status" className="mb-4 rounded-lg bg-slate-50 px-4 py-2 text-sm text-slate-800">
      <strong className="font-semibold">Ont déjà reçu ce message :</strong> {nombre(n)} {n > 1 ? 'personnes, écartées' : 'personne, écartée'} de la préparation.
    </p>
  );
}

/** Personnes écartées à la préparation parce que leur adresse n'a jamais été vérifiée : combien, et que faire. */
function BandeauAVerifier({ fiche }: { fiche: FicheCampagne }) {
  const n = fiche.preparation?.adresse_a_verifier ?? 0;
  if (n === 0) return null;
  return (
    <p data-testid="bandeau-a-verifier" role="status" className="mb-4 rounded-lg bg-amber-50 px-4 py-2 text-sm text-amber-900">
      <strong className="font-semibold">Adresses à vérifier :</strong> {nombre(n)} {n > 1 ? 'personnes, écartées' : 'personne, écartée'} de la préparation. Rien ne leur est envoyé. Une fois les adresses vérifiées, dupliquez la campagne pour les reprendre.
    </p>
  );
}

/** Compteurs du repli sur l'adresse générale (sous-comptes de la préparation) : affichés dès qu'ils ne sont pas nuls. */
export function BandeauRepli({ fiche }: { fiche: FicheCampagne }) {
  const r = fiche.preparation?.repli;
  if (r === undefined || (r.retenus === 0 && r.ecartes_plafond === 0)) return null;
  return (
    <p data-testid="bandeau-repli" role="status" className="mb-4 rounded-lg bg-slate-50 px-4 py-2 text-sm text-slate-800">
      <strong className="font-semibold">Repli sur l’adresse générale :</strong> {nombre(r.retenus)} {r.retenus > 1 ? 'personnes retenues' : 'personne retenue'}
      {r.ecartes_plafond > 0 ? `, ${nombre(r.ecartes_plafond)} ${r.ecartes_plafond > 1 ? 'écartées' : 'écartée'} par le plafond du jour` : ''}.
    </p>
  );
}

export function CampagneSuiviPage() {
  const { campagneId } = useParams({ strict: false });
  const [onglet, setOnglet] = useState<Onglet>('progression');
  const requete = useCampagne(campagneId ?? '');
  const liens = useLiensCampagne(campagneId ?? '');
  if (requete.isPending) {
    return (
      <div role="status" aria-busy="true" aria-label="Chargement de la campagne" className="space-y-3">
        <Skeleton className="h-10 w-1/2" />
        <Skeleton className="h-24 w-full" />
        <Skeleton className="h-48 w-full" />
      </div>
    );
  }
  // Relecture perdue : la page reste, avec la fenêtre du geste et son message.
  if (requete.isError && (requete.data === undefined || !reponsePerdue(requete.error))) {
    return (
      <div>
        <PageHeader title="Suivi de la campagne" surTitre="Envoi" />
        <QueryErrorState error={requete.error} contexte="cette campagne" onRetry={() => void requete.refetch()} />
      </div>
    );
  }

  const fiche = requete.data;
  const c = fiche.campagne;
  const blocage = c.blocage ?? null;
  const onglets: Array<{ id: Onglet; label: string; count?: number }> = [
    { id: 'progression', label: 'Progression' },
    { id: 'destinataires', label: 'Destinataires', count: c.total },
    ...(fiche.ab !== null ? [{ id: 'ab' as const, label: 'Test A/B' }] : []),
    { id: 'message', label: 'Par message' },
    { id: 'boite', label: 'Par boîte' },
    { id: 'liens', label: 'Liens', ...(liens.data !== undefined && liens.data.total_retenus > 0 ? { count: liens.data.total_retenus } : {}) },
    { id: 'journal', label: 'Journal' },
  ];

  return (
    <div>
      <PageHeader
        title={c.nom}
        surTitre="Envoi"
        badge={<StatusPill tone={STATUT_TON[c.statut]} forme={STATUT_FORME[c.statut]} pulse={c.statut === 'en_cours'}>{STATUT_LIBELLE[c.statut]}</StatusPill>}
        subtitle={`${nombre(c.touches)} ${c.touches > 1 ? 'personnes touchées' : 'personne touchée'} sur ${nombre(c.total)} · ${messagesEnvoyes(c.envoyes)} ${c.envoyes > 1 ? 'envoyés' : 'envoyé'} · ${nombre(c.reponses)} ${c.reponses > 1 ? 'réponses' : 'réponse'}${fiche.fin_prevue_le !== null ? ` · fin prévue le ${jourEtMois(fiche.fin_prevue_le)}` : ''}`}
        actions={
          <GestesCampagne
            campagne={c}
            maintenant={fiche.maintenant}
            recuLe={requete.dataUpdatedAt}
            variante="entete"
            preparation={fiche.preparation}
            // B8-B / UI-CAMP : « Lancer » reste désactivé tant que le serveur dit « bloquée » ; sa raison est le bandeau.
            blocage={blocage !== null && !estEnAttente(blocage.code) ? { idRaison: ID_RAISON_BLOCAGE } : null}
            avant={
              c.statut === 'brouillon' ? (
                <Link
                  to="/envoi/campagnes/nouvelle"
                  search={{ brouillon: String(c.id) }}
                  className="inline-flex h-9 items-center justify-center rounded-lg bg-produit px-4 text-sm font-medium text-white shadow-produit hover:bg-produit-fonce max-md:h-11"
                >
                  Reprendre la création
                </Link>
              ) : null
            }
          />
        }
      />
      <p data-testid="domaine-et-public" className="mb-4 flex flex-wrap gap-x-6 gap-y-1 break-words text-sm text-slate-700">
        <span>Domaine : <strong className="font-semibold text-slate-900">{texteDomaine(c.domaine)}</strong></span>
        <span>Public : <strong className="font-semibold text-slate-900">{c.cible.libelle}</strong></span>
      </p>
      {c.statut === 'programmee' ? <AnnulerValidation campagneId={String(c.id)} maintenant={fiche.maintenant} recuLe={requete.dataUpdatedAt} /> : null}
      {requete.isError ? <RelecturePerdue onRetry={() => void requete.refetch()} /> : null}
      {c.envoi_ferme ? <BandeauEnvoiFerme /> : null}
      {c.frein ? (
        <p data-testid="bandeau-frein" role="status" className="mb-4 rounded-lg bg-amber-50 px-4 py-2 text-sm text-amber-900">
          {c.frein.message}
        </p>
      ) : null}
      {blocage !== null ? <BandeauBlocage blocage={blocage} /> : null}
      <BandeauPreparation fiche={fiche} />
      <BandeauDejaRecu fiche={fiche} />
      <BandeauAVerifier fiche={fiche} />
      <BandeauRepli fiche={fiche} />
      {onglet === 'liens' ? null : <BandeauLiens liens={liens.data} onVoir={() => setOnglet('liens')} />}
      <div className="mb-4 max-w-full overflow-x-auto">
        <Tabs items={onglets} value={onglet} onChange={setOnglet} />
      </div>
      {onglet === 'progression' ? <Progression fiche={fiche} /> : null}
      {onglet === 'destinataires' ? <TableauDestinataires fiche={fiche} /> : null}
      {onglet === 'ab' ? <TestAB fiche={fiche} /> : null}
      {onglet === 'message' ? <ParMessage fiche={fiche} /> : null}
      {onglet === 'boite' ? <ParBoite fiche={fiche} /> : null}
      {onglet === 'liens' ? <LiensRetenus campagneId={String(c.id)} requete={liens} /> : null}
      {onglet === 'journal' ? <JournalCampagne campagneId={String(c.id)} /> : null}
    </div>
  );
}
