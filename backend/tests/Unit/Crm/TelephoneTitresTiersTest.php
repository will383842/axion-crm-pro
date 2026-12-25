<?php

/**
 * V3-16 — LE TABLEAU DES TITRES D'AGENCE : titre × mot × suite × page. Jamais le numéro d'une agence, d'un hébergeur ou d'un tiers ;
 * celui de l'entreprise est gardé quand la page le lui rattache sans ambiguïté ; au doute, aucun.
 *
 * Tout est FICTIF : le numéro de l'entreprise finit par 01, celui d'un tiers par 02. L'agence s'appelle « ZZ Pixel » : rien, dans son
 * nom, ne dit qu'elle en est une.
 */

use App\Crm\Sites\TelephoneSiteVerifie;

const TTT_SIEN = '01 99 00 00 01';
const TTT_TIERS = '01 99 00 00 02';

/** Les numéros gardés. `|` : un saut de bloc. L'accueil et la page contact sont lus de la même façon : seules les mentions diffèrent. */
function tttGardes(string $texte, string $page): array
{
    $html = str_starts_with($texte, '<') ? $texte : '<p>' . implode('</p><p>', explode('|', $texte)) . '</p>';

    return array_map('strval', array_keys(TelephoneSiteVerifie::numeros($html, $page === 'mentions légales'), null, true));
}

/** Mots qui nomment aussi un métier (« Conception de cuisines »). Les autres désignent toujours un tiers. */
const TTT_METIERS = ['Conception', 'Création', 'Réalisation', 'Développement', 'Intégration', 'Conception et réalisation'];
const TTT_MOTS = [...TTT_METIERS, 'Webdesign', 'Crédit', 'Crédits photos', 'Hébergeur', 'Site internet', 'Création site internet', 'Conception graphique et technique'];
const TTT_PAGES = ['mentions légales', 'accueil', 'contact'];

test('tableau : titre × mot × suite × page', function (string $mot, string $page) {
    $agence = [
        'seul' => "{$mot}|ZZ Pixel|" . TTT_TIERS,
        'seul, adresse entre les deux' => "{$mot}|ZZ Pixel|10 rue Fictive|Tél. : " . TTT_TIERS,
        'seul, deux-points' => "{$mot} :|ZZ Pixel|" . TTT_TIERS,
        'deux-points' => "{$mot} : ZZ Pixel, " . TTT_TIERS,
        'même ligne' => "{$mot} ZZ Pixel - " . TTT_TIERS,
        'même ligne, nom après un tiret' => "{$mot} - ZZ Pixel - " . TTT_TIERS,
        'même ligne, nom après une virgule' => "{$mot}, ZZ Pixel, " . TTT_TIERS,
        'nom avant le titre' => "ZZ Pixel - {$mot} - " . TTT_TIERS,
        'titre et nom, numéro à la ligne' => "{$mot} ZZ Pixel|Tél. " . TTT_TIERS,
        'après l entreprise' => '© 2026 Menuiserie ZZ - ' . "{$mot} ZZ Pixel - " . TTT_TIERS,
        'menu, puis l agence' => "Accueil|{$mot}|Entretien|Site réalisé par ZZ Pixel - " . TTT_TIERS,
        'menu, puis un nom sans titre' => "Accueil|{$mot}|Entretien|ZZ Pixel|" . TTT_TIERS,
    ];
    foreach ($agence as $forme => $texte) {
        expect(tttGardes($texte, $page))->toBe([], "{$forme} : {$texte}")
            // L'éditeur annoncé ensuite garde le sien, et lui seul.
            ->and(tttGardes($texte . '|Éditeur : Menuiserie ZZ, ' . TTT_SIEN, $page))->toBe(['0199000001'], "{$forme}, puis l'éditeur");
    }

    foreach (['cuisines', 'jardins', 'sites industriels'] as $metier) {
        $attendu = in_array($mot, TTT_METIERS, true) ? ['0199000001'] : []; // « Webdesign de cuisines » : au doute, aucun
        foreach ([
            'seul' => "{$mot} de {$metier}|Menuiserie ZZ|" . TTT_SIEN,
            'deux-points' => "{$mot} de {$metier} : Menuiserie ZZ, " . TTT_SIEN,
            'même ligne' => "{$mot} de {$metier} Menuiserie ZZ - " . TTT_SIEN,
            'après le nom' => "Menuiserie ZZ, {$mot} de {$metier} - " . TTT_SIEN,
        ] as $forme => $texte) {
            expect(tttGardes($texte, $page))->toBe($attendu, "{$forme} : {$texte}");
        }
    }

    // Un menu, hors mentions légales : le titre n'annonce personne. « Hébergeur » reste une annonce.
    $attendu = $page === 'mentions légales' || $mot === 'Hébergeur' ? [] : ['0199000001'];
    foreach ([
        'à la ligne' => "{$mot}|Création|Entretien|Contactez-nous : " . TTT_SIEN,
        'barres' => "Accueil / {$mot} / Entretien|Contactez-nous : " . TTT_SIEN,
        'liens d une liste' => "<ul><li><a href='/a'><span>Taille de haies</span></a></li><li><a href='/b'>{$mot}</a></li><li><a href='/c'>Nos chantiers</a></li></ul><p>Paysages ZZ</p><p>" . TTT_SIEN . '</p>',
        'liens d une barre' => "<nav><div><a href='/a'>Taille de haies</a></div><div><a href='/b'>{$mot}</a></div><div><a href='/c'>Nos chantiers</a></div></nav><p>Paysages ZZ</p><p>" . TTT_SIEN . '</p>',
    ] as $forme => $texte) {
        expect(tttGardes($texte, $page))->toBe($attendu, "menu {$forme} : {$texte}");
    }
})->with(TTT_MOTS)->with(TTT_PAGES);

