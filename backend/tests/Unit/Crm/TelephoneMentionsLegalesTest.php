<?php

/**
 * V3-16 — LE TABLEAU DES MENTIONS LÉGALES : pour chaque page, le numéro que `crm:entreprises:telephone-site-verifie` doit retenir, ou aucun.
 * Au doute, aucun : un numéro manqué ne nuit à personne, celui d'un hébergeur, d'une agence ou d'une personne ne doit jamais être écrit.
 *
 * Tout est FICTIF : sociétés « ZZ », numéros en 01 99, 06 99, 08 99 et 08 00 00. Le numéro attendu finit par 01 ;
 * ceux qui finissent par 02 ou 03 sont à d'autres : aucun ne doit rester, même en second choix.
 */

use App\Crm\Sites\TelephoneSiteVerifie;

/** Le numéro retenu sur une page de mentions légales, ou null. `|` : un saut de bloc. */
function tmlRetenu(string $texte, bool $mentions = true): ?string
{
    $html = '<p>' . implode('</p><p>', explode('|', $texte)) . '</p>';
    $gardes = array_map('strval', array_keys(TelephoneSiteVerifie::numeros($html, $mentions), null, true));
    expect(preg_grep('/0[23]$/', $gardes))->toBe([]);

    return TelephoneSiteVerifie::parPreference($gardes)[0] ?? null;
}

