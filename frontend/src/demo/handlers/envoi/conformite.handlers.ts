/**
 * Faux serveur de démonstration — conformité et réglages d'envoi (DM2-CNF).
 * Contrat : `backend/openapi/envoi/conformite.yaml`.
 *
 * Rien n'est supprimé (règle n° 2) : une désinscription AJOUTE une ligne au
 * registre. Aucun e-mail ne part : l'« alerte de test » ne crée qu'une
 * notification de la cloche. Données fictives (`.example`, `@example.test`).
 */
import { http, HttpResponse, type HttpHandler } from 'msw';
import type { components } from '@/features/envoi/api/conformite';
import type { components as commun } from '@/features/envoi/api/commun';
import { CHAMPS_NOMBRE, exigence, valeurPermise, verifierDurcissement } from '@/features/envoi/conformite/composants/regles';
import { LIBELLE_SOURCE, masquerAdresse } from '@/features/envoi/conformite/composants/format';
import { demoDb } from '../../base';
import { ilYa, maintenant } from '../../horloge';
import { api, delai, erreur, filtrerTexte, lireRecherche, paginer, repondreEtatForce } from '../../outils';

type S = components['schemas'];
type Opposition = commun['schemas']['Opposition'];

/** Lien de démonstration de la page publique (contact « Boulangerie des Tilleuls »). */
export const JETON_DEMO = 'demo-tilleuls';

interface Parametres {
  id: 'unique';
  identite: S['Identite'];
  alertes: { seconde_adresse: string | null; regroupement_minutes: number };
  regles: S['Regles'];
  absence: S['ModeAbsence'];
  crm: S['ConnexionCrm'];
  acces_demande: 'pose' | 'retire';
  acces_enregistre_le: string | null;
  ip_domaines: S['IpDomaines'];
}

const BLOC_ART_14 =
  'Vous recevez ce message car votre adresse professionnelle est publique. Données : nom, adresse, entreprise. Source : annuaires publics. Se désinscrire en un clic.';