test('tableau inverse, le titre est le lien : titre × lien suivi ou seul × liste, barre, paragraphe × page', function (string $mot, string $page) {
    $liens = "<a href='/m'>Taille de haies</a>|<a href='/p'>Nos chantiers</a>|<a href='/c'>Contact</a>|";
    $enveloppes = [
        'liste' => static fn (string $x): string => '<ul><li>' . str_replace('|', '</li><li>', $liens . $x) . '</li></ul>',
        'barre' => static fn (string $x): string => '<nav><div>' . str_replace('|', '</div><div>', $liens . $x) . '</div></nav>',
        'barre sans blocs' => static fn (string $x): string => '<nav>' . str_replace('|', ' ', $liens . $x) . '</nav>',
        'barre à traits' => static fn (string $x): string => '<nav>' . str_replace('|', ' | ', $liens . $x) . '</nav>',
        'paragraphe' => static fn (string $x): string => '<p>' . str_replace('|', '</p><p>', $x) . '</p>',
    ];
    foreach ($enveloppes as $ou => $dans) {
        foreach (["<a href='/x'>{$mot}</a>", "<a href='/x'><span>{$mot}</span></a>", "<span><a href='/x'>{$mot}</a></span>"] as $lien) {
            // SUIVI d'un nom : l'agence, où que soit son numéro.
            foreach ([
                "{$lien} : ZZ Pixel - " . TTT_TIERS, "{$lien} ZZ Pixel - " . TTT_TIERS, "{$lien} - ZZ Pixel, " . TTT_TIERS,
                "{$lien} <strong>ZZ Pixel</strong> " . TTT_TIERS, "{$lien}<br>ZZ Pixel<br>" . TTT_TIERS, "{$lien}|ZZ Pixel - " . TTT_TIERS,
                "{$lien} <a href='https://zz-pixel.example'>ZZ Pixel</a> " . TTT_TIERS,
                "{$lien}|<a href='https://zz-pixel.example'>ZZ Pixel</a>|<a href='tel:0199000002'>Appeler</a>",
            ] as $suite) {
                $html = $dans($suite);
                expect(tttGardes($html, $page))->toBe([], "{$ou} : {$html}")
                    ->and(tttGardes('<p>Menuiserie ZZ, ' . TTT_SIEN . "</p>{$html}", $page))->toBe(['0199000001'], "{$ou}, après l'entreprise : {$html}")
                    ->and(tttGardes($html . '<p>Éditeur : Menuiserie ZZ, ' . TTT_SIEN . '</p>', $page))->toBe(['0199000001'], "{$ou}, puis l'éditeur : {$html}");
            }
            $html = $dans("{$lien} : ZZ Pixel") . '<p>Tél. : ' . TTT_TIERS . '</p>';
            expect(tttGardes($html, $page))->toBe([], "{$ou}, numéro dehors : {$html}");

            // SEUL dans son élément : une rubrique du menu, hors mentions légales. Un paragraphe n'est pas un menu : au doute, aucun.
            $html = $dans($lien) . '<p>Paysages ZZ</p><p>' . TTT_SIEN . '</p>';
            $attendu = $ou === 'paragraphe' || $page === 'mentions légales' || $mot === 'Hébergeur' ? [] : ['0199000001'];
            expect(tttGardes($html, $page))->toBe($attendu, "{$ou}, seul : {$html}");
        }
    }
    // Deux liens dans le même élément d'une liste : le second nomme l'agence.
    $html = $enveloppes['liste']("<a href='/x'>{$mot}</a> <a href='https://zz-pixel.example'>ZZ Pixel</a>") . '<p>' . TTT_TIERS . '</p>';
    expect(tttGardes($html, $page))->toBe([], $html);
})->with(TTT_MOTS)->with(TTT_PAGES);

