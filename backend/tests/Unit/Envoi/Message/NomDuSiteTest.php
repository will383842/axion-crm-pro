<?php

use App\Envoi\Liens\ControleurLiens;
use App\Envoi\Liens\MotifLien;
use App\Envoi\Liens\TypeCampagne;
use App\Envoi\Message\ComposeurMessage;
use App\Envoi\Message\ControleurContenu;
use App\Envoi\Message\SignatureDkim;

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

// ── Relecture de #1156 ──────────────────────────────────────────────────────

test('blocs HTML et retours à la ligne séparent : le nom en fin de paragraphe reste un nom', function (string $html) {
    expect(ndsMotifs('', $html))->toBe([]);
})->with([
    'deux paragraphes' => ['<p>axion-ia.com</p><p>Suite</p>'], 'point puis paragraphe' => ['<p>Je suis chez axion-ia.com.</p><hr><p>Raison sociale</p>'],
    'br' => ['<p>axion-ia.com<br>Suite</p>'], 'br fermé' => ['<p>Bien à vous<br />axion-ia.com<br />Suite</p>'], 'liste' => ['<ul><li>Avant</li><li>axion-ia.com</li><li>Suite</li></ul>'],
    'paragraphe avant' => ['<p>Bonjour</p><p>axion-ia.com</p>'], 'gras' => ['<p>Voir <b>axion-ia.com</b> et le reste</p>'],
]);

test('nom coupé par une balise de bloc ou un retour à la ligne : refusé', function (string $html) {
    expect(array_filter(ndsMotifs('', $html), static fn (string $m): bool => MotifLien::depuis($m) === MotifLien::SitePrincipal))->not->toBe([]);
})->with([
    'br' => ['<p>axion-ia<br>.com</p>'], 'paragraphe' => ['<p>axion-</p><p>ia.com</p>'], 'schéma avant br' => ['<p>https://<br>axion-ia.com</p>'],
    'schéma dans le paragraphe d’avant' => ['<p>https://</p><p>axion-ia.com</p>'], 'espace insécable HTML' => ['<p>https://&nbsp;axion-ia.com</p>'],
    'chemin après br' => ['<p>axion-ia.com<br>/offre</p>'],
]);

test('forme déguisée refusée, même suivie d’une phrase', function (string $texte) {
    foreach ([$texte, $texte . "\nBonne journée"] as $t) {
        expect(MotifLien::depuis(ndsMotifs($t)[0] ?? ''))->toBe(MotifLien::SitePrincipal);
    }
})->with([
    'schéma puis espace' => ['Voir https:// axion-ia.com'], 'schéma puis retour à la ligne' => ["Voir https://\naxion-ia.com"], 'schéma coupé' => ['Voir https : // axion-ia.com'],
    'schéma sans barres' => ['Voir https axion-ia.com'], 'schéma entre crochets' => ['Voir hxxps[:]// axion-ia.com'], 'www et espace' => ['Voir www. axion-ia.com'], 'www et espaces' => ['Voir www . axion-ia.com'],
    'arobase et espaces' => ['contact @ axion-ia.com'], 'arobase pleine chasse' => ['contact＠axion-ia.com'],
    '[at]' => ['contact[at]axion-ia.com'], '(at) espacé' => ['contact ( at ) axion-ia.com'], 'at nu' => ['contact at axion-ia.com'], '[arobase]' => ['contact [arobase] axion-ia.com'],
    'chemin après une espace' => ['axion-ia.com /offre'], 'chemin à la ligne' => ["axion-ia.com\n/offre"], 'antislash après une espace' => ['axion-ia.com \\offre'],
    'barre avant' => ['Voir / axion-ia.com'], 'port après une espace' => ['axion-ia.com :443'], 'requête après une espace' => ['axion-ia.com ?a=1'], 'domaine prolongé après une espace' => ['axion-ia.com .exemple.test'],
    'variable avec schéma' => ['{{ville|https://}} axion-ia.com'], 'variables en morceaux' => ['{{ville|htt}}{{prenom|ps://}} axion-ia.com'], 'variable avec chemin' => ['axion-ia.com {{ville|/offre}}'],
    'variable qui finit le nom' => ['axion-ia.{{ville|com}}'],
    'barre U+2215' => ["axion-ia.com\u{2215}offre"], 'barre U+2044' => ["axion-ia.com\u{2044}offre"], 'barre U+29F8' => ["axion-ia.com\u{29F8}offre"], 'barre U+2571' => ["axion-ia.com \u{2571} offre"], 'antislash U+2216' => ["axion-ia.com\u{2216}offre"],
    'schéma en barres ressemblantes' => ["https:\u{2215}\u{2215}axion-ia.com"], 'deux-points ressemblant' => ["https\u{2236}//axion-ia.com"],
    'contrôle U+0001 avant le chemin' => ["axion-ia.com\u{0001}/offre"], 'contrôle avant le nom' => ["https://\u{0001}axion-ia.com"], 'at entre tirets' => ['contact-at-axion-ia.com'], 'contrôle dans un sous-domaine' => ["blog.\u{0001}axion-ia.com"], 'fin de ligne encodée' => ['axion-ia.com%0A'],
]);