function zone() {
  return demoDb.etendre('conformite', () => ({
    /** Jetons de simulation de l'import : rattachés à la démo, donc vidés par `reinitialiser()`. */
    jetons: [] as Array<{ jeton: string; contenu: string }>,
    alertes: [
      { id: 'al-1', type: 'boite_ralentie', titre: 'Boîte « prospection-a@ » ralentie', detail: 'Refus temporaires à 3 % depuis 09:30.', ce_qui_se_passe: 'Refus temporaires à 3 % depuis 09:30.', ce_que_le_systeme_a_fait: 'Volume divisé par 2.', que_faire: 'Rien si ça baisse ; sinon ouvrir la boîte.', niveau: 'attention', survenue_le: ilYa(0, 9, 30), lien: '/envoi/boites', close: false },
      { id: 'al-2', titre: 'DMARC : passer à « quarantaine »', detail: 'prospection-b.example est prêt.', ce_qui_se_passe: 'prospection-b.example est prêt pour la politique « quarantaine ».', ce_que_le_systeme_a_fait: 'Rappel posé au 15 janvier.', que_faire: 'Ouvrir le domaine.', niveau: 'nouveau', survenue_le: ilYa(1, 16, 10), lien: '/envoi/domaines', close: false },
      { id: 'al-3', type: 'test_matin', titre: 'Test du matin réussi', detail: '4 témoins sur 4 à 07:05.', ce_qui_se_passe: '4 témoins sur 4 à 07:05.', ce_que_le_systeme_a_fait: 'Rien.', que_faire: 'Rien.', niveau: 'fait', survenue_le: ilYa(0, 7, 5), lien: null, close: true },
      { id: 'al-4', type: 'reponse_interessee', titre: 'Réponse intéressée reçue', detail: 'Paul Morin a répondu.', ce_qui_se_passe: 'Paul Morin (Boulangerie des Tilleuls) a répondu avec intérêt.', ce_que_le_systeme_a_fait: 'Relances annulées pour cette personne.', que_faire: 'Lui répondre.', niveau: 'fait', survenue_le: ilYa(2, 11, 40), lien: '/envoi/reponses', close: true },
      { id: 'al-5', type: 'plainte', titre: 'Plainte signalée', detail: 'Une plainte sur la campagne « Organisateurs Rhône-Alpes ».', ce_qui_se_passe: 'Une personne a signalé un message comme indésirable.', ce_que_le_systeme_a_fait: 'Adresse inscrite au registre ; campagne surveillée.', que_faire: 'Rien : aucun message ne lui sera plus envoyé.', niveau: 'fait', survenue_le: ilYa(4, 10, 15), lien: '/envoi/desinscriptions', close: true },
    ] satisfies S['AlerteEnvoi'][],
    carnet: [
      { id: 'car-1', adresse: 'accueil@salon-vienne.example', prenom: null, nom: null, organisation: 'Salon des artisans de Vienne', etiquettes: ['salon-artisans-2026'], ajoute_le: ilYa(20, 10, 0) },
      { id: 'car-2', adresse: 'lea.fournier@federation-btp.example', prenom: 'Léa', nom: 'Fournier', organisation: 'Association du bâtiment d’exemple', etiquettes: ['fédérations'], ajoute_le: ilYa(14, 14, 30) },
      { id: 'car-3', adresse: 'redaction@courrier-rhone.example', prenom: null, nom: null, organisation: 'Le Courrier du Rhône', etiquettes: ['presse'], ajoute_le: ilYa(9, 9, 15) },
    ] satisfies S['EntreeCarnet'][],
    parametres: [
      {
        id: 'unique',
        identite: {
          raison_sociale: 'Rhône Prospection (société fictive)',
          forme: 'SAS',
          adresse_postale: '1 rue de l’Exemple, 69000 Lyon',
          signature: 'L’équipe Rhône Prospection',
          lien_desinscription: true,
          lien_rendez_vous: 'https://rdv.example/prospection-a',
          bloc_information: BLOC_ART_14,
        },
        alertes: { seconde_adresse: null, regroupement_minutes: 15 },
        regles: {
          pause_si_refus_pct: 2,
          pause_si_plaintes_pour_mille: 1,
          test_du_matin_bloquant: true,
          frein_reponses_par_jour: 15,
          pression_max_par_organisation_30j: 3,
          delai_recontact_jours: 90,
          delai_entreprise_jours: 90,
          heure_de: '09:00',
          heure_a: '17:30',
          jours_ouvres_seulement: true,
        },
        absence: { actif: false, du: null, au: null, retient: false },
        crm: {
          adaptateur: 'crm_pro',
          etat: 'vert',
          derniere_synchro_le: ilYa(0, 9, 12),
          contacts_vus: 0,
          ce_qui_passe: [
            'Les destinataires viennent de vos segments, étiquettes et listes du CRM Pro.',
            'Les désinscriptions et plaintes reviennent au CRM : un contact opposé n’y reçoit plus rien.',
            'Les réponses sont rattachées à la fiche du contact.',
          ],
          ce_qui_ne_passe_pas: [
            'Les mots de passe et les clés de vos boîtes ne quittent jamais Envoi.',
            'Aucun contact n’est supprimé : on marque « ne plus écrire ».',
          ],
        },
        acces_demande: 'pose',
        acces_enregistre_le: null,
        ip_domaines: {
          domaines: [
            { nom: 'prospection-a.example', flux: 'prospection', adaptateur: 'faux', ip: '192.0.2.10', blocage: null },
            { nom: 'prospection-b.example', flux: 'prospection', adaptateur: 'faux', ip: null, blocage: 'sans_ip' },
          ],
          ips: [{ ip: '192.0.2.10', flux: 'prospection', en_service: true, domaines: ['prospection-a.example'] }],
        },
      },
    ] satisfies Parametres[],
  }));
}

const parametres = () => demoDb.zone<Parametres>('conformite', 'parametres');
const lire = (): Parametres => {
  zone();
  return parametres().trouver('unique')!;
};
const ecrire = (patch: Partial<Parametres>): Parametres => {
  zone();
  return parametres().modifier('unique', patch)!;
};

function accesServeurs(): S['AccesServeurs'] {
  const le = lire().acces_enregistre_le;
  return { cle_posee: true, serveurs: [{ source: 'serveur-1', actif: true, acces: le === null ? 'aucun' : 'enregistre', enregistre_le: le }] };
}

type ChangementIp = { geste: string; domaine?: string; adaptateur?: 'faux' | 'kumo'; ip?: string; flux?: S['IpDomaines']['ips'][number]['flux'] };

/** EM-12, démo : le même changement que le serveur, sans ses refus. */
function changerIpDomaines(a: S['IpDomaines'], c: ChangementIp): S['IpDomaines'] {
  const domaines = a.domaines.map((d) => {
    if (d.nom !== c.domaine) return d;
    return c.geste === 'lien' ? { ...d, ip: c.ip ?? null, blocage: null } : { ...d, adaptateur: c.adaptateur ?? d.adaptateur };
  });
  const ips = c.geste === 'ip_ajoutee' ? [...a.ips, { ip: c.ip ?? '', flux: c.flux ?? 'prospection', en_service: true, domaines: [] }] : a.ips;
  return {
    domaines,
    ips: ips.map((i) => ({ ...i, en_service: i.en_service && !(c.geste === 'ip_retiree' && i.ip === c.ip), domaines: domaines.filter((d) => d.ip === i.ip).map((d) => d.nom) })),
  };
}

function domaineDe(adresse: string): string {
  return adresse.includes('@') ? adresse.split('@')[1]! : adresse;
}

function motif(o: Opposition): string {
  return o.motif;
}