test('une page hostile de 1,2 Mo est lue en un temps borné', function (string $motif) {
    $html = '<ul><a href="/a">a</a><a href="/b">b</a><a href="/c">c</a>' . str_repeat($motif, intdiv(1_200_000, strlen($motif)));
    $debut = hrtime(true);
    TelephoneSiteVerifie::numeros($html);
    expect((hrtime(true) - $debut) / 1e9)->toBeLessThan(20.0); // très au-dessus de la mesure : une garde contre un coût quadratique
})->with([
    'liens jamais fermés' => ['<a>'], 'liens suivis d un texte' => ['<a>x</a> y '], 'titres suivis d un nom' => ['<a>Webdesign</a> : ZZ '],
    'balises après chaque lien' => ['<a>x</a><b></b><i></i>'],
]);

test('hors tableau, sur les trois pages', function (string $texte, array $attendu) {
    foreach (TTT_PAGES as $page) {
        expect(tttGardes($texte, $page))->toBe($attendu, $page);
    }
})->with([
    'site internet réalisé par' => ['Site internet réalisé par ZZ Pixel - 01 99 00 00 02', []],
    'ce site a été conçu et développé par' => ['Menuiserie ZZ, 01 99 00 00 01|Ce site internet a été conçu et développé par ZZ Pixel, 01 99 00 00 02', ['0199000001']],
    'réalisé par, sans le mot site' => ['Menuiserie ZZ, 01 99 00 00 01|Réalisé par ZZ Pixel, 01 99 00 00 02', ['0199000001']],
    'site : nom' => ['Site : ZZ Pixel - 01 99 00 00 02', []],
    'site web : nom, à la ligne' => ['Site web :|ZZ Pixel|01 99 00 00 02', []],
    'site développé sous un outil, par' => ['Site développé sous WordPress par ZZ Pixel - 01 99 00 00 02', []],
    'site conçu avec soin par' => ['Ce site a été conçu avec soin par ZZ Pixel - 01 99 00 00 02', []],
    'site entièrement réalisé par' => ['Ce site a été entièrement réalisé par ZZ Pixel - 01 99 00 00 02', []],
    'site intégralement conçu par' => ['Menuiserie ZZ, 01 99 00 00 01|Site internet intégralement conçu par ZZ Pixel, 01 99 00 00 02', ['0199000001']],
    'notre site, ouvert' => ['Notre site est actuellement ouvert - 01 99 00 00 01', ['0199000001']],
    'escalier entièrement réalisé' => ['Escalier entièrement réalisé par nos soins - 01 99 00 00 01', ['0199000001']],
    'site par' => ['Site par ZZ Pixel - 01 99 00 00 02', []],
    'site web par' => ['© 2026 - Site web par ZZ Pixel - 01 99 00 00 02', []],
    'propulsé par' => ['Propulsé par ZZ Pixel - 01 99 00 00 02', []],
    'son propre site, en www' => ['Site : www.menuiserie-zz.example|Tél. : 01 99 00 00 01', ['0199000001']],
    'son propre site, en https' => ['Site : https://menuiserie-zz.example - 01 99 00 00 01', ['0199000001']],
    'son propre site, nom de domaine' => ['Site : menuiserie-zz.example - 01 99 00 00 01', ['0199000001']],
    'éditeur du site' => ['Éditeur du site : Menuiserie ZZ, 01 99 00 00 01', ['0199000001']],
    'création de jardins par' => ['Création de jardins par Paysages ZZ - 01 99 00 00 01', ['0199000001']],
    'pied de page en ligne, liens séparés d un espace' => ['<p><a href="/m">Mentions légales</a> <a href="/x">Webdesign</a> ZZ Pixel - 01 99 00 00 02</p>', []],
    'un fax dans deux liens' => ['<p><a href="/f">Fax</a> <a href="/n">01 99 00 00 02</a></p>', []],
    'conception par' => ['Conception par ZZ Pixel, 01 99 00 00 02', []],
    'création de site' => ['Création de sites internet ZZ Pixel - 01 99 00 00 02', []],
    'conception de la charte graphique' => ['Conception de la charte graphique : ZZ Pixel, 01 99 00 00 02', []],
    'réalisation de l agence' => ['Une réalisation de l’agence ZZ Pixel - 01 99 00 00 02', []],
    'agence nommée après son numéro' => ['ZZ Pixel 01 99 00 00 02 (conception et réalisation)', []],
    'crédits photos et illustrations' => ['Crédits photos et illustrations : ZZ Photo, 01 99 00 00 02', []],
    'son propre site, puis son numéro' => ['Site internet : www.menuiserie-zz.example|Tél. : 01 99 00 00 01', ['0199000001']],
    'plusieurs métiers' => ['Menuiserie ZZ : conception, fabrication et pose. Tél. 01 99 00 00 01', ['0199000001']],
    'métier sans « de »' => ['Création jardins ZZ - 01 99 00 00 01', ['0199000001']],
    'crédit immobilier' => ['Crédit immobilier|ZZ Courtage|01 99 00 00 01', ['0199000001']],
    'raison sociale annoncée' => ['Éditeur : Création ZZ SARL, 01 99 00 00 01', ['0199000001']],
    'date de création' => ['Date de création : 1980|Menuiserie ZZ, 01 99 00 00 01', ['0199000001']],
    'pluriels d artisan' => ['Nos réalisations|Créations|Menuiserie ZZ, 01 99 00 00 01', ['0199000001']],
]);

test('un vrai titre dans une liste n est pas un menu : le numéro de l agence reste refusé', function () {
    foreach ([
        '<ul><li>Menuiserie ZZ</li><li>Création</li><li>ZZ Pixel</li><li>01 99 00 00 02</li></ul>',
        '<ul><li><a href="/m">Mentions légales</a></li><li><a href="/p">Plan du site</a></li><li><a href="/c">Contact</a></li><li>Création <a href="https://zz-pixel.example">ZZ Pixel</a> 01 99 00 00 02</li></ul>',
        '<ul><li><a href="/m">Mentions</a></li><li><a href="/p">Création</a></li><li><a href="/c">ZZ Agence</a></li></ul><p>01 99 00 00 02</p>',
        'Conception et réalisation|ZZ Pixel|Accueil|Contact|Tél. : 01 99 00 00 02',
    ] as $texte) {
        expect(tttGardes($texte, 'accueil'))->toBe([], $texte);
    }
});
