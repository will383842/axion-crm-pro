<?php

/**
 * V1-43c — MasquePage : la page est réduite (structure seulement) et MASQUÉE avant d'aller vers Claude.
 * Aucun téléphone ni e-mail ne doit survivre, sous aucune forme (texte, lien, JSON-LD, adresse protégée, « [at] »).
 * Données inventées.
 */

use App\Crm\Collecte\Recette\MasquePage;

const MP_PAGE = <<<'HTML'
<html><head><title>Cabinet Exemple</title><style>.x{color:red}</style>
<script>var tel="0400000001";</script>
<script type="application/ld+json">{"@type":"LocalBusiness","name":"Cabinet Exemple","telephone":"+33 4 00 00 00 02","email":"ld@exemple.test","address":{"postalCode":"69003"}}</script>
</head><body onload="x()"><!-- commentaire 04 00 00 00 03 -->
<h1 class="nom" id="n" style="color:red">Cabinet Exemple</h1>
<p class="tel">Tél. 04 00 00 00 04 ou 04.00.00.00.05 ou +33 (0)4 00 00 00 06</p>
<a class="t" href="tel:+33400000007">appeler</a>
<a class="m" href="mailto:contact@exemple.test?subject=a">écrire</a>
<span class="mel">info [at] exemple [dot] test</span> <span>autre@exemple.test</span>
<a data-cfemail="2b4f4e5b6b4e534e465b474e055f4e585f" href="/cdn-cgi/l/email-protection#2b4f4e5b6b4e534e465b474e055f4e585f">[email protected]</a>
<div itemscope itemtype="https://schema.org/LocalBusiness"><span itemprop="telephone" content="0400000008">04 00 00 00 08</span></div>
<img src="data:image/png;base64,AAAA" alt="logo"><iframe src="https://autre.test/x"></iframe>
<span class="cp">69003</span> <a href="/agence/lyon-3?ref=0400000009">Lyon</a>
</body></html>
HTML;

const MP_SECRETS = ['0400000001', '04 00 00 00 02', 'ld@exemple.test', '04 00 00 00 03', '04 00 00 00 04', '04.00.00.00.05', '00 00 06', '400000007', 'contact@exemple.test', 'info [at]', 'autre@exemple.test', '2b4f4e5b6b4e', '0400000008', '04 00 00 00 08', '0400000009', 'dot] test'];

test('aucun téléphone ni e-mail ne survit, sous aucune forme', function () {
    $m = MasquePage::reduire(MP_PAGE);

    foreach (MP_SECRETS as $secret) {
        expect($m)->not->toContain($secret);
    }
    expect(preg_replace('/"@(?:type|context|graph|id)"/', '', $m))->not->toContain('@')
        ->and(MasquePage::propre($m))->toBeTrue();
});

test('la structure utile reste : balises, classes, itemprop, JSON-LD (types et clés), code postal, lien relatif', function () {
    $m = MasquePage::reduire(MP_PAGE);

    expect($m)->toContain('<h1 class="nom" id="n">Cabinet Exemple</h1>')
        ->toContain('itemprop="telephone"')
        ->toContain('"@type":"LocalBusiness"')->toContain('"telephone"')->toContain('[TEL]')->toContain('[EMAIL]')->toContain('href="tel:"')->toContain('href="mailto:"')
        ->toContain('69003')->toContain('href="/agence/lyon-3"')
        ->not->toContain('<script>')->not->toContain('<style')->not->toContain('iframe')->not->toContain('onload')->not->toContain('style=')->not->toContain('base64');
});

test('taille bornée et page vide ou illisible : texte vide, jamais d\'erreur', function () {
    expect(strlen(MasquePage::reduire('<body>' . str_repeat('<p class="a">texte</p>', 5000) . '</body>')))->toBeLessThanOrEqual(MasquePage::TAILLE_MAX)
        ->and(MasquePage::reduire(''))->toBe('')
        ->and(MasquePage::propre('contact : x@exemple.test'))->toBeFalse()
        ->and(MasquePage::propre('Tél 04 00 00 00 01'))->toBeFalse()
        ->and(MasquePage::propre('code postal 69003, SIREN absent'))->toBeTrue();
});

test('B2 e-mail ou téléphone réparti sur plusieurs balises : détecté, jamais envoyé', function (string $html) {
    $analyse = MasquePage::analyser('<html><body><h1 class="nom">Cabinet</h1>' . $html . '</body></html>');

    expect($analyse['incomplet'])->toBeTrue()
        ->and($analyse['page'])->toBe('')
        ->and(MasquePage::reduire('<html><body>' . $html . '</body></html>'))->toBe('');
})->with([
    'e-mail collé' => ['<p><span>contact</span>@<span>x.fr</span></p>'],
    'e-mail séparé' => ['<p><span>contact</span> @ <span>x.fr</span></p>'],
    'e-mail en [at]' => ['<p><span>contact</span> [at] <span>x</span> [dot] <span>fr</span></p>'],
    'téléphone coupé' => ['<p><span>06 12 34</span> <span>56 78</span></p>'],
    'téléphone collé' => ['<p><b>06</b><b>12</b><b>34</b><b>56</b><b>78</b></p>'],
    'téléphone en retours' => ["<p><span>06 12 34</span>\n<span>56 78</span></p>"],
]);

test('B2 propre() regarde aussi le texte sans balises, mots recollés et séparés', function () {
    expect(MasquePage::propre('<span>contact</span>@<span>x.fr</span>'))->toBeFalse()
        ->and(MasquePage::propre('<span>06 12 34</span> <span>56 78</span>'))->toBeFalse()
        ->and(MasquePage::propre('<span>06 12 34</span><span>56 78</span>'))->toBeFalse()
        ->and(MasquePage::propre('<span>contact</span>[AT]<span>x.fr</span>'))->toBeFalse()
        ->and(MasquePage::propre('<h1 class="nom">Cabinet</h1><span class="cp">69003</span><span>Lyon</span>'))->toBeTrue();
});

test('B2 une page sans contact réparti reste utilisable', function () {
    $m = MasquePage::reduire('<html><body><h1 class="nom">Cabinet</h1><span class="cp">69003</span> <span>Lyon</span></body></html>');

    expect($m)->toContain('<h1 class="nom">Cabinet</h1>')->and(MasquePage::analyser('<body><p>Bonjour</p></body>')['incomplet'])->toBeFalse();
});