/** « Puis-je écrire à… ? » : la réponse et TOUTES ses raisons. */
function puisJeEcrire(saisie: string): { adresse: string; reponse: 'oui' | 'non' | 'prudence'; raisons: string[] } {
  const adresse = saisie.trim().toLowerCase();
  const domaine = domaineDe(adresse);
  const raisons: string[] = [];
  const etat = { reponse: 'oui' as 'oui' | 'non' | 'prudence' };
  const non = (r: string) => {
    etat.reponse = 'non';
    raisons.push(r);
  };
  const prudence = (r: string) => {
    if (etat.reponse === 'oui') etat.reponse = 'prudence';
    raisons.push(r);
  };

  const registre = demoDb.opposition.tous();
  const contact = demoDb.contacts.tous().find((c) => c.email.toLowerCase() === adresse);
  const entreprise = contact ? demoDb.entreprises.trouver(contact.company_id) : undefined;
  for (const o of registre) {
    const v = o.valeur.toLowerCase();
    if (o.portee === 'adresse' && v === adresse) non(`Registre d’opposition : ${motif(o)}`);
    else if (o.portee === 'domaine' && v === domaine) non(`Domaine entier au registre : ${motif(o)}`);
    else if (o.portee === 'organisation' && entreprise && (v === entreprise.denomination.toLowerCase() || v === entreprise.siren.replace(/\s/g, ''))) {
      non(`Toute l’organisation « ${entreprise.denomination} » est au registre : ${motif(o)}`);
    }
  }
  if (contact?.ne_plus_ecrire === true && etat.reponse !== 'non') non('Marqué « ne plus écrire » dans le CRM.');
  if (!adresse.includes('@')) {
    const nb = registre.filter((o) => o.portee === 'adresse' && domaineDe(o.valeur) === domaine).length;
    if (nb > 0 && etat.reponse !== 'non') prudence(`${nb} adresse(s) de ce domaine sont déjà au registre.`);
  }
  const recus = demoDb.destinataires.tous().filter((d) => d.adresse.toLowerCase() === adresse);
  if (recus.some((d) => d.etat === 'rebond_dur')) non('Adresse refusée de façon définitive par la messagerie (adresse inexistante) : aucun message ne doit plus lui être envoyé.');
  if (recus.some((d) => d.etat === 'a_repondu') && etat.reponse !== 'non') prudence('Cette personne a répondu : écrivez-lui à la main, pas par campagne.');
  const sequences = recus.filter((d) => ['a_envoyer', 'envoye', 'remis'].includes(d.etat)).length;
  if (sequences > 0 && etat.reponse !== 'non') prudence('Déjà dans une campagne en cours : attendez la fin de la séquence.');

  if (etat.reponse === 'oui') raisons.push('Aucune opposition connue pour cette adresse.');
  if (etat.reponse === 'non') raisons.push('Aucun message ne part vers cette adresse.');
  return { adresse: saisie.trim(), reponse: etat.reponse, raisons };
}

function resumeRegistre() {
  const tous = demoDb.opposition.tous();
  const debutMois = new Date(maintenant());
  debutMois.setUTCDate(1);
  debutMois.setUTCHours(0, 0, 0, 0);
  const ceMois = tous.filter((o) => new Date(o.inscrite_le) >= debutMois);
  return {
    total: tous.length,
    ce_mois: ceMois.length,
    ce_mois_par_lien: ceMois.filter((o) => o.source === 'lien').length,
    domaines_entiers: tous.filter((o) => o.portee === 'domaine').length,
    organisations: tous.filter((o) => o.portee === 'organisation').length,
  };
}

function inscrire(portee: Opposition['portee'], valeur: string, motifTexte: string, source: Opposition['source']): Opposition {
  const numero = demoDb.opposition.compter() + 1;
  return demoDb.opposition.ajouter({
    id: `opp-${String(numero).padStart(3, '0')}`,
    portee,
    valeur,
    motif: motifTexte,
    inscrite_le: maintenant().toISOString(),
    source,
  });
}

function destinataireDuJeton(jeton: string) {
  if (jeton === JETON_DEMO) {
    return demoDb.destinataires.tous().find((d) => d.adresse.includes('boulangerie-tilleuls'));
  }
  return demoDb.destinataires.trouver(jeton);
}

function csv(): string {
  const lignes = [['portee', 'valeur', 'motif', 'source', 'inscrite_le']];
  for (const o of demoDb.opposition.tous()) lignes.push([o.portee, o.valeur, o.motif, LIBELLE_SOURCE[o.source], o.inscrite_le]);
  return lignes.map((l) => l.map((c) => `"${c.replaceAll('"', '""')}"`).join(';')).join('\n');
}

const REGEX_DOMAINE = /^[a-z0-9.-]+\.[a-z]{2,}$/;
const REGEX_ADRESSE = /^[^\s@]+@[a-z0-9.-]+\.[a-z]{2,}$/;
const ADRESSE_INVALIDE = 'Adresse e-mail invalide.';