test('écritures simples toujours permises', function (string $texte) {
    foreach ([$texte, $texte . "\nBonne journée"] as $t) {
        expect(ndsMotifs($t))->toBe([]);
    }
})->with([
    'signature' => ["Bien à vous,\nClaire\naxion-ia.com"], 'tiret et barre verticale' => ['Claire | axion-ia.com | conseil'], 'puce' => ["• axion-ia.com\n• autre"], 'tiret long' => ['axion-ia.com — conseil'],
    'point puis phrase' => ['Je suis chez axion-ia.com. Merci'], 'virgule' => ['axion-ia.com, votre conseil'], 'deux-points et nombre' => ['axion-ia.com : 3 idées'], 'question' => ['Vous connaissez axion-ia.com ? Oui'],
    'guillemets' => ['« axion-ia.com »'], 'flèche' => ['→ axion-ia.com'], 'une barre ailleurs' => ['Conseil et/ou formation chez axion-ia.com'], 'mot finissant par « at »' => ['Un contrat axion-ia.com'],
    'option (a)' => ['Option (a) : axion-ia.com'], 'suite de page' => ["axion-ia.com\n…/…"], 'suite de page en points' => ["Je suis chez axion-ia.com.\n\n.../...\nSuite"],
    'variable à côté' => ['Bonjour {{prenom|vous}}, ici axion-ia.com'], 'autre lien loin du nom' => ['Voir https://exemple-envoi.test/x puis axion-ia.com'],
]);

// ── Suites de #1156 (verdict du 24/12, 19:44) ───────────────────────────────

test('autres formes déguisées refusées', function (string $texte) {
    foreach ([$texte, $texte . "\nBonne journée"] as $t) {
        expect(MotifLien::depuis(ndsMotifs($t)[0] ?? ''))->toBe(MotifLien::SitePrincipal);
    }
})->with([
    'arrobase' => ['contact arrobase axion-ia.com'], '[arrobase]' => ['contact[arrobase]axion-ia.com'], '(a)' => ['contact(a)axion-ia.com'], '( a ) espacé' => ['contact ( a ) axion-ia.com'], '[a]' => ['contact[a]axion-ia.com'],
    'www2' => ['www2. axion-ia.com'], 'w w w' => ['w w w . axion-ia.com'], 'www dot' => ['www dot axion-ia.com'], 'www (dot)' => ['www (dot) axion-ia.com'], 'www point' => ['www point axion-ia.com'], 'sous-domaine dot' => ['blog dot axion-ia.com'],
    '(@)' => ['contact(@)axion-ia.com'], '[ @ ] espacé' => ['contact [ @ ] axion-ia.com'], '(@) après' => ['axion-ia.com(@)contact'], 'arobaze' => ['contact arobaze axion-ia.com'], 'arrobaze entre tirets' => ['contact-arrobaze-axion-ia.com'],
    'chemin après « …/… »' => ["axion-ia.com\n…/…\n/offre"], 'points puis chemin' => ["axion-ia.com\n…/offre"], '« …/… » collé au nom' => ['axion-ia.com…/…'],
    '[.] avant' => ['blog[.]axion-ia.com'], '[.] espacé' => ['blog [ . ] axion-ia.com'], '(.) avant' => ['blog(.)axion-ia.com'], '[.] après' => ['axion-ia.com[.]exemple.test'], '[.] dans le nom' => ['axion-ia[.]com'], '(dot) dans le nom' => ['axion-ia (dot) com'],
    'chemin après parenthèse' => ['(axion-ia.com)/offre'], 'chemin après point' => ['axion-ia.com. /offre'], 'chemin après virgule' => ['axion-ia.com, /offre'], 'chemin après barre verticale' => ['axion-ia.com|/offre'],
    'chemin après crochet' => ['[axion-ia.com](/offre)'], 'chemin après guillemet' => ['« axion-ia.com » /offre'], 'antislash après virgule' => ['axion-ia.com, \\offre'],
]);

test('signature « Prénom Nom / site » et « site / téléphone » : permises', function (string $texte) {
    foreach ([[$texte, null], [$texte . "\nBonne journée", null], ['', '<p>Bien à vous<br>' . $texte . '</p><hr><p>Suite</p>']] as [$t, $html]) {
        expect(ndsMotifs($t, $html))->toBe([]);
        $r = (new ControleurLiens([], 'axion-ia.com'))->analyser("Subject: x\r\n\r\n" . ($html ?? $t), 'envoi.example.test', TypeCampagne::ProspectionFroid, 1);
        expect($r['bloquants'])->toBe([])->and($r['forcables'])->toBe([]);
    }
})->with([
    'nom' => ['Claire Martin / axion-ia.com'], 'nom composé' => ['Jean-Élie D’Exemple Martin / Axion-IA.com'], 'téléphone' => ['axion-ia.com / 01 00 00 00 00'], 'téléphone collé' => ['axion-ia.com / 0100000000'],
    'téléphone +33' => ['axion-ia.com / +33 1 00 00 00 00'], 'les deux' => ['Claire Martin / axion-ia.com / 01.00.00.00.00'],
]);

