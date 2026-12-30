import { isAxiosError } from 'axios';
/** Libellés, tons et mise en forme communs aux écrans des réponses (Envoi). */
import type { components } from '@/features/envoi/api/commun';
import type { components as reponses } from '@/features/envoi/api/reponses';
import type { StatusTone } from '@/components/ui';

export type Reponse = components['schemas']['ReponseResume'];
export type Classement = components['schemas']['ClassementReponse'];
export type ExtensionStop = components['schemas']['ExtensionStop'];

export const CLASSEMENTS: Record<Classement, { libelle: string; ton: StatusTone }> = {
  interesse: { libelle: 'Intéressé', ton: 'success' },
  pas_maintenant: { libelle: 'Plus tard', ton: 'pending' },
  question: { libelle: 'Question', ton: 'info' },
  refus: { libelle: 'Pas intéressé', ton: 'neutral' },
  stop: { libelle: 'STOP', ton: 'danger' },
  absence: { libelle: 'Absent', ton: 'warning' },
  a_rattacher: { libelle: 'Non classée', ton: 'pending' },
};

/** Ce que fait « Appliquer la suggestion », par classement (phrase affichée avant le geste). */
export const EFFET_SUGGESTION: Record<Classement, string> = {
  interesse: 'Créer une tâche dans le CRM, poser l’étape « répondu » et arrêter la séquence.',
  question: 'Créer une tâche « répondre » dans le CRM, poser l’étape « répondu » et arrêter la séquence.',
  pas_maintenant: 'Créer une tâche pour recontacter plus tard, poser l’étape « répondu » et arrêter la séquence.',
  refus: 'Poser l’étape « répondu » et arrêter la séquence. Aucune tâche.',
  absence: 'Poser l’étape « répondu » et reprendre la séquence au retour de la personne.',
  stop: 'Mettre la personne à l’écart des envois (ses données sont conservées).',
  a_rattacher: 'Aucune suggestion : choisissez le classement vous-même.',
};

export const ECHEC_CLASSEMENT = 'Le classement n’a pas pu être enregistré. Rien n’est perdu : réessayez dans un instant.';
export const CLASSEMENT_HORS_LIGNE = 'Vous êtes hors ligne : rien n’est parti et le classement n’a pas changé. Recommencez au retour de la connexion.';
/** Répondre, rattacher, créer une fiche sans réseau. */
export const GESTE_HORS_LIGNE = 'Vous êtes hors ligne : rien n’est parti et rien ne partira seul. Recommencez au retour de la connexion.';
export const REPONSE_PARTIE = 'Rien n’a été classé : cette réponse n’est plus dans la liste. Regardez où elle en est avant de recommencer.';
export const FICHE_ABSENTE = 'Rien n’a été classé : la fiche de cette réponse n’est pas affichée. Attendez qu’elle s’affiche, ou réessayez.';
/** Touche S alors que la liste n'est pas affichée : personne à l'écran, donc personne à mettre à l'écart. */
export const STOP_SANS_LISTE = 'Aucun STOP n’est enregistré : la liste n’était pas affichée. Choisissez la réponse, puis recommencez.';
export const PERDU_CLASSEMENT = 'Regardez si la réponse est encore à traiter avant de recommencer.';
export const PERDU_ENVOI = 'Regardez les échanges de cette réponse avant de recommencer : votre réponse pourrait partir deux fois.';
/** Les règles d'envoi qui valent aussi pour une réponse écrite à la main (celles de la passerelle). */
export const REGLE_REPONSE = 'Part entre 8 h et 19 h, heure de Paris, et compte dans les messages du jour de la boîte.';
export const ENVOI_NON_VERIFIE = 'Rien n’est parti : nous n’avons pas pu vérifier où en est cette réponse. Réessayez dans un instant.';
export const STOP_EN_COURS = 'Rien n’est parti : un STOP est en cours pour cette personne.';
export const TEXTE_CHANGE = 'Rien n’est parti : votre texte a changé pendant la vérification. Relisez-le, puis envoyez-le de nouveau.';
export const PREMIER_INCERTAIN = 'Un envoi précédent est peut-être parti : regardez les échanges de cette réponse.';
export const FICHE_RELIEE = 'Fiche reliée, et votre confirmation est enregistrée à votre nom. Vous pouvez renvoyer votre réponse.';
export const REPONSE_CHANGEE = 'Cette réponse a changé entre-temps : vérifiez-la, puis renvoyez-la. Si l’envoi est encore refusé, reliez-la à une fiche.';
export const PLUS_D_ENVOI = 'Cette personne est à l’écart des envois : on ne lui écrit plus.';
export const EXTENSION_NON_CONFIRMEE = 'Le STOP est enregistré, mais son extension à toute l’organisation n’est pas confirmée. Redemandez-la depuis « Réponses traitées » : la demander deux fois est sans risque.';
export const TEXTE_GARDE = 'Votre texte est gardé avec cette réponse tant que vous ne rechargez pas la page.';
export const ECHEC_STOP = 'Le STOP n’a pas été enregistré : cette personne n’est pas encore à l’écart. Réessayez.';
export const STOP_A_REDEMANDER = 'Confirmez de nouveau le STOP : le demander deux fois est sans risque.';