/** Domaines de messagerie grand public : refusés en portée « domaine » (le serveur fait de même). */
const DOMAINES_GRAND_PUBLIC = ['gmail.com', 'googlemail.com', 'yahoo.com', 'yahoo.fr', 'hotmail.com', 'hotmail.fr', 'outlook.com', 'outlook.fr', 'orange.fr', 'wanadoo.fr', 'free.fr', 'sfr.fr', 'laposte.net'];

/** Un numéro français saisi, en forme internationale ; null s'il ne se lit pas (le serveur lit plus d'écritures). */
function numeroDemo(saisie: string): string | null {
  const c = saisie.replace(/[\s.()-]/g, '').replace(/^00/, '+');
  const m = /^(?:0|\+33)([1-9]\d{8})$/.exec(c);
  return m ? `+33${m[1]!}` : null;
}

/** Comme le serveur : 4 premiers signes et 2 derniers. */
const masquerNumero = (n: string) => `${n.slice(0, 4)}${'*'.repeat(n.length - 6)}${n.slice(-2)}`;
const NUMERO_ILLISIBLE = 'Numéro illisible. Exemple : 01 99 00 00 00.';

/** Fiches de la démo qui portent ce numéro : les entreprises, les contacts de la démo n'ont pas de téléphone. */
function apercuNumero(numero: string): S['ApercuNumero'] {
  const fiches = demoDb.entreprises.tous().filter((e) => numeroDemo(e.phone) === numero).length;
  return { fiches, partage: fiches > 0, entreprise: fiches > 0, autres_numeros: 0, autres_partages: 0 };
}

const REPONSE_SUCCES = () => HttpResponse.json({ ok: true, message: 'Enregistré.' });

