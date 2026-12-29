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

/** Mentions courtes qui ressemblent à une consigne sans en être une : elles restent à 12 px. */
const MENTIONS_COURTES = [
  '<p className="text-xs text-slate-500">', // appareil : lieu et dates ; import : lignes traitées
  'dateFr(c.le, true)', // date d'une connexion
  '<p className="text-xs text-slate-600 dark:text-slate-300">', // état du compte : double authentification, dernière connexion
  '{RESERVE_AU_PROPRIETAIRE}</span>',
  '<span className="mt-1 block text-xs text-slate-600 dark:text-slate-300">', // validité d'un lien
  'Contrôle du {dateHeure',
  '>Public</p>',
  '>par jour, toutes boîtes</span>',
  '>Objet · version A</p>',
  '<p className="text-xs text-slate-600">{titre}</p>', // surtitre d'un récapitulatif
  // Dates, compteurs, états et données d'une fiche (29/12, dossiers ajoutés).
  '>Aujourd’hui</p>',
  '>Aucun envoi</p>',
  '>Total : 100 %</p>',
  '<p className="mt-1 text-xs text-slate-500">',
  '>À lancer</span>',
  '>Progression</span>',
  '{messagesEnvoyes(c.envoyes)}',
  '{d.organisation}</span>',
  "'Adresse changée depuis'",
  '{reponse.adresse}</p>',
  '<p className="mb-3 text-xs text-slate-600">',
  '{d.boites} boîte',
  '<p className="mt-2 text-xs text-slate-600">',
  'Vérifié le {dateHeure',
  '<p aria-hidden className="mt-1 text-xs text-slate-500">',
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
  '<p className="break-words text-xs text-slate-500">',
  'Campagne : {reponse.campagne_nom}',
  'justify-between gap-x-3 text-xs',
  '{ETATS_ENVOI[m.etat].libelle}',
  '>Lien LinkedIn non vérifiable</p>',
  'Compteurs ${compteursDates}',
  '<ul className="mt-2 flex flex-col gap-3 text-xs text-slate-600 dark:text-slate-300">',
  '<ul className="mt-2 flex flex-col gap-2 text-xs">',
  '<ul className="mt-2 flex flex-col gap-2 text-xs text-slate-600 dark:text-slate-300">',
  '<p className="mt-2 text-xs text-slate-600 dark:text-slate-300">',
  '<p role="status" className="text-xs text-slate-600">',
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

const lignes = TRAITES.flatMap((t) => fichiers(path.join(SRC, t)))
  .filter((f) => f.endsWith('.tsx') && !f.endsWith('.test.tsx'))
  .flatMap((f) =>
    readFileSync(f, 'utf8')
      .split('\n')
      .map((texte, i) => ({ ou: `${path.relative(SRC, f).split(path.sep).join('/')}:${i + 1}`, texte })),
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
      .filter((l) => consigneEnPetit(l.texte) && !MENTIONS_COURTES.some((m) => l.texte.includes(m)))
      .map((l) => `${l.ou} ${l.texte.trim()}`);
    expect(fautifs, 'Une consigne se lit à 14 px : `text-sm`.').toEqual([]);
  });

  it('chaque mention courte excusée existe encore', () => {
    expect(MENTIONS_COURTES.filter((m) => !lignes.some((l) => l.texte.includes(m)))).toEqual([]);
  });
});
