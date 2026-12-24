<?php

use App\Envoi\Liens\ControleurLiens;
use App\Envoi\Liens\MotifLien;
use App\Envoi\Liens\TypeCampagne;
use App\Envoi\Message\ControleurContenu;

/**
 * Recette V3-V4, R7 (décision prise, plan d'envoi lot 5 bis) : le NOM du site écrit en toutes lettres est permis dès le premier message ;
 * un lien ou une adresse vers ce site reste refusé, comme toute écriture détournée du nom.
 */
function ndsMotifs(string $texte, ?string $html = null): array
{
    return (new ControleurContenu)->analyser($html === null ? [$texte] : [], [], $html === null ? [] : [$html]);
}

test('le nom du site en toutes lettres, sans lien, est autorisé', function (string $texte) {
    expect(ndsMotifs($texte))->toBe([]);
    // Le contrôle des liens du message final est d'accord : ce n'est pas un lien, même au tout premier message à froid.
    $r = (new ControleurLiens([], 'axion-ia.com'))->analyser("Subject: x\r\n\r\n" . $texte, 'envoi.example.test', TypeCampagne::ProspectionFroid, 1);
    expect($r['bloquants'])->toBe([])->and($r['forcables'])->toBe([]);
})->with([
    'minuscules' => ['Je travaille chez axion-ia.com depuis un an.'],
    'majuscules du plan' => ['Axion-IA.com accompagne les PME.'],
    'fin de phrase' => ['Notre site s’appelle axion-ia.com.'],
    'ponctuation' => ['Vous connaissez (axion-ia.com), « axion-ia.com » ou axion-ia.com ?'],
    'après deux-points' => ["Notre site : axion-ia.com\nBonne journée"],
    'question collée' => ['axion-ia.com? Oui.'],
]);

test('le nom en HTML, hors de toute balise de lien, est autorisé', function () {
    expect(ndsMotifs('', '<p>Notre site : axion-ia.com.</p>'))->toBe([]);
});

test('un lien ou une adresse vers le site principal reste refusé', function (string $texte) {
    $motifs = ndsMotifs($texte);
    expect($motifs)->not->toBe([])->and(MotifLien::depuis($motifs[0]))->toBe(MotifLien::SitePrincipal);
})->with([
    'https' => ['Voir https://axion-ia.com'], 'http majuscules' => ['Voir HTTP://AXION-IA.COM'], 'sans schéma' => ['Voir //axion-ia.com'],
    'www' => ['Voir www.axion-ia.com'], 'sous-domaine' => ['Voir blog.axion-ia.com'], 'chemin' => ['Voir axion-ia.com/offre'], 'antislash' => ['Voir axion-ia.com\\offre'],
    'port' => ['Voir axion-ia.com:443'], 'requête' => ['Voir axion-ia.com?a=1'], 'ancre' => ['Voir axion-ia.com#offre'],
    'schéma sans barres' => ['Voir https:axion-ia.com'], 'mailto' => ['mailto:axion-ia.com'], 'adresse' => ['jean@axion-ia.com'],
    'entre chevrons' => ['Voir <axion-ia.com>'], 'un lien parmi des noms' => ['axion-ia.com, axion-ia.com puis https://axion-ia.com'],
    'domaine plus long' => ['Voir axion-ia.com.exemple.test'], 'barre encodée' => ['Voir axion-ia.com%2Foffre'],
]);

test('une écriture détournée du nom reste refusée : elle n’est pas « en toutes lettres »', function (string $texte) {
    expect(MotifLien::depuis(ndsMotifs($texte)[0] ?? ''))->toBe(MotifLien::SitePrincipal);
})->with([
    'encodée' => ['axion-ia%2Ecom'], 'entité' => ['axion-ia&#46;com'], 'invisible' => ["axion-ia\u{200B}.com"], 'point idéographique' => ['axion-ia。com'],
    'détournée à côté d’un vrai nom' => ["axion-ia.com et axion-ia\u{200B}.com"],
]);

test('une variable ne produit ni ne prolonge le nom du site', function (string $texte) {
    expect(MotifLien::depuis(ndsMotifs($texte)[0] ?? ''))->toBe(MotifLien::SitePrincipal);
})->with([
    'repli' => ['https://{{organisation|axion-ia.com}}'], 'repli avec espaces' => ['{{organisation| axion-ia.com }}'],
    'collée avant' => ['{{ville|https://}}axion-ia.com'], 'collée après' => ['axion-ia.com{{ville|/offre}}'],
]);

test('en HTML : lien, texte d’un lien ou nom coupé par une balise restent refusés', function (string $html) {
    expect(array_filter(ndsMotifs('', $html), static fn (string $m): bool => MotifLien::depuis($m) === MotifLien::SitePrincipal))->not->toBe([]);
})->with([
    'href' => ['<a href="https://axion-ia.com">notre site</a>'], 'texte d’un lien' => ['<p><a href="https://exemple-envoi.test/x">voir axion-ia.com</a></p>'],
    'coupé' => ['<p>axion-<b>ia.com</b></p>'], 'coupé dans un lien' => ['<p>axion-ia.com</p><p>axion-ia<b>.com</b></p>'],
]);