test('la barre de signature n’ouvre aucune forme de lien', function (string $texte) {
    expect(MotifLien::depuis(ndsMotifs($texte)[0] ?? ''))->toBe(MotifLien::SitePrincipal);
})->with([
    'un seul mot' => ['Voir / axion-ia.com'], 'minuscules' => ['voir ici / axion-ia.com'], 'collée au site' => ['Claire Martin /axion-ia.com'], 'collée au nom' => ['Claire Martin/axion-ia.com'], 'double' => ['Claire Martin / / axion-ia.com'],
    'schéma' => ['Voir Https / axion-ia.com'], 'schéma et barres' => ['https:// Claire Martin // axion-ia.com'], 'www' => ['Claire Www / axion-ia.com'], 'arobase' => ['Claire At / axion-ia.com'], 'à la ligne' => ["Claire Martin\n/ axion-ia.com"],
    'chemin en lettres' => ['axion-ia.com / offre'], 'chemin en chiffres' => ['axion-ia.com / 2026'], 'téléphone collé à la barre' => ['axion-ia.com /0100000000'], 'chemin après le téléphone' => ['axion-ia.com / 01 00 00 00 00/offre'],
    'requête après le téléphone' => ['axion-ia.com / 0100000000?a=1'], 'nom puis chemin' => ['Claire Martin / axion-ia.com/offre'], 'nom venu d’une variable' => ['{{organisation|Claire Martin}} / axion-ia.com'],
]);

test('le refus nomme le signe en cause', function (string $texte, string $attendu) {
    $motif = ndsMotifs($texte)[0] ?? '';
    expect($motif)->toStartWith(MotifLien::CONTENU_SITE_PRINCIPAL)->toContain($attendu)->not->toContain('SECRET')
        // Relu depuis l'inscription : ni un hôte (« … »), ni deux motifs.
        ->not->toContain('«')->not->toContain(MotifLien::SEPARATEUR);
})->with([
    ['Conseil / axion-ia.com', 'En cause : “/” juste avant le nom.'], ['SECRET @ axion-ia.com', 'En cause : “@” juste avant le nom.'], ['Voir www. axion-ia.com', 'En cause : “www.” juste avant le nom.'], ['Voir https:// axion-ia.com', 'En cause : “https://” juste avant le nom.'],
    ['site = axion-ia.com', 'En cause : “=” juste avant le nom.'], ['axion-ia.com /SECRET', 'En cause : “/” juste après le nom.'], ['axion-ia.com #IA', 'En cause : “#” juste après le nom.'], ['axion-ia.com, /offre', 'En cause : “, /” juste après le nom.'],
    ['{{ville|https://}} axion-ia.com', 'En cause : “https://” juste avant le nom.'], ['Site web:axion-ia.com', 'En cause : “:” collé avant le nom.'], ['axion-ia.com, ; /offre', 'En cause : “, /” juste après le nom.'], ['axion-ia.com_SECRET', 'En cause : “_” collé après le nom.'],
]);

test('une valeur de la base collée au nom du site laisse sa place au repli, les autres valeurs restent', function (string $gabarit, array $valeurs, array $gardees) {
    expect(ndsMotifs($gabarit))->toBe([]);   // accepté à la rédaction
    $c = new ComposeurMessage('envoi.example.test', null, SignatureDkim::Serveur);
    $sures = $c->valeursSures([$gabarit], $valeurs);
    expect($sures)->toBe($gardees)->and(ndsMotifs($c->rendre($gabarit, $sures)))->toBe([]);
})->with([
    'point' => ['{{prenom|Bonjour}}, axion-ia.com {{organisation|votre société}}', ['prenom' => 'Zoé', 'organisation' => '.NET Conseil'], ['prenom' => 'Zoé']], 'dièse' => ['axion-ia.com {{organisation|votre société}}', ['organisation' => '#1 Conseil'], []],
    'AT' => ['{{organisation|votre société}}, axion-ia.com', ['organisation' => 'SARL AT'], []], 'deux valeurs ensemble' => ['{{prenom|vous}}{{nom|ici}} axion-ia.com', ['prenom' => 'W', 'nom' => 'WW'], []],
    'sans danger' => ['{{organisation|votre société}}, axion-ia.com', ['organisation' => 'ZZ Conseil'], ['organisation' => 'ZZ Conseil']], 'loin du nom' => ['Bonjour {{organisation|vous}}, ici axion-ia.com', ['organisation' => '.NET Conseil'], ['organisation' => '.NET Conseil']],
]);