test('mentions légales : le bon numéro, ou aucun', function (string $texte, ?string $attendu) {
    expect(tmlRetenu($texte))->toBe($attendu);
})->with([
    // ── Éditeur puis hébergeur ──
    'plusieurs lignes' => ['Éditeur du site : Menuiserie ZZ SARL|Tél. : 01 99 00 00 01|Hébergeur : ZZ Cloud|Tél. : 01 99 00 00 02', '0199000001'],
    'une seule ligne' => ['Éditeur : Menuiserie ZZ SARL, tél. 01 99 00 00 01. Hébergeur : ZZ Cloud, tél. 01 99 00 00 02.', '0199000001'],
    'service client de l hébergeur, après son adresse' => ['Éditeur : Menuiserie ZZ SARL, tél. 06 99 00 00 01|Hébergeur|ZZ Cloud, 10 rue Fictive|Service client : 01 99 00 00 03', '0699000001'],
    'édité par, puis hébergé par' => ['Ce site est édité par Menuiserie ZZ SARL, 01 99 00 00 01, et hébergé par ZZ Cloud, 01 99 00 00 02', '0199000001'],
    'édition du site, puis hébergement' => ['Édition du site|Menuiserie ZZ SARL|01 99 00 00 01|Hébergement du site|ZZ Cloud|01 99 00 00 02', '0199000001'],
    'propriétaire du site' => ['Propriétaire du site : Menuiserie ZZ SARL — 01 99 00 00 01|Hébergeur : ZZ Cloud — 01 99 00 00 02', '0199000001'],
    'aucun numéro pour l éditeur' => ['Éditeur : Menuiserie ZZ SARL|Hébergeur : ZZ Cloud, 01 99 00 00 02', null],
    'hébergeur à la longue adresse' => ['Éditeur : Menuiserie ZZ SARL|Hébergeur : ZZ Cloud, ' . str_repeat('société au capital fictif, immatriculée à Zzville, ', 10) . 'tél. 01 99 00 00 02', null],

    // ── Hébergeur puis éditeur ──
    'inverse, plusieurs lignes' => ['Hébergeur : ZZ Cloud|Tél. : 01 99 00 00 02|Éditeur du site : Menuiserie ZZ SARL|Tél. : 01 99 00 00 01', '0199000001'],
    'inverse, une seule ligne' => ['Hébergeur : ZZ Cloud, tél. 01 99 00 00 02. Éditeur : Menuiserie ZZ SARL, tél. 01 99 00 00 01.', '0199000001'],
    'inverse, le site est édité par' => ['Le site est hébergé par ZZ Cloud (01 99 00 00 02).|Le site est édité par Menuiserie ZZ SARL (01 99 00 00 01).', '0199000001'],
    'inverse, propriétaire du site' => ['Hébergement : ZZ Cloud, 01 99 00 00 02|Propriétaire du site : Menuiserie ZZ SARL, 01 99 00 00 01', '0199000001'],

    // ── Un mot qui ressemble à l'éditeur ne suffit pas ──
    'hébergement, puis service client' => ['Hébergement : ZZ Cloud, 10 rue Fictive. Service client : 01 99 00 00 02', null],
    'hébergeur, puis nous contacter' => ['Hébergeur : ZZ Cloud|Nous contacter : 01 99 00 00 02', null],
    'hébergeur éditeur de solutions web' => ['Hébergeur : ZZ Cloud, éditeur de solutions web, tél 01 99 00 00 02', null],
    'hébergeur et éditeur, même société' => ['Hébergeur et éditeur : ZZ Cloud, 01 99 00 00 02', null],
    'site édité et hébergé par' => ['Site édité et hébergé par ZZ Cloud, 01 99 00 00 02', null],
    'logiciel édité par un tiers' => ['Hébergeur : ZZ Cloud. Logiciel édité par ZZ Soft, 01 99 00 00 02', null],
    'site hébergé, logiciel édité par' => ['Site hébergé par ZZ Cloud, avec un outil édité par ZZ Soft, 01 99 00 00 02', null],
    'éditeur du logiciel' => ['Éditeur : Menuiserie ZZ SARL, 01 99 00 00 01|Éditeur du logiciel : ZZ Soft, 01 99 00 00 02', '0199000001'],
    'hébergeur pour le compte du propriétaire' => ['Hébergeur : ZZ Cloud, choisi par le propriétaire du site, 01 99 00 00 02', null],
    'phrase sur le propriétaire du site' => ['Hébergeur : ZZ Cloud, 10 rue Fictive|Le propriétaire du site s’engage à respecter la loi. Assistance : 01 99 00 00 02', null],
    'phrase sur le propriétaire, coupée dans le code' => ["Hébergeur : ZZ Cloud, 10 rue Fictive|Le propriétaire du site\ns’engage à respecter la loi. Assistance : 01 99 00 00 02", null],
    'phrase sur l édition du site' => ['Hébergeur : ZZ Cloud. L’édition du site web suit la loi. Assistance : 01 99 00 00 02', null],
    'propriétaire du site, en titre' => ['Hébergeur : ZZ Cloud, 01 99 00 00 02|Le propriétaire du site|Menuiserie ZZ|01 99 00 00 01', '0199000001'],
    'stockage confié à un prestataire' => ['Prestataire technique assurant le stockage : ZZ Cloud, 01 99 00 00 02', null],

    // ── Agence web ──
    'agence web avant l éditeur' => ['Conception et réalisation du site : ZZ Agence, 01 99 00 00 02|Éditeur : Menuiserie ZZ SARL, 01 99 00 00 01', '0199000001'],
    'agence web après l éditeur' => ['Éditeur : Menuiserie ZZ SARL, 01 99 00 00 01|Site réalisé par ZZ Agence — 01 99 00 00 02', '0199000001'],
    'création, annonce courte' => ['Création : ZZ Agence, 01 99 00 00 02', null],
    'titre seul, agence à la ligne' => ['Éditeur : Menuiserie ZZ, 06 99 00 00 01|Conception et réalisation|ZZ Agence, 10 rue Fictive|01 99 00 00 02', '0699000001'],
    'titre seul, un mot' => ['Éditeur : Menuiserie ZZ, 06 99 00 00 01|Webdesign|ZZ Agence|01 99 00 00 02', '0699000001'],
    'titre seul, création' => ['Éditeur : Menuiserie ZZ, 06 99 00 00 01|Création|ZZ Agence|01 99 00 00 02', '0699000001'],
    'titre seul, numéroté et qualifié' => ['Éditeur : Menuiserie ZZ, 06 99 00 00 01|3. Conception graphique, développement & intégration web :|ZZ Agence|01 99 00 00 02', '0699000001'],
    'titre seul, crédits' => ['Éditeur : Menuiserie ZZ, 06 99 00 00 01|Crédits|ZZ Agence|01 99 00 00 02', '0699000001'],
    'titre seul, puis l éditeur' => ['Développement|ZZ Agence, 01 99 00 00 02|Éditeur : Menuiserie ZZ, 01 99 00 00 01', '0199000001'],
    'métier : conception et réalisation de cuisines' => ['Éditeur : Menuiserie ZZ|Conception et réalisation de cuisines|01 99 00 00 01', '0199000001'],
    'métier, coupé dans le code de la page' => ["Éditeur : Menuiserie ZZ, spécialiste de la\nconception et réalisation\nde cuisines, 01 99 00 00 01", '0199000001'],
    'menu : réalisations' => ['Réalisations|Créations|Menuiserie ZZ|01 99 00 00 01', '0199000001'],
    'agence nommée après son numéro' => ['ZZ Studio 01 99 00 00 02 (agence web)', null],

    // ── Délégué à la protection des données, médiateur, autorité ──
    'délégué à la protection des données' => ['Éditeur : Menuiserie ZZ SARL, 01 99 00 00 01|Délégué à la protection des données : ZZ Conseil, 01 99 00 00 02', '0199000001'],
    'DPO seul' => ['Contacter notre DPO : 01 99 00 00 02', null],
    'médiateur' => ['Service client : 01 99 00 00 01|Médiateur de la consommation : ZZ Médiation, 01 99 00 00 02', '0199000001'],
    'médiatrice, une ligne' => ['Litige : la médiatrice ZZ, 12 rue Fictive, 01 99 00 00 02', null],
    'CNIL' => ['Réclamation auprès de la CNIL, 01 99 00 00 02', null],

    // ── Service client et directeur de la publication ──
    'service client de l éditeur' => ['Éditeur : Menuiserie ZZ SARL|Service client : 01 99 00 00 01|Hébergeur : ZZ Cloud', '0199000001'],
    'directeur de la publication, numéro sur sa ligne' => ['Éditeur : Menuiserie ZZ SARL|Directeur de la publication : Mme ZZ, 06 99 00 00 02', null],
    'directeur de publication, son fixe' => ['Directeur de publication : M. ZZ — 01 99 00 00 02', null],
    'directeur, puis le fixe de la société à la ligne' => ['Éditeur : Menuiserie ZZ SARL|Directrice de la publication : Mme ZZ|Tél. : 01 99 00 00 01|Hébergeur : ZZ Cloud', '0199000001'],
    'directeur, puis un mobile à la ligne' => ['Éditeur : Menuiserie ZZ SARL|Responsable de la publication : Mme ZZ|Tél. : 06 99 00 00 02', null],

    // ── Surtaxés, gratuits, étrangers, fax ──
    'surtaxé seul' => ['Éditeur : Menuiserie ZZ SARL, 08 99 00 00 02 (0,80 €/min)', null],
    'surtaxé et géographique' => ['Éditeur : Menuiserie ZZ SARL, 0 899 00 00 02 ou 01 99 00 00 01', '0199000001'],
    'gratuit' => ['Éditeur : Menuiserie ZZ SARL, 0800 00 00 01', '0800000001'],
    'étranger' => ['Éditeur : Menuiserie ZZ SARL, +41 22 000 00 02', null],
    'étranger, indicatif entre parenthèses' => ['Éditeur : Menuiserie ZZ SARL, (+32) 01 99 00 00 02', null],
    'étranger, écrit avec 00' => ['Éditeur : Menuiserie ZZ SARL, 00 32 01 99 00 00 02', null],
    'français, indicatif entre parenthèses' => ['Éditeur : Menuiserie ZZ SARL, (+33) 01 99 00 00 01', '0199000001'],
    'deux numéros côte à côte' => ['Éditeur : Menuiserie ZZ SARL, 01 99 00 00 01 01 99 00 00 04', '0199000001'],
    'fax' => ['Éditeur : Menuiserie ZZ SARL, tél. 01 99 00 00 01, fax 01 99 00 00 02', '0199000001'],
]);

test('hors des mentions légales : mêmes refus pour l hébergeur et les tiers, le numéro de contact reste', function (string $texte, ?string $attendu) {
    expect(tmlRetenu($texte, false))->toBe($attendu);
})->with([
    'page contact' => ['Nous contacter : 01 99 00 00 01', '0199000001'],
    'service client' => ['Service client : 01 99 00 00 01', '0199000001'],
    'pied de page, hébergeur puis service client' => ['Hébergement : ZZ Cloud. Service client : 01 99 00 00 02', null],
    'hébergeur, puis nous contacter' => ['Hébergeur : ZZ Cloud|Nous contacter : 01 99 00 00 02', null],
    'délégué à la protection des données' => ['Délégué à la protection des données : 01 99 00 00 02', null],
    'pied de page, agence sous un titre seul' => ['Menuiserie ZZ, 01 99 00 00 01|Conception et réalisation|ZZ Agence|01 99 00 00 02', '0199000001'],
    'métier : conception et réalisation de cuisines' => ['Conception et réalisation de cuisines|Menuiserie ZZ|01 99 00 00 01', '0199000001'],
]);