/** STOP étendu à toute l'organisation : ce que le serveur a vraiment enregistré. */
export const EXTENSION: Record<NonNullable<reponses['schemas']['ResumeCrm']['extension_organisation']>, string> = {
  enregistree: 'L’entreprise n’est plus à démarcher : les campagnes ne lui écriront plus.',
  entreprise_inconnue: 'Le STOP de la personne est enregistré, mais l’extension à toute l’organisation n’a pas pu être enregistrée : aucune entreprise certaine n’est liée à cette réponse.',
  sans_siren: 'Le STOP de la personne est enregistré, mais l’extension à toute l’organisation n’a pas pu être enregistrée : cette entreprise n’a pas de SIREN dans le CRM.',
};

export const ECHEC_EXTENSION = 'L’extension à toute l’organisation n’a pas été enregistrée ; le STOP de la personne reste enregistré. Réessayez.';
export const EXTENSION_A_REDEMANDER = 'Redemandez l’extension : la demander deux fois est sans risque.';

/** Avant le geste : l'entreprise est-elle déjà exclue, et sinon peut-on l'exclure ? */
export function etatEntreprise({ etat, exclue }: Pick<ExtensionStop, 'etat' | 'exclue'>): string {
  if (etat === 'inconnu') return 'État de l’entreprise inconnu : il n’a pas pu être lu. Rechargez la page.';
  if (etat === 'enregistree') return 'Entreprise déjà exclue : les campagnes ne lui écrivent plus.';
  if (etat === 'entreprise_inconnue') return 'Extension à toute l’organisation impossible : aucune entreprise certaine n’est liée à cette réponse.';
  if (etat === 'sans_siren') return 'Extension à toute l’organisation impossible : cette entreprise n’a pas de SIREN dans le CRM.';
  return exclue ? 'Entreprise exclue pour le moment, mais cette exclusion peut prendre fin.' : 'Entreprise pas encore exclue : les campagnes peuvent écrire à ses autres adresses.';
}

/** L'état réel d'un message envoyé, tel que le serveur l'a établi. `parti` : la ligne peut s'appeler « Envoyé ». */
export const ETATS_ENVOI: Record<NonNullable<reponses['schemas']['MessageFil']['etat']>, { parti: boolean; libelle: string }> = {
  parti: { parti: true, libelle: 'Parti, remise non confirmée' },
  livre: { parti: true, libelle: 'Remis' },
  non_remis: { parti: true, libelle: 'Non remis : la messagerie de la personne l’a refusé' },
  a_verifier: { parti: false, libelle: 'Départ non confirmé : nous ne savons pas s’il est parti' },
  en_attente: { parti: false, libelle: 'En attente : pas encore parti' },
  non_parti: { parti: false, libelle: 'Pas parti' },
};
export const FIL_INCOMPLET = 'Des messages déjà envoyés n’ont pas pu être lus : ces échanges sont incomplets.';

/** Les classements qui créent une tâche dans le CRM. */
export const CLASSEMENTS_AVEC_TACHE: readonly Classement[] = ['interesse', 'question', 'pas_maintenant'];

