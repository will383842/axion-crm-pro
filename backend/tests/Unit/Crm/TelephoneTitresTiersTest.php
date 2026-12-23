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

test('hors tableau, sur les trois pages', function (string $texte, array $attendu) {
    foreach (TTT_PAGES as $page) {
        expect(tttGardes($texte, $page))->toBe($attendu, $page);
    }
})->with([
    'site internet réalisé par' => ['Site internet réalisé par ZZ Pixel - 01 99 00 00 02', []],
    'ce site a été conçu et développé par' => ['Menuiserie ZZ, 01 99 00 00 01|Ce site internet a été conçu et développé par ZZ Pixel, 01 99 00 00 02', ['0199000001']],
    'réalisé par, sans le mot site' => ['Menuiserie ZZ, 01 99 00 00 01|Réalisé par ZZ Pixel, 01 99 00 00 02', ['0199000001']],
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
