/**
 * CONSIGNES LISIBLES (29/12/2026) : la règle est écrite dans
 * `src/styles/index.css`, à côté de `titre-section`. Cet essai la tient sur les
 * écrans déjà traités ; un écran traité plus tard s'ajoute à `TRAITES`.
 */
import { describe, it, expect } from 'vitest';
import { readdirSync, readFileSync, statSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const SRC = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../src');

/** Dossiers ou fichiers déjà passés à la règle. */
const TRAITES = [
  'components/ui',
  'features/envoi',
  'features/companies',
  'features/crm-console',
  'features/collecte',
  'features/auth',
  'features/media',
  'components/ui/FormField.tsx',
  'components/ui/AvisCoordonnees.tsx',
  'features/auth/ConsignePerte.tsx',
  'features/envoi/campagnes/composants/CaseDejaRecus.tsx',
  'features/envoi/infrastructure/composants/Formulaire.tsx',
  'features/settings',
  'features/envoi/reglages',
  'features/users',
  'features/tags',
  'features/reglages',
  'features/rgpd/AiActRegisterPage.tsx',
  'features/rgpd/RgpdRequestsPage.tsx',
  'features/rgpd/EffacementsDemandesPage.tsx',
  'features/rgpd/DossierRemis.tsx',
  'features/rgpd/FichesAVerifier.tsx',
  'features/rgpd/NumeroSurFiches.tsx',
  'features/rgpd/ResultatControle.tsx',
  'features/companies/components/FormulaireEntreprise.tsx',
  'features/companies/components/ChoixEtiquette.tsx',
  'features/companies/components/RelationCard.tsx',
  'features/contacts/ajout-rapide',
  'features/contacts/import',
  'features/media/FormulaireContactPresse.tsx',
  'features/media/JournalistDetailPage.tsx',
  'features/audiences/AudienceBuilderPage.tsx',
  'features/audiences/ReglageDestinatairesChamps.tsx',
  'features/audiences/apporteurs',
  'features/envoi/creation',
  'features/envoi/campagnes/NouvelleCampagnePage.tsx',
  'features/collectes/CollecteAssistantPage.tsx',
  'features/collectes/CollecteNouvellePage.tsx',
  'features/collecte/LancerCollecte.tsx',
];

/**
 * Mentions courtes qui ressemblent à une consigne sans en être une : elles restent à 12 px.
 * Chacune se reconnaît à son TEXTE, jamais à ses seules classes : une suite de classes
 * excuserait aussi la prochaine consigne écrite avec les mêmes.
 */
const MENTIONS_COURTES = [
  '{a.lieu} · {a.ip}', // appareil : lieu et dates
  '{travail.traitees.toLocaleString', // import : lignes traitées
  '{a.par} · {dateRelative(a.le', // qui, quand
  '>Adresse inconnue · {formaterDate',
  '>Même fil, même boîte</p>',
  '{e.statut} · {new Date(e.le)',
  'dateFr(c.le, true)', // date d'une connexion
  'Double authentification : {', // état du compte : double authentification, dernière connexion
  '{RESERVE_AU_PROPRIETAIRE}</span>',
  '{new Date(r.export_expires_at) >', // validité d'un lien
  'Contrôle du {dateHeure',
  '>Public</p>',
  '>par jour, toutes boîtes</span>',
  '>Objet · version A</p>',
  '<p className="text-xs text-slate-600">{titre}</p>', // surtitre d'un récapitulatif
  // Dates, compteurs, états et données d'une fiche (29/12, dossiers ajoutés).
  '>Aujourd’hui</p>',
  '>Aucun envoi</p>',
  '>Total : 100 %</p>',
  'Depuis : {dateRelative(g.retenu_depuis',
  '>À lancer</span>',
  '>Progression</span>',
  '{messagesEnvoyes(c.envoyes)}',
  '{d.organisation}</span>',
  "'Adresse changée depuis'",
  '{reponse.adresse}</p>',
  'Aujourd’hui : {nombre(',
  '{d.boites} boîte',
  'Expire le {dateCourte',
  'Vérifié le {dateHeure',
  'bg-sky-600" />Envoyés</span>', // légende d'un graphique
  '>{etat}</span>',
  'De : {rendu.de}',
  '{PREUVE_MAX}</p>',
  'md:hidden">{libelle}</span>',
  '{pretes} boîtes prêtes',
  'DMARC : {d.dmarc',
  '{MOTIF_MAX}</p>',
  '{[r.organisation, r.de]',
  '« {r.extrait} »',
  '{formaterDate(r.recue_le)}</span>',
  '{[reponse.organisation, reponse.de]',
  'Campagne : {reponse.campagne_nom}',
  'justify-between gap-x-3 text-xs',
  '{ETATS_ENVOI[m.etat].libelle}',
  '>Lien LinkedIn non vérifiable</p>',
  'Compteurs ${compteursDates}',
  '{sujets.map((subject)', // listes de données d'une fiche
  '{lecture.data.data.map((p)',
  '<UniverseLine',
  '{canaux.map((c)',
  '{entreprise.denomination',
];

/** Vrai si la ligne pose du 12 px sur une phrase de consigne, d'aide ou d'explication. */
function consigneEnPetit(ligne: string): boolean {
  if (!/\btext-xs\b/.test(ligne)) return false;
  // Surtitres, pastilles, code, compteurs chiffrés.
  if (/\b(uppercase|rounded-full|font-mono|tabular-nums)\b/.test(ligne)) return false;
  return (
    /<(p|ul|details)[\s>]/.test(ligne) ||
    /role="(alert|status|note)"/.test(ligne) ||
    /\bid=\S*aide/.test(ligne) ||
    /<span\b.*\bblock\b/.test(ligne) ||
    /<div\b.*\bp-[34]\b/.test(ligne)
  );
}

function fichiers(chemin: string): string[] {
  if (!statSync(chemin).isDirectory()) return [chemin];
  return readdirSync(chemin).flatMap((e) => fichiers(path.join(chemin, e)));
}

/** Une balise ouverte en fin de ligne porte son texte à la ligne suivante : on les lit ensemble. */
function avecSonTexte(toutes: string[], i: number): string {
  const ligne = toutes[i] ?? '';
  return />\s*$/.test(ligne) && !ligne.includes('</') ? `${ligne} ${(toutes[i + 1] ?? '').trim()}` : ligne;
}

const lignes = TRAITES.flatMap((t) => fichiers(path.join(SRC, t)))
  .filter((f) => f.endsWith('.tsx') && !f.endsWith('.test.tsx'))
  .flatMap((f) =>
    readFileSync(f, 'utf8')
      .split('\n')
      .map((texte, i, toutes) => ({ ou: `${path.relative(SRC, f).split(path.sep).join('/')}:${i + 1}`, texte, contenu: avecSonTexte(toutes, i) })),
  );

describe('Lisibilité — les consignes à 14 px sur les écrans traités', () => {
  it.each([
    ['<p className="mt-1 text-xs text-slate-500">', true],
    ['<p className="text-sm md:text-xs">', true],
    ['<span id="aide-x" className="text-xs">', true],
    ['<span className="mt-1 block text-xs">', true],
    ['<div className="rounded-lg p-3 text-xs">', true],
    ['<p className="text-sm">', false],
    ['<div className="text-xs font-semibold uppercase">', false],
    ['<span className="rounded-full px-2 text-xs">', false],
    ['<label className="text-xs font-medium">', false],
  ])('témoin : « %s » → %s', (ligne, attendu) => {
    expect(consigneEnPetit(ligne)).toBe(attendu);
  });

  it('aucune phrase de consigne à 12 px', () => {
    const fautifs = lignes
      .filter((l) => consigneEnPetit(l.texte) && !MENTIONS_COURTES.some((m) => l.contenu.includes(m)))
      .map((l) => `${l.ou} ${l.contenu.trim()}`);
    expect(fautifs, 'Une consigne se lit à 14 px : `text-sm`.').toEqual([]);
  });

  it('chaque mention courte excusée existe encore', () => {
    expect(MENTIONS_COURTES.filter((m) => !lignes.some((l) => consigneEnPetit(l.texte) && l.contenu.includes(m)))).toEqual([]);
  });

  it('aucune excuse ne tient aux seules classes', () => {
    expect(MENTIONS_COURTES.filter((m) => /^<\w+[^>]*className="[^"]*">$/.test(m))).toEqual([]);
  });
});