export function nomComplet(r: Pick<Reponse, 'prenom' | 'nom' | 'de'>): string {
  const nom = [r.prenom, r.nom].filter((x): x is string => typeof x === 'string' && x !== '').join(' ');
  return nom === '' ? r.de : nom;
}

export function initiales(r: Pick<Reponse, 'prenom' | 'nom' | 'de'>): string {
  const lettres = [r.prenom, r.nom].filter((x): x is string => typeof x === 'string' && x !== '').map((x) => x.charAt(0));
  return (lettres.length > 0 ? lettres.join('') : r.de.charAt(0)).toUpperCase();
}

const FORMAT_DATE = new Intl.DateTimeFormat('fr-FR', {
  day: 'numeric',
  month: 'short',
  hour: '2-digit',
  minute: '2-digit',
  timeZone: 'Europe/Paris',
});

export function formaterDate(iso: string): string {
  return FORMAT_DATE.format(new Date(iso)).replace(',', '');
}

/** Un texte dont la personne est passée en STOP. `en_route` : il était en cours d'envoi, son sort n'est pas encore connu ; `inconnu` : un essai est peut-être parti. */
export type SortDuTexte = 'efface' | 'arrete' | 'en_route' | 'parti' | 'inconnu';
const SORTS: Record<SortDuTexte, (nom: string) => string> = {
  efface: (nom) => `${nom} : votre texte a été effacé, car un STOP est enregistré pour cette personne. On ne lui écrit plus.`,
  arrete: (nom) => `Envoi à ${nom} arrêté avant de partir : un STOP est enregistré pour cette personne. Votre texte a été effacé.`,
  en_route: (nom) => `${nom} : un STOP est enregistré, mais votre texte était déjà en cours d’envoi. Nous attendons de savoir s’il est parti.`,
  parti: (nom) => `${nom} : votre texte est parti juste avant l’enregistrement du STOP. On ne lui écrit plus.`,
  inconnu: (nom) => `${nom} : un STOP est enregistré, mais nous ne savons pas si votre texte est parti avant. Regardez les échanges de cette réponse.`,
};
export const phraseEfface = (r: Pick<Reponse, 'prenom' | 'nom' | 'de'>, sort: SortDuTexte) => SORTS[sort](nomComplet(r));

/** D11 : gestes réservés par le serveur (`workspaces.manage`). Le refus se dit avant le geste, jamais « réessayez ». */
export const SANS_DROIT = 'Réservé au propriétaire de l’espace : vous pouvez lire, pas agir.';
export const STOP_SANS_DROIT = 'Vous n’avez pas le droit d’enregistrer un STOP. Prévenez tout de suite le propriétaire de l’espace, en lui donnant l’adresse de la personne : tant qu’il ne l’a pas enregistré, elle peut encore recevoir nos messages.';
export const EXTENSION_SANS_DROIT = 'Vous n’avez pas le droit d’étendre un STOP à toute l’organisation. Prévenez tout de suite le propriétaire de l’espace ; le STOP de la personne, lui, est enregistré.';

/** Refus (403) qui ne sont pas un manque de droit : chacun garde sa propre raison. */
const REFUS_CONNUS: Readonly<Record<string, string>> = {
  produit_suspendu: 'Le produit Envoi est suspendu pour cet espace. Contactez l’administrateur de votre espace.',
  produit_resilie: 'Le produit Envoi est résilié pour cet espace. Contactez l’administrateur de votre espace.',
  two_factor_required: 'La double authentification est demandée : saisissez votre code, puis recommencez.',
  first_login_required: 'La double authentification n’est pas encore en place : terminez-la, puis recommencez.',
};

export function refusConnu(e: unknown): string | null {
  if (!isAxiosError<{ error?: string }>(e) || e.response?.status !== 403) return null;
  return REFUS_CONNUS[e.response.data?.error ?? ''] ?? null;
}

/** La consigne d'un STOP (ou de son extension) refusé par le serveur. */
export function stopRefuse(e: unknown, extension: boolean): string {
  const raison = refusConnu(e);
  if (raison === null) return extension ? EXTENSION_SANS_DROIT : STOP_SANS_DROIT;
  return `${raison} ${extension ? 'L’extension à toute l’organisation n’est pas enregistrée.' : 'Le STOP n’est pas enregistré : cette personne peut encore recevoir nos messages.'}`;
}