export const handlers: HttpHandler[] = [
  http.get(api('/envoi/desinscriptions'), async ({ request }) => {
    await delai();
    const force = await repondreEtatForce(request, { data: [], meta: paginer([], request).meta });
    if (force) return force;
    return HttpResponse.json(paginer(filtrerTexte(demoDb.desinscriptions.tous(), lireRecherche(request), ['adresse']), request));
  }),

  http.get(api('/envoi/opposition'), async ({ request }) => {
    await delai();
    const force = await repondreEtatForce(request, {
      data: [],
      meta: paginer([], request).meta,
      resume: { total: 0, ce_mois: 0, ce_mois_par_lien: 0, domaines_entiers: 0, organisations: 0 },
    });
    if (force) return force;
    const liste = filtrerTexte(demoDb.opposition.tous(), lireRecherche(request), ['valeur', 'motif']).sort((a, b) => b.inscrite_le.localeCompare(a.inscrite_le));
    const { data, meta } = paginer(liste, request);
    return HttpResponse.json({ data, meta, resume: resumeRegistre() });
  }),

  http.post(api('/envoi/opposition'), async ({ request }) => {
    await delai();
    const corps = (await request.json()) as { portee?: Opposition['portee']; valeur?: string; motif?: string };
    let valeur = (corps.valeur ?? '').trim().toLowerCase();
    const motifTexte = (corps.motif ?? '').trim();
    if (valeur === '' || corps.portee === undefined) return erreur(422, 'validation', 'Indiquez une adresse, une organisation, un domaine ou un numéro.');
    if (motifTexte === '' || motifTexte.length > 500 || motifTexte.includes('@')) {
      return erreur(422, 'validation', 'Le motif compte 1 à 500 caractères et ne contient aucune adresse e-mail.');
    }
    if (corps.portee === 'domaine' && DOMAINES_GRAND_PUBLIC.some((d) => valeur === d || valeur.endsWith(`.${d}`))) {
      return erreur(422, 'validation', 'Domaine de messagerie grand public : l’inscrire bloquerait des personnes sans rapport. Inscrivez plutôt les adresses concernées.');
    }
    // Mêmes refus que le vrai serveur. SIREN : 9 chiffres seulement, ceux de la démo ont une clé volontairement fausse.
    if (corps.portee === 'adresse' && !REGEX_ADRESSE.test(valeur)) return erreur(422, 'validation', ADRESSE_INVALIDE);
    if (corps.portee === 'domaine') {
      valeur = valeur.replace(/\.+$/, '');
      if (!REGEX_DOMAINE.test(valeur)) return erreur(422, 'validation', 'Domaine invalide (exemple : societe.example.invalid).');
    }
    if (corps.portee === 'organisation') {
      valeur = valeur.replace(/\s/g, '');
      if (!/^\d{9}$/.test(valeur)) return erreur(422, 'validation', 'SIREN invalide (9 chiffres).');
    }
    if (corps.portee === 'telephone') {
      const numero = numeroDemo(valeur);
      if (numero === null) return erreur(422, 'validation', NUMERO_ILLISIBLE);
      valeur = masquerNumero(numero); // le numéro entier n'est jamais rendu
    }
    // Déjà inscrite (même portée, même valeur) : 200 et la ligne existante, aucun doublon (comme le serveur).
    const existante = demoDb.opposition.tous().find((o) => o.portee === corps.portee && o.valeur.toLowerCase() === valeur);
    if (existante) return HttpResponse.json(existante, { status: 200 });
    return HttpResponse.json(inscrire(corps.portee, valeur, motifTexte, 'manuel'), { status: 201 });
  }),

  // POST de lecture : rien n'est écrit, aucun nom n'est rendu.
  http.post(api('/envoi/opposition/apercu-numero'), async ({ request }) => {
    await delai();
    const corps = (await request.json().catch(() => ({}))) as { valeur?: unknown };
    const numero = typeof corps.valeur === 'string' ? numeroDemo(corps.valeur) : null;
    return numero === null ? erreur(422, 'validation', NUMERO_ILLISIBLE) : HttpResponse.json(apercuNumero(numero));
  }),

  http.post(api('/envoi/opposition/import'), async ({ request }) => {
    await delai();
    const corps = (await request.json().catch(() => ({}))) as { etape?: unknown; contenu?: unknown; jeton?: unknown };
    if ((corps.etape !== 'simulation' && corps.etape !== 'confirmation') || typeof corps.contenu !== 'string') {
      return erreur(422, 'validation', 'Indiquez l’étape et le texte du fichier.');
    }
    // Taille mesurée en octets UTF-8 (limite du serveur) ; lignes numérotées AVANT d'écarter les lignes vides.
    const octets = new TextEncoder().encode(corps.contenu).length;
    const lignes = corps.contenu.split(/\r?\n/).map((brut, i) => ({ brut, ligne: i + 1 })).filter((l) => l.brut.trim() !== '');
    if (octets > 1_048_576 || lignes.length > 5000) return erreur(422, 'validation', 'Fichier trop gros : 5 000 lignes et 1 Mo au plus.');
    const connus = new Set(demoDb.opposition.tous().map((o) => o.valeur.toLowerCase()));
    const refusees: S['ImportOppositionsReponse']['refusees'] = [];
    const nouvelles: Array<{ v: string; portee: Opposition['portee'] }> = [];
    let dejaPresentes = 0;
    for (const { brut, ligne } of lignes) {
      const v = brut.trim().toLowerCase();
      if (/^[=+\-@\t\r]/.test(brut) || /^[=+\-@]/.test(brut.trim())) refusees.push({ ligne, motif: 'caractère de tête refusé' });
      else if (DOMAINES_GRAND_PUBLIC.some((d) => v === d || v.endsWith(`@${d}`) || v.endsWith(`.${d}`))) refusees.push({ ligne, motif: 'domaine de messagerie grand public' });
      else if (connus.has(v) || nouvelles.some((n) => n.v === v)) dejaPresentes += 1;
      // Valeur invalide (ex. ligne d'en-tête « adresse ») : un domaine ou une adresse bien formés seulement.
      else if (!(v.includes('@') ? REGEX_ADRESSE : REGEX_DOMAINE).test(v)) refusees.push({ ligne, motif: 'valeur invalide' });
      // Une valeur sans « @ » est un domaine entier.
      else nouvelles.push({ v, portee: v.includes('@') ? 'adresse' : 'domaine' });
    }
    const reponse = { valides: nouvelles.length, deja_presentes: dejaPresentes, refusees };
    const jetons = zone().jetons;
    if (corps.etape === 'simulation') {
      const jeton = `demo-jeton-${crypto.randomUUID()}`;
      jetons.push({ jeton, contenu: corps.contenu });
      return HttpResponse.json({ etape: 'simulation', ...reponse, jeton } satisfies S['ImportOppositionsReponse']);
    }
    // Confirmation : jeton valide et consommé une seule fois, sinon 409.
    const jeton = typeof corps.jeton === 'string' ? corps.jeton : '';
    const rang = jetons.findIndex((j) => j.jeton === jeton && j.contenu === corps.contenu);
    if (rang < 0) return erreur(409, 'jeton_invalide', 'Relancez la simulation : le jeton est absent, périmé ou déjà utilisé.');
    jetons.splice(rang, 1);
    for (const n of nouvelles) inscrire(n.portee, n.v, 'import démo', 'manuel');
    return HttpResponse.json({ etape: 'confirmation', ...reponse, import_id: `imp-${demoDb.opposition.compter()}` } satisfies S['ImportOppositionsReponse']);
  }),

  http.get(api('/envoi/opposition/export'), async () => {
    await delai();
    return new HttpResponse(csv(), { headers: { 'Content-Type': 'text/csv; charset=utf-8' } });
  }),

  // POST de lecture : l'adresse est dans le corps JSON, jamais dans l'URL ; rien n'est écrit.
  http.post(api('/envoi/puis-je-ecrire'), async ({ request }) => {
    await delai();
    const corps = (await request.json().catch(() => ({}))) as { adresse?: unknown };
    const adresse = typeof corps.adresse === 'string' ? corps.adresse : '';
    if (adresse.trim() === '') return erreur(422, 'validation', 'Saisissez une adresse ou un domaine.');
    if (!REGEX_ADRESSE.test(adresse.trim().toLowerCase())) return erreur(422, 'validation', ADRESSE_INVALIDE);
    // Comme le serveur : seulement `peut` et un motif regroupé (jamais l'adresse ni le détail des raisons).
    const r = puisJeEcrire(adresse);
    if (r.reponse === 'oui') return HttpResponse.json({ peut: true, motif: null });
    const enOpposition = r.raisons.some((x) => x.startsWith('Registre d’opposition') || x.includes('au registre') || x.includes('ne plus écrire'));
    return HttpResponse.json({ peut: false, motif: enOpposition ? 'opposition' : 'conditions_envoi' });
  }),

  http.get(api('/envoi/alertes'), async ({ request }) => {
    await delai();
    const force = await repondreEtatForce(request, { data: [] });
    if (force) return force;
    zone();
    return HttpResponse.json({ data: demoDb.zone<S['AlerteEnvoi']>('conformite', 'alertes').tous() });
  }),

  http.post(api('/envoi/alertes/:id/regler'), async ({ params }) => {
    await delai();
    zone();
    const alerte = demoDb.zone<S['AlerteEnvoi']>('conformite', 'alertes').modifier(String(params['id']), { close: true, niveau: 'fait' });
    return alerte ? HttpResponse.json(alerte) : erreur(404, 'non_trouve', 'Cette alerte n’existe pas.');
  }),

  http.get(api('/envoi/reglages/alertes'), async ({ request }) => {
    await delai();
    const force = await repondreEtatForce(request, { data: [], seconde_adresse: null, regroupement_minutes: 15 });
    if (force) return force;
    const p = lire();
    return HttpResponse.json({ data: demoDb.reglesAlerte.tous(), ...p.alertes });
  }),

  http.put(api('/envoi/reglages/alertes'), async ({ request }) => {
    await delai();
    const corps = (await request.json()) as S['ReglagesAlertes'];
    for (const r of corps.data) {
      const canaux = r.canaux.filter((c) => c === 'console' || c === 'email');
      demoDb.reglesAlerte.modifier(r.id, { canaux, actif: r.actif });
    }
    ecrire({ alertes: { seconde_adresse: corps.seconde_adresse, regroupement_minutes: corps.regroupement_minutes } });
    return HttpResponse.json({ data: demoDb.reglesAlerte.tous(), ...lire().alertes });
  }),

  http.post(api('/envoi/reglages/alertes/test'), async () => {
    await delai();
    const numero = demoDb.notifications.compter() + 1;
    const lien = '/envoi/alertes';
    demoDb.notifications.ajouter({
      id: `notif-test-${numero}`,
      type: 'alerte_test',
      title: 'Alerte de test',
      body: 'Ceci est un essai : aucune action n’est nécessaire.',
      action_url: lien,
      lien,
      produit: 'envoi',
      niveau: 'nouveau',
      read_at: null,
      created_at: maintenant().toISOString(),
    });
    return HttpResponse.json({ ok: true, message: 'Alerte de test envoyée dans la cloche (et par e-mail en production).' });
  }),

  http.get(api('/envoi/reglages/apercu'), async ({ request }) => {
    await delai();
    const force = await repondreEtatForce(request, { regles_actives: 0, canaux: ['console', 'email'], oppositions: 0, absence: { actif: false, du: null, au: null }, boucles_de_retour: [] });
    if (force) return force;
    const p = lire();
    return HttpResponse.json({
      regles_actives: demoDb.reglesAlerte.filtrer((r) => r.actif).length,
      canaux: ['console', 'email'],
      oppositions: demoDb.opposition.compter(),
      absence: p.absence,
      boucles_de_retour: [
        { nom: 'Signal Spam', etat: 'fait', detail: 'Inscrit' },
        { nom: 'Messagerie pro C', etat: 'a_faire', detail: 'À faire au premier envoi' },
        { nom: 'Messagerie grand public A', etat: 'a_faire', detail: 'À faire au premier envoi' },
      ],
    } satisfies S['ApercuReglages']);
  }),

  http.put(api('/envoi/reglages/absence'), async ({ request }) => {
    await delai();
    const corps = (await request.json()) as S['ModeAbsence'];
    if (corps.actif && (corps.du === null || corps.au === null || corps.du > corps.au)) {
      return erreur(422, 'validation', 'Indiquez un début et une fin, la fin après le début.');
    }
    // Comme le serveur : une absence qui retient déjà n'est pas repoussée ; sinon elle attend son jour (Paris).
    const aujourdhui = new Intl.DateTimeFormat('en-CA', { timeZone: 'Europe/Paris' }).format(new Date());
    const retient = corps.actif && (lire().absence.retient === true || corps.du === null || corps.du <= aujourdhui);
    return HttpResponse.json(ecrire({ absence: { ...corps, retient } }).absence);
  }),

  http.get(api('/envoi/reglages/regles'), async ({ request }) => {
    await delai();
    const force = await repondreEtatForce(request, lire().regles);
    if (force && new URL(request.url).searchParams.get('demo-etat') !== 'vide') return force;
    return HttpResponse.json(lire().regles);
  }),

  http.put(api('/envoi/reglages/regles'), async ({ request }) => {
    await delai();
    const corps = (await request.json()) as S['Regles'];
    const nonValides = CHAMPS_NOMBRE.filter((c) => !valeurPermise(c, corps[c]));
    if (nonValides.length > 0) {
      return erreur(422, 'validation', `Seuil invalide : ${nonValides.map((c) => `${c} (${exigence(c)})`).join(', ')}.`);
    }
    const refus = verifierDurcissement(lire().regles, corps);
    if (refus.length > 0) {
      return HttpResponse.json({ error: 'assouplissement_refuse', message: `Vous ne pouvez que durcir les règles. ${refus.join(' ')}`, details: { raisons: refus } }, { status: 422 });
    }
    return HttpResponse.json(ecrire({ regles: { ...lire().regles, ...corps } }).regles);
  }),

  http.put(api('/envoi/reglages/delais'), async ({ request }) => {
    await delai();
    const corps = (await request.json()) as { delai_entreprise_jours: number; delai_personne_jours: number };
    const justes = [corps.delai_entreprise_jours, corps.delai_personne_jours].every((n) => Number.isInteger(n) && n >= 0 && n <= 365);
    if (!justes) return erreur(422, 'validation', 'Chaque délai est un nombre entier de 0 à 365 jours.');
    return HttpResponse.json(ecrire({ regles: { ...lire().regles, delai_entreprise_jours: corps.delai_entreprise_jours, delai_recontact_jours: corps.delai_personne_jours } }).regles);
  }),

  http.get(api('/envoi/reglages'), async () => {
    await delai();
    const r = lire().regles;
    return HttpResponse.json({
      plafond_jour: demoDb.boites.tous().reduce((n, b) => n + b.quota_jour, 0) || 1,
      jours: ['lun', 'mar', 'mer', 'jeu', 'ven'],
      heures: { de: r.heure_de, a: r.heure_a },
      fuseau: 'Europe/Paris',
      pause_si_refus_pct: r.pause_si_refus_pct,
    } satisfies S['Reglages']);
  }),

  http.get(api('/envoi/reglages/identite'), async ({ request }) => {
    await delai();
    const force = await repondreEtatForce(request, lire().identite);
    if (force && new URL(request.url).searchParams.get('demo-etat') !== 'vide') return force;
    return HttpResponse.json(lire().identite);
  }),

  http.put(api('/envoi/reglages/identite'), async ({ request }) => {
    await delai();
    const corps = (await request.json()) as S['Identite'];
    if (corps.adresse_postale.trim() === '' || corps.raison_sociale.trim() === '') {
      return erreur(422, 'validation', 'La raison sociale et l’adresse postale sont obligatoires (elles figurent sous chaque message).');
    }
    const identite: S['Identite'] = { ...corps, forme: 'SAS', lien_desinscription: true };
    return HttpResponse.json(ecrire({ identite }).identite);
  }),

  http.get(api('/envoi/reglages/connexion-crm'), async ({ request }) => {
    await delai();
    const force = await repondreEtatForce(request, lire().crm);
    if (force && new URL(request.url).searchParams.get('demo-etat') !== 'vide') return force;
    return HttpResponse.json({ ...lire().crm, contacts_vus: demoDb.contacts.compter() });
  }),

  http.post(api('/envoi/reglages/connexion-crm/tester'), async () => {
    await delai();
    return HttpResponse.json({ ...ecrire({ crm: { ...lire().crm, etat: 'vert' } }).crm, contacts_vus: demoDb.contacts.compter() });
  }),

  // EM-13 : en démo, seul le code « 123456 » est accepté ; ce qui est saisi n'est ni gardé ni rendu.
  http.get(api('/envoi/reglages/serveur-acces'), async () => {
    await delai();
    return HttpResponse.json(accesServeurs());
  }),

  http.post(api('/envoi/reglages/serveur-acces/code'), async ({ request }) => {
    await delai();
    const corps = (await request.json()) as { geste: 'pose' | 'retire' };
    ecrire({ acces_demande: corps.geste });
    return HttpResponse.json({ demande_id: crypto.randomUUID(), expire_le: new Date(maintenant().getTime() + 10 * 60_000).toISOString() }, { status: 202 });
  }),

  http.post(api('/envoi/reglages/serveur-acces/:id/confirmer'), async ({ request }) => {
    await delai();
    const { code } = (await request.json()) as { code?: unknown };
    if (code !== '123456') return erreur(409, 'code_invalide', 'Code invalide, expiré, déjà utilisé ou trop d’essais : demandez un nouveau code.');
    ecrire({ acces_enregistre_le: lire().acces_demande === 'pose' ? maintenant().toISOString() : null });
    return HttpResponse.json(accesServeurs());
  }),

  // EM-12 : mêmes deux temps, même code de démonstration « 123456 ».
  http.get(api('/envoi/reglages/ip-domaines'), async () => {
    await delai();
    return HttpResponse.json(lire().ip_domaines);
  }),

  http.post(api('/envoi/reglages/ip-domaines/code'), async () => {
    await delai();
    return HttpResponse.json({ demande_id: crypto.randomUUID(), expire_le: new Date(maintenant().getTime() + 10 * 60_000).toISOString() }, { status: 202 });
  }),

  http.post(api('/envoi/reglages/ip-domaines/:id/confirmer'), async ({ request }) => {
    await delai();
    const { code, ...changement } = (await request.json()) as ChangementIp & { code?: unknown };
    if (code !== '123456') return erreur(409, 'code_invalide', 'Code invalide, expiré, déjà utilisé ou trop d’essais : demandez un nouveau code.');
    return HttpResponse.json(ecrire({ ip_domaines: changerIpDomaines(lire().ip_domaines, changement) }).ip_domaines);
  }),

  http.get(api('/envoi/carnet'), async ({ request }) => {
    await delai();
    const force = await repondreEtatForce(request, { data: [], meta: paginer([], request).meta });
    if (force) return force;
    zone();
    const liste = filtrerTexte(demoDb.zone<S['EntreeCarnet']>('conformite', 'carnet').tous(), lireRecherche(request), ['adresse', 'nom', 'organisation']);
    return HttpResponse.json(paginer(liste, request));
  }),

  http.post(api('/envoi/carnet'), async ({ request }) => {
    await delai();
    zone();
    const corps = (await request.json()) as { adresse?: string; prenom?: string; nom?: string; organisation?: string };
    const adresse = (corps.adresse ?? '').trim().toLowerCase();
    if (!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(adresse)) return erreur(422, 'validation', 'Cette adresse e-mail n’est pas valable.');
    const carnet = demoDb.zone<S['EntreeCarnet']>('conformite', 'carnet');
    if (carnet.tous().some((e) => e.adresse === adresse)) return erreur(409, 'doublon', 'Cette adresse est déjà dans le carnet.');
    const entree = carnet.ajouter({
      id: `car-${carnet.compter() + 1}`,
      adresse,
      prenom: corps.prenom?.trim() || null,
      nom: corps.nom?.trim() || null,
      organisation: corps.organisation?.trim() || null,
      etiquettes: [],
      ajoute_le: maintenant().toISOString(),
    });
    return HttpResponse.json(entree, { status: 201 });
  }),

  http.get('*/desinscription/:jeton', async ({ params, request }) => {
    await delai();
    const force = await repondreEtatForce(request, null);
    if (force && new URL(request.url).searchParams.get('demo-etat') !== 'vide') return force;
    const dest = destinataireDuJeton(String(params['jeton']));
    if (!dest) return erreur(404, 'non_trouve', 'Ce lien n’est plus valable.');
    const deja = demoDb.opposition
      .tous()
      .some(
        (o) =>
          (o.portee === 'adresse' && o.valeur.toLowerCase() === dest.adresse.toLowerCase()) ||
          (o.portee === 'organisation' && dest.organisation !== null && o.valeur.toLowerCase() === dest.organisation.toLowerCase()),
      );
    return HttpResponse.json({
      adresse_masquee: masquerAdresse(dest.adresse),
      expediteur: 'Rhône Prospection',
      deja_desinscrit: deja,
      organisation: dest.organisation,
      pourquoi_ce_message: BLOC_ART_14,
    });
  }),

  http.post('*/desinscription/:jeton', async ({ params, request }) => {
    await delai();
    const dest = destinataireDuJeton(String(params['jeton']));
    if (!dest) return erreur(404, 'non_trouve', 'Ce lien n’est plus valable.');
    const corps = (await request.json().catch(() => ({}))) as { toute_l_organisation?: boolean };
    const toute = corps.toute_l_organisation === true && dest.organisation !== null;
    if (toute) inscrire('organisation', dest.organisation!, 'Lien de désinscription (toute l’organisation)', 'lien');
    else inscrire('adresse', dest.adresse, 'Lien de désinscription', 'lien');
    // « Toute l'organisation » : tous ses destinataires passent à désinscrit, pas seulement celui du lien.
    const concernes = toute ? demoDb.destinataires.tous().filter((d) => d.organisation === dest.organisation) : [dest];
    for (const d of concernes) demoDb.destinataires.modifier(d.id, { etat: 'desinscrit' });
    return REPONSE_SUCCES();
  }),
];
