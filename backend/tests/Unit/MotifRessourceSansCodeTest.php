<?php

use App\Envoi\Message\HtmlListeBlanche;

test('le refus d’une image dans un message ne montre aucun code interne', function () {
    $motifs = implode(' ', HtmlListeBlanche::refus('<p><img src="https://example.test/p.gif"></p>'));

    expect($motifs)->toContain('dans un message de prospection, et aucune mesure d’ouverture.')->not->toContain('palier');
});
